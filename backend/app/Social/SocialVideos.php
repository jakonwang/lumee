<?php

namespace App\Social;

use App\Jobs\SubmitSocialVideo;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\SocialVideo;
use App\Models\Store;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Social videos (社媒素材): a script of shots becomes one finished short video on Klipmill.
 *
 *   make()    saves the script (queued) and queues SubmitSocialVideo
 *   submit()  uploads each shot's photo and starts its image-to-video task          stage "shots"
 *   poll()    run every minute by lumee:social-videos, moves the video along:
 *               all shots done → stitch them (one shot: skip)                    stage "compose"
 *               stitched → burn each shot's line in at its time (if any)          stage "captions"
 *               done → the video is copied into the store's media                 status "ready"
 *
 * Shots keep their Klipmill result (file_id), so a retry only redoes what failed. Every shot is one paid
 * image-to-video generation on the store's Klipmill account; stitching and captions are not billed.
 */
class SocialVideos
{
    /** A step Klipmill hasn't finished after this long is given up */
    public const GIVE_UP_AFTER_MINUTES = 90;

    /**
     * @param  array<int, array{image_id: int, prompt?: ?string, line?: ?string, duration?: int}>  $shots
     * @param  string[]  $hashtags
     */
    public function make(Store $store, Product $product, array $shots, string $ratio, bool $captionsOn, ?string $caption, array $hashtags, ?int $userId): SocialVideo
    {
        if (! KlipmillSettings::key($store)) {
            throw new RuntimeException(__('先填写 Klipmill API Key'));
        }
        if (! $shots || count($shots) > SocialVideo::MAX_SHOTS) {
            throw new RuntimeException(__('一个视频需要 1 到 :p0 个镜头', ['p0' => SocialVideo::MAX_SHOTS]));
        }
        $images = ProductImage::where('product_id', $product->id)->get()->reject(fn ($i) => $i->isVideo())->keyBy('id');
        $clean = [];
        foreach (array_values($shots) as $shot) {
            if (! isset($images[(int) ($shot['image_id'] ?? 0)])) {
                throw new RuntimeException(__('请选择这个商品的一张图片'));
            }
            $prompt = trim((string) ($shot['prompt'] ?? ''));
            $clean[] = [
                'image_id' => (int) $shot['image_id'],
                'prompt' => $prompt !== '' ? Str::limit($prompt, 2000, '') : SocialScript::defaultPrompt($store, $product),
                'line' => Str::limit(trim(preg_replace('/\s+/', ' ', (string) ($shot['line'] ?? ''))), 120, ''),
                'duration' => in_array((int) ($shot['duration'] ?? 5), SocialVideo::DURATIONS, true) ? (int) $shot['duration'] : 5,
                'job_id' => null, 'file_id' => null, 'error' => null,
            ];
        }
        $video = new SocialVideo([
            'product_id' => $product->id, 'product_image_id' => $clean[0]['image_id'], 'prompt' => $clean[0]['prompt'],
            'aspect_ratio' => in_array($ratio, SocialVideo::RATIOS, true) ? $ratio : '9:16',
            'duration_sec' => array_sum(array_column($clean, 'duration')), 'shots' => $clean,
            'captions_on' => $captionsOn && collect($clean)->contains(fn ($s) => $s['line'] !== ''),
            'caption' => trim((string) $caption) !== '' ? Str::limit(trim((string) $caption), 2200, '') : null,
            'hashtags' => SocialScript::cleanHashtags($hashtags), 'status' => 'queued', 'created_by' => $userId,
        ]);
        $video->forceFill(['store_id' => $store->id])->save();
        SubmitSocialVideo::dispatch($video->id);

        return $video;
    }

    /** Start the shots that have no result yet. A transient KlipmillException is thrown again (the job retries). */
    public function submit(SocialVideo $video): void
    {
        if ($video->status !== 'queued') {
            return;
        }
        $client = $this->client($video);
        if (! $client) {
            return;
        }
        $shots = $video->shots ?? [];
        $uploaded = [];
        try {
            foreach ($shots as $i => $shot) {
                if ($shot['file_id'] ?? null) {
                    continue;
                }
                $imageId = (int) $shot['image_id'];
                if (! isset($uploaded[$imageId])) {
                    $photo = $this->photo($imageId);
                    if (! $photo) {
                        $this->fail($video, __('镜头 :p0 的图片已被删除', ['p0' => $i + 1]));

                        return;
                    }
                    $uploaded[$imageId] = Klipmill::guard(fn () => $client->upload($photo[0], $photo[1]))['fileId'];
                }
                $job = Klipmill::guard(fn () => $client->createVideo($uploaded[$imageId], (string) $shot['prompt'], $video->aspect_ratio, (int) $shot['duration']));
                $shots[$i] = array_merge($shot, ['job_id' => (string) $job['id'], 'error' => null]);
                // Saved after each shot: a retry after a failure in the middle doesn't start (and pay for) a shot twice
                $video->forceFill(['shots' => $shots])->save();
            }
        } catch (KlipmillException $e) {
            if ($e->transient()) {
                throw $e;
            }
            $this->fail($video, $e->getMessage());

            return;
        }
        $video->forceFill(['status' => 'generating', 'stage' => 'shots', 'stage_job_id' => null, 'submitted_at' => now(), 'error' => null,
            'klipmill_job_id' => $shots[0]['job_id'] ?? $video->klipmill_job_id])->save();
        $this->poll($video);
    }

    /** Check a generating video and move it to its next step when Klipmill is done. */
    public function poll(SocialVideo $video): void
    {
        if ($video->status !== 'generating') {
            return;
        }
        $client = $this->client($video);
        if (! $client) {
            return;
        }
        try {
            match ($video->stage) {
                'compose', 'captions' => $this->pollStage($video, $client),
                default => $this->pollShots($video, $client),
            };
        } catch (KlipmillException $e) {
            if (! $e->transient()) {
                $this->fail($video, $e->getMessage());

                return;
            }
            Log::warning('social video poll failed', ['video' => $video->id, 'error' => $e->getMessage()]);
        }
        if ($video->status === 'generating' && $video->submitted_at && $video->submitted_at->lt(now()->subMinutes(self::GIVE_UP_AFTER_MINUTES))) {
            $this->fail($video, __('Klipmill 太久没有生成完成，请重试'));
        }
    }

    /** Start a failed video again: shots that already have a result are kept, the rest are generated again. */
    public function retry(SocialVideo $video): void
    {
        if ($video->status !== 'failed') {
            throw new RuntimeException(__('只有失败的视频可以重试'));
        }
        $shots = array_map(fn ($s) => ($s['file_id'] ?? null) ? $s : array_merge($s, ['job_id' => null, 'error' => null]), $video->shots ?? []);
        if (collect($shots)->contains(fn ($s) => ! ($s['file_id'] ?? null) && ! ProductImage::find($s['image_id']))) {
            throw new RuntimeException(__('原图已被删除，请重新生成'));
        }
        $video->forceFill(['status' => 'queued', 'stage' => null, 'stage_job_id' => null, 'error' => null, 'submitted_at' => null, 'shots' => $shots])->save();
        SubmitSocialVideo::dispatch($video->id);
    }

    /** How many shots are finished (for the library) */
    public static function progress(SocialVideo $video): array
    {
        $shots = $video->shots ?? [];

        return ['shots_done' => count(array_filter($shots, fn ($s) => ! empty($s['file_id']))), 'shots' => count($shots)];
    }

    private function pollShots(SocialVideo $video, Klipmill $client): void
    {
        $shots = $video->shots ?? [];
        $changed = false;
        foreach ($shots as $i => $shot) {
            if (($shot['file_id'] ?? null) || ! ($shot['job_id'] ?? null)) {
                continue;
            }
            $job = Klipmill::guard(fn () => $client->job((string) $shot['job_id']));
            if (($job['status'] ?? '') === 'succeeded' && ! empty($job['outputFileId'])) {
                $shots[$i]['file_id'] = (string) $job['outputFileId'];
                $changed = true;
            } elseif (($job['status'] ?? '') === 'failed') {
                $shots[$i]['error'] = (string) ($job['error'] ?? __('生成失败'));
                $video->forceFill(['shots' => $shots])->save();
                $this->fail($video, count($shots) > 1
                    ? __('镜头 :p0 生成失败：:p1', ['p0' => $i + 1, 'p1' => $shots[$i]['error']])
                    : 'Klipmill: '.$shots[$i]['error']);

                return;
            }
        }
        if ($changed) {
            $video->forceFill(['shots' => $shots])->save();
        }
        if (collect($shots)->every(fn ($s) => ! empty($s['file_id']))) {
            $this->advance($video, $client, 'shots', null);
        }
    }

    private function pollStage(SocialVideo $video, Klipmill $client): void
    {
        $job = Klipmill::guard(fn () => $client->job((string) $video->stage_job_id));
        if (($job['status'] ?? '') === 'failed') {
            $this->fail($video, ($video->stage === 'compose' ? __('拼接失败：') : __('加字幕失败：')).($job['error'] ?? ''));
        } elseif (($job['status'] ?? '') === 'succeeded' && ! empty($job['outputFileId'])) {
            $this->advance($video, $client, (string) $video->stage, (string) $job['outputFileId']);
        }
    }

    /** The step after $done: stitch, caption, or keep the result */
    private function advance(SocialVideo $video, Klipmill $client, string $done, ?string $fileId): void
    {
        $shots = $video->shots ?? [];
        if ($done === 'shots' && count($shots) > 1) {
            $job = Klipmill::guard(fn () => $client->compose(
                array_map(fn ($s) => ['fileId' => $s['file_id'], 'durationSec' => (int) $s['duration']], $shots), $video->aspect_ratio));
            $video->forceFill(['stage' => 'compose', 'stage_job_id' => (string) $job['id'], 'submitted_at' => now()])->save();

            return;
        }
        $fileId ??= $shots[0]['file_id'];
        if ($done !== 'captions' && $video->captions_on && ($captions = $this->captionTimes($shots))) {
            $job = Klipmill::guard(fn () => $client->captions($fileId, $captions));
            $video->forceFill(['stage' => 'captions', 'stage_job_id' => (string) $job['id'], 'submitted_at' => now()])->save();

            return;
        }
        $this->keep($video, Klipmill::guard(fn () => $client->download($fileId)));
    }

    /** Each shot's line, shown while that shot plays (a short gap at the cuts reads better) */
    private function captionTimes(array $shots): array
    {
        $out = [];
        $at = 0.0;
        foreach ($shots as $s) {
            $len = (float) $s['duration'];
            if (trim((string) ($s['line'] ?? '')) !== '') {
                $out[] = ['text' => (string) $s['line'], 'startSec' => round($at + 0.15, 2), 'endSec' => round($at + $len - 0.15, 2)];
            }
            $at += $len;
        }

        return $out;
    }

    /** @return array{0: string, 1: string}|null  photo bytes and mime */
    private function photo(int $imageId): ?array
    {
        $image = ProductImage::withoutGlobalScopes()->find($imageId);
        $bytes = $image ? Storage::disk($image->disk)->get($image->original_path ?: $image->path) : null;
        $mime = $bytes ? (@getimagesizefromstring($bytes)['mime'] ?? '') : '';

        return in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true) ? [$bytes, $mime] : null;
    }

    private function client(SocialVideo $video): ?Klipmill
    {
        $store = Store::find($video->store_id);
        $client = $store ? KlipmillSettings::client($store) : null;
        if (! $client) {
            $this->fail($video, __('先填写 Klipmill API Key'));
        }

        return $client;
    }

    private function keep(SocialVideo $video, string $bytes): void
    {
        if ($bytes === '') {
            $this->fail($video, __('Klipmill 返回的视频是空的'));

            return;
        }
        $disk = (string) config('lumee.media_disk');
        $path = "stores/{$video->store_id}/social/".Str::uuid().'.mp4';
        Storage::disk($disk)->put($path, $bytes, ['visibility' => 'public']);
        $video->forceFill(['status' => 'ready', 'stage' => null, 'stage_job_id' => null, 'disk' => $disk, 'path' => $path, 'size' => strlen($bytes), 'error' => null])->save();
    }

    private function fail(SocialVideo $video, string $error): void
    {
        $video->forceFill(['status' => 'failed', 'error' => Str::limit($error, 480)])->save();
    }
}
