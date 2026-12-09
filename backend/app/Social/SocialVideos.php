<?php

namespace App\Social;

use App\Content\BrandKit;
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
 * Social videos (社媒素材), phase 1: a product photo becomes a short video through Klipmill's image-to-video.
 *
 *   make()   saves the request (queued) and queues SubmitSocialVideo
 *   submit() uploads the photo to Klipmill and starts the task (generating)
 *   poll()   run every minute by lumee:social-videos: once Klipmill is done, the video is copied here (ready)
 *
 * The video is downloaded into the store's own media, so it stays when Klipmill's copy expires.
 */
class SocialVideos
{
    /** A task Klipmill hasn't finished after this long is given up */
    public const GIVE_UP_AFTER_MINUTES = 90;

    public function make(Store $store, Product $product, ProductImage $image, ?string $prompt, string $ratio, int $duration, ?int $userId): SocialVideo
    {
        if (! KlipmillSettings::key($store)) {
            throw new RuntimeException(__('先填写 Klipmill API Key'));
        }
        if ($image->product_id !== $product->id || $image->isVideo()) {
            throw new RuntimeException(__('请选择这个商品的一张图片'));
        }
        $video = new SocialVideo([
            'product_id' => $product->id, 'product_image_id' => $image->id,
            'prompt' => trim((string) $prompt) !== '' ? Str::limit(trim((string) $prompt), 2000, '') : $this->defaultPrompt($store, $product),
            'aspect_ratio' => in_array($ratio, SocialVideo::RATIOS, true) ? $ratio : '9:16',
            'duration_sec' => in_array($duration, SocialVideo::DURATIONS, true) ? $duration : 5,
            'status' => 'queued', 'created_by' => $userId,
        ]);
        $video->forceFill(['store_id' => $store->id])->save();
        SubmitSocialVideo::dispatch($video->id);

        return $video;
    }

    /** Upload the photo and start the Klipmill task. A KlipmillException that is transient is thrown again (the job retries). */
    public function submit(SocialVideo $video): void
    {
        if ($video->status !== 'queued') {
            return;
        }
        $store = Store::find($video->store_id);
        $client = $store ? KlipmillSettings::client($store) : null;
        if (! $client) {
            $this->fail($video, __('先填写 Klipmill API Key'));

            return;
        }
        $image = $video->image;
        $bytes = $image ? Storage::disk($image->disk)->get($image->original_path ?: $image->path) : null;
        if (! $bytes) {
            $this->fail($video, __('图片文件不存在'));

            return;
        }
        $mime = @getimagesizefromstring($bytes)['mime'] ?? '';
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
            $this->fail($video, __('图片格式不支持'));

            return;
        }
        try {
            $job = Klipmill::guard(function () use ($client, $bytes, $mime, $video) {
                $file = $client->upload($bytes, $mime);

                return $client->createVideo($file['fileId'], $video->prompt, $video->aspect_ratio, $video->duration_sec);
            });
        } catch (KlipmillException $e) {
            if ($e->transient()) {
                throw $e;
            }
            $this->fail($video, $e->getMessage());

            return;
        }
        $video->forceFill(['status' => 'generating', 'klipmill_job_id' => (string) $job['id'], 'submitted_at' => now(), 'error' => null])->save();
    }

    /** Check one generating video; copies the result here once Klipmill is done. */
    public function poll(SocialVideo $video): void
    {
        if ($video->status !== 'generating' || ! $video->klipmill_job_id) {
            return;
        }
        $store = Store::find($video->store_id);
        $client = $store ? KlipmillSettings::client($store) : null;
        if (! $client) {
            $this->fail($video, __('先填写 Klipmill API Key'));

            return;
        }
        try {
            $job = Klipmill::guard(fn () => $client->job($video->klipmill_job_id));
            if (($job['status'] ?? '') === 'failed') {
                $this->fail($video, 'Klipmill: '.($job['error'] ?? __('生成失败')));

                return;
            }
            if (($job['status'] ?? '') === 'succeeded' && ! empty($job['outputFileId'])) {
                $bytes = Klipmill::guard(fn () => $client->download((string) $job['outputFileId']));
                $this->keep($video, $bytes);

                return;
            }
        } catch (KlipmillException $e) {
            if (! $e->transient()) {
                $this->fail($video, $e->getMessage());

                return;
            }
            Log::warning('social video poll failed', ['video' => $video->id, 'error' => $e->getMessage()]);
        }
        if ($video->submitted_at && $video->submitted_at->lt(now()->subMinutes(self::GIVE_UP_AFTER_MINUTES))) {
            $this->fail($video, __('Klipmill 太久没有生成完成，请重试'));
        }
    }

    /** Start a failed video again with the same photo and prompt */
    public function retry(SocialVideo $video): void
    {
        if ($video->status !== 'failed') {
            throw new RuntimeException(__('只有失败的视频可以重试'));
        }
        if (! $video->image) {
            throw new RuntimeException(__('原图已被删除，请重新生成'));
        }
        $video->forceFill(['status' => 'queued', 'error' => null, 'klipmill_job_id' => null, 'submitted_at' => null])->save();
        SubmitSocialVideo::dispatch($video->id);
    }

    /** English (shoppers see the video): slow camera move, product unchanged, no text */
    public function defaultPrompt(Store $store, Product $product): string
    {
        $kit = BrandKit::for($store)->all();
        $parts = [
            'Short vertical product video for social media.',
            'Smooth, slow cinematic camera movement (gentle push-in or orbit) with soft natural light and subtle reflections.',
            'Keep the product exactly as in the photo: same shape, colour, material, details and logo. Do not add, remove or change anything on the product.',
            'Product: '.Str::limit($product->title, 120).'.',
            $kit['positioning'] !== '' ? 'Brand mood: '.Str::limit($kit['positioning'], 160).'.' : null,
            'No text, no captions, no watermark, no people unless already in the photo.',
        ];

        return implode(' ', array_filter($parts));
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
        $video->forceFill(['status' => 'ready', 'disk' => $disk, 'path' => $path, 'size' => strlen($bytes), 'error' => null])->save();
    }

    private function fail(SocialVideo $video, string $error): void
    {
        $video->forceFill(['status' => 'failed', 'error' => Str::limit($error, 480)])->save();
    }
}
