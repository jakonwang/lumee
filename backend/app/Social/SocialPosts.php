<?php

namespace App\Social;

use App\Jobs\SubmitSocialPost;
use App\Models\SocialPost;
use App\Models\SocialVideo;
use App\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Social posts (发布计划): a finished social video goes to social accounts through Klipmill. The store owner's computer
 * (Klipmill desktop) hands it to a GeeLark cloud phone, which posts it — right away or at the scheduled time, so the
 * computer only has to be on when the post is handed over, not when it goes out.
 *
 * queued → submitted → published | failed. A queued post waits (and is tried again) while the computer is off; it
 * fails once it is a day past due. A submitted post is checked every few minutes until GeeLark says how it went.
 */
class SocialPosts
{
    /** A queued post gives up when the computer stays off this long past the time it should have gone out */
    public const GIVE_UP_HOURS = 24;

    /** Submitted posts are checked this often (each check makes the computer ask GeeLark) */
    public const CHECK_MINUTES = 5;

    /** Submitted posts with no result this long after they were due are given up */
    public const RESULT_DAYS = 3;

    /** @return array{online: bool, accounts: array<int, array{uid: string, name: string, platform: string, group?: string}>} */
    public function accounts(Store $store): array
    {
        $client = KlipmillSettings::client($store);
        if (! $client) {
            return ['online' => false, 'accounts' => []];
        }

        return Klipmill::guard(fn () => $client->publishAccounts());
    }

    /**
     * One post per account. $at null = right away.
     *
     * @param  array<int, array{uid: string, name: string, platform: string}>  $accounts
     * @return Collection<int, SocialPost>
     */
    public function schedule(Store $store, SocialVideo $video, array $accounts, string $caption, ?Carbon $at, ?int $userId): Collection
    {
        if ($video->status !== 'ready' || ! $video->path) {
            throw ValidationException::withMessages(['video_id' => __('视频还没生成好')]);
        }
        if (! KlipmillSettings::client($store)) {
            throw ValidationException::withMessages(['accounts' => __('请先填写 Klipmill API Key')]);
        }
        $posts = collect($accounts)->unique('uid')->map(function (array $a) use ($store, $video, $caption, $at, $userId) {
            $post = SocialPost::create([
                'social_video_id' => $video->id, 'account_uid' => $a['uid'], 'account_name' => mb_substr($a['name'], 0, 200), 'platform' => $a['platform'],
                'caption' => $caption, 'scheduled_at' => $at, 'status' => 'queued', 'created_by' => $userId, 'link_token' => self::newToken(),
                'next_try_at' => now()->addMinutes(10),   // picked up again if the job below is lost
            ]);
            // Where links in the text can be clicked, the post carries its own tracked link (elsewhere it goes in the bio)
            if ($video->product_id && in_array($post->platform, SocialPost::LINK_IN_TEXT, true)) {
                $link = $post->trackedUrl($store);
                $post->update(['caption' => mb_substr($caption, 0, 2200 - mb_strlen($link) - 8)."\n\nShop: {$link}"]);
            }

            return $post;
        })->values();
        $posts->each(fn (SocialPost $p) => SubmitSocialPost::dispatch($p->id));

        return $posts;
    }

    /** Hand a queued post to the computer */
    public function submit(SocialPost $post): void
    {
        if ($post->status !== 'queued') {
            return;
        }
        $store = Store::find($post->store_id);
        $video = SocialVideo::withoutGlobalScopes()->find($post->social_video_id);
        $client = $store ? KlipmillSettings::client($store) : null;
        if (! $client) {
            $this->fail($post, __('请先填写 Klipmill API Key'));

            return;
        }
        if (! $video || ! $video->disk || ! $video->path || ! Storage::disk($video->disk)->exists($video->path)) {
            $this->fail($post, __('视频文件已被删除'));

            return;
        }
        $post->update(['next_try_at' => now()->addMinutes(10), 'attempts' => $post->attempts + 1]);
        try {
            Klipmill::guard(function () use ($post, $video, $client) {
                if (! $post->klipmill_file_id) {
                    $post->update(['klipmill_file_id' => $client->upload(Storage::disk($video->disk)->get($video->path), 'video/mp4')['fileId']]);
                }
                $remote = $client->publish($post->klipmill_file_id, "lumee-video-{$video->id}.mp4", $post->account_uid, $post->caption,
                    $post->scheduled_at?->toIso8601String(), "lumee:{$post->store_id}:{$video->id}");
                $post->update(['klipmill_post_id' => (string) $remote['id'], 'status' => 'submitted', 'submitted_at' => now(), 'error' => null, 'next_try_at' => null]);
                $this->apply($post, $remote);
            });
        } catch (KlipmillException $e) {
            // The computer is off / Klipmill is busy: wait and try again. Anything the computer itself refused is final.
            $wait = $e->transient() && $e->kind !== 'RELAY_FAILED';
            $due = $post->scheduled_at ?? $post->created_at;
            if ($wait && $due->gt(now()->subHours(self::GIVE_UP_HOURS))) {
                $post->update(['error' => mb_substr($e->getMessage(), 0, 480), 'next_try_at' => now()->addMinutes(min(15, 2 ** min($post->attempts, 4)))]);
            } else {
                $this->fail($post, $wait ? __('电脑端一直不在线，没能发出：:p0', ['p0' => $e->getMessage()]) : $e->getMessage());
            }
        }
    }

    /**
     * Ask how submitted posts went.
     *
     * @param  Collection<int, SocialPost>  $posts  posts of one store
     */
    public function check(Store $store, Collection $posts): void
    {
        $client = KlipmillSettings::client($store);
        if (! $client || $posts->isEmpty()) {
            return;
        }
        $result = Klipmill::guard(fn () => $client->publishStatus($posts->pluck('klipmill_post_id')->all()));
        $byId = collect($result['posts'])->keyBy('id');
        foreach ($posts as $post) {
            $post->checked_at = now();
            if ($result['online']) {
                $remote = $byId->get($post->klipmill_post_id);
                $remote ? $this->apply($post, $remote) : $this->fail($post, __('电脑端的发布任务已被删除'));
            }
            if ($post->status === 'submitted' && ($post->scheduled_at ?? $post->submitted_at)?->lt(now()->subDays(self::RESULT_DAYS))) {
                $this->fail($post, __('超过 :p0 天没有发布结果，请在手机上确认', ['p0' => self::RESULT_DAYS]));
            }
            $post->save();
        }
    }

    /** A failed post goes back in the queue (a time already past means right away) */
    public function retry(SocialPost $post): void
    {
        if ($post->status !== 'failed') {
            throw ValidationException::withMessages(['post' => __('只有失败的发布可以重试')]);
        }
        $post->update(['status' => 'queued', 'klipmill_post_id' => null, 'error' => null, 'attempts' => 0, 'next_try_at' => now()->addMinutes(10),
            'scheduled_at' => $post->scheduled_at?->isFuture() ? $post->scheduled_at : null]);
        SubmitSocialPost::dispatch($post->id);
    }

    /** Klipmill's state of a post → ours */
    private function apply(SocialPost $post, array $remote): void
    {
        $state = (string) ($remote['state'] ?? '');
        if ($state === 'published') {
            $post->fill(['status' => 'published', 'published_at' => $post->published_at ?? now(), 'link' => isset($remote['link']) ? mb_substr((string) $remote['link'], 0, 500) : $post->link, 'error' => null]);
        } elseif ($state === 'result_unknown') {
            $this->fail($post, __('发布结果未知，请在手机上确认'));
        } elseif (in_array($state, ['failed', 'cancelled'], true)) {
            $this->fail($post, (string) ($remote['error'] ?? __('发布失败')));
        }
        $post->save();
    }

    private static function newToken(): string
    {
        do {
            $token = \Illuminate\Support\Str::random(8);
        } while (SocialPost::withoutGlobalScopes()->where('link_token', $token)->exists());

        return $token;
    }

    private function fail(SocialPost $post, string $error): void
    {
        $post->fill(['status' => 'failed', 'error' => mb_substr($error, 0, 480), 'next_try_at' => null])->save();
    }
}
