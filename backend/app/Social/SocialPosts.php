<?php

namespace App\Social;

use App\Jobs\SubmitSocialPost;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\SocialVideo;
use App\Models\Store;
use App\Social\Direct\DirectPublisher;
use App\Social\Direct\SocialApiException;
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
 *
 * Accounts connected with the platform's own sign-in (社媒账号, uid "direct:{id}") are posted by lumee itself through
 * the platform's API (App\Social\Direct): no computer needed. lumee holds a scheduled one until its time; submitted
 * means the platform is still processing the video. Their views / likes / comments are read back for a month.
 */
class SocialPosts
{
    /** A queued post gives up when the computer stays off this long past the time it should have gone out */
    public const GIVE_UP_HOURS = 24;

    /** Submitted posts are checked this often (each check makes the computer ask GeeLark) */
    public const CHECK_MINUTES = 5;

    /** Submitted posts with no result this long after they were due are given up */
    public const RESULT_DAYS = 3;

    /** Views / likes / comments of direct posts are read back this often, for this long after posting */
    public const STATS_HOURS = 6;

    public const STATS_DAYS = 30;

    public function __construct(private DirectPublisher $direct) {}

    /**
     * Accounts a video can go to: the ones connected with the platform's sign-in (always there), then the cloud phones
     * on the owner's computer (only while Klipmill is open on it). online / error are about the computer.
     *
     * @return array{online: bool, error: ?string, accounts: array<int, array{uid: string, name: string, platform: string, group?: string, direct?: bool}>}
     */
    public function accounts(Store $store): array
    {
        $direct = SocialAccount::withoutGlobalScopes()->where('store_id', $store->id)->where('status', 'active')->orderBy('platform')->orderBy('name')->get()
            ->map(fn (SocialAccount $a) => ['uid' => $a->uid(), 'name' => $a->name, 'platform' => $a->platform, 'direct' => true])->all();
        $client = KlipmillSettings::client($store);
        if (! $client) {
            return ['online' => false, 'error' => null, 'accounts' => $direct];
        }
        try {
            $relay = Klipmill::guard(fn () => $client->publishAccounts());
        } catch (KlipmillException $e) {
            return ['online' => false, 'error' => $e->getMessage(), 'accounts' => $direct];
        }

        return ['online' => (bool) $relay['online'], 'error' => null, 'accounts' => array_merge($direct, $relay['accounts'] ?? [])];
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
        $accounts = collect($accounts)->unique('uid')->values();
        if ($accounts->contains(fn ($a) => ! str_starts_with($a['uid'], 'direct:')) && ! KlipmillSettings::client($store)) {
            throw ValidationException::withMessages(['accounts' => __('请先填写 Klipmill API Key')]);
        }
        // Connected accounts: the account itself (it must still be this store's and signed in)
        $connected = SocialAccount::withoutGlobalScopes()->where('store_id', $store->id)
            ->whereIn('id', $accounts->map(fn ($a) => str_starts_with($a['uid'], 'direct:') ? (int) substr($a['uid'], 7) : 0)->filter())->get()->keyBy('id');
        foreach ($accounts as $a) {
            if (str_starts_with($a['uid'], 'direct:') && ($connected->get((int) substr($a['uid'], 7))?->status !== 'active')) {
                throw ValidationException::withMessages(['accounts' => __('账号「:p0」已断开或需要重新登录', ['p0' => $a['name']])]);
            }
        }
        $posts = $accounts->map(function (array $a) use ($store, $video, $caption, $at, $userId, $connected) {
            $account = str_starts_with($a['uid'], 'direct:') ? $connected->get((int) substr($a['uid'], 7)) : null;
            $post = SocialPost::create([
                'social_video_id' => $video->id, 'social_account_id' => $account?->id, 'account_uid' => $a['uid'],
                'account_name' => mb_substr($account->name ?? $a['name'], 0, 200), 'platform' => $account->platform ?? $a['platform'],
                'caption' => $caption, 'scheduled_at' => $at, 'status' => 'queued', 'created_by' => $userId, 'link_token' => self::newToken(),
                // picked up again if the job below is lost; lumee holds a connected account's scheduled post until its time
                'next_try_at' => $account && $at ? $at : now()->addMinutes(10),
            ]);
            // Where links in the text can be clicked, the post carries its own tracked link (elsewhere it goes in the bio)
            if ($video->product_id && in_array($post->platform, SocialPost::LINK_IN_TEXT, true)) {
                $link = $post->trackedUrl($store);
                $post->update(['caption' => mb_substr($caption, 0, 2200 - mb_strlen($link) - 8)."\n\nShop: {$link}"]);
            }

            return $post;
        })->values();
        $posts->reject(fn (SocialPost $p) => $p->direct() && $p->scheduled_at)->each(fn (SocialPost $p) => SubmitSocialPost::dispatch($p->id));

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
        if (! $video || ! $video->disk || ! $video->path || ! Storage::disk($video->disk)->exists($video->path)) {
            $this->fail($post, __('视频文件已被删除'));

            return;
        }
        if ($post->direct()) {
            $this->submitDirect($post, $video);

            return;
        }
        $client = $store ? KlipmillSettings::client($store) : null;
        if (! $client) {
            $this->fail($post, __('请先填写 Klipmill API Key'));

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
        [$direct, $posts] = $posts->partition(fn (SocialPost $p) => $p->direct());
        $direct->each(fn (SocialPost $p) => $this->checkDirect($p));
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
        $later = $post->scheduled_at?->isFuture() ? $post->scheduled_at : null;
        $post->update(['status' => 'queued', 'klipmill_post_id' => null, 'external_id' => null, 'remote_stage' => null, 'error' => null, 'attempts' => 0,
            'next_try_at' => $post->direct() && $later ? $later : now()->addMinutes(10), 'scheduled_at' => $later]);
        if (! ($post->direct() && $later)) {
            SubmitSocialPost::dispatch($post->id);
        }
    }

    /**
     * Read back views / likes / comments of posts lumee made itself (a month after posting, every few hours).
     *
     * @param  Collection<int, SocialPost>  $posts
     */
    public function refreshStats(Collection $posts): void
    {
        foreach ($posts as $post) {
            $account = SocialAccount::withoutGlobalScopes()->find($post->social_account_id);
            $post->stats_at = now();
            if (! $account || $account->status !== 'active' || ! $post->external_id) {
                $post->save();

                continue;
            }
            try {
                $stats = $this->direct->stats($post, $account);
                $post->fill(array_intersect_key($stats, array_flip(['views', 'likes', 'comments'])));
                if (($stats['privacy'] ?? null) === 'private' && ! $post->error) {
                    $post->error = __('YouTube 把这条视频设成了仅自己可见：平台的 YouTube 应用通过 YouTube 审核前，接口上传的视频都是这样。可以在 YouTube 工作室里改成公开');
                }
            } catch (SocialApiException $e) {
                if ($e->reconnect) {
                    $this->breakAccount($account, $e);
                }
            }
            $post->save();
        }
    }

    /** Post to a connected account through the platform's API */
    private function submitDirect(SocialPost $post, SocialVideo $video): void
    {
        $account = SocialAccount::withoutGlobalScopes()->find($post->social_account_id);
        if (! $account || $account->store_id !== $post->store_id) {
            $this->fail($post, __('这个社媒账号已断开连接'));

            return;
        }
        if ($account->status !== 'active') {
            $this->fail($post, __('账号登录已失效，请在「社媒账号」里重新连接'));

            return;
        }
        if ($post->scheduled_at?->isFuture()) {
            $post->update(['next_try_at' => $post->scheduled_at]);   // not yet: the poller brings it back then

            return;
        }
        $post->update(['next_try_at' => now()->addMinutes(15), 'attempts' => $post->attempts + 1]);
        try {
            $r = $this->direct->start($post, $account, $video);
            $post->fill(['external_id' => $r['external_id'], 'remote_stage' => $r['stage'] ?? null, 'status' => 'submitted', 'submitted_at' => now(), 'error' => null, 'next_try_at' => null]);
            $this->applyDirect($post, $r);
        } catch (SocialApiException $e) {
            if ($e->reconnect) {
                $this->breakAccount($account, $e);
                $this->fail($post, __('账号登录已失效，请在「社媒账号」里重新连接'));
            } elseif ($e->transient && ($post->scheduled_at ?? $post->created_at)->gt(now()->subHours(self::GIVE_UP_HOURS))) {
                $post->update(['error' => mb_substr($e->getMessage(), 0, 480), 'next_try_at' => now()->addMinutes(min(60, 2 * 2 ** min($post->attempts, 5)))]);
            } else {
                $this->fail($post, $e->getMessage());
            }
        }
    }

    /** A connected account's post the platform is still processing */
    private function checkDirect(SocialPost $post): void
    {
        $post->checked_at = now();
        $account = SocialAccount::withoutGlobalScopes()->find($post->social_account_id);
        if (! $account) {
            $this->fail($post, __('这个社媒账号已断开连接'));

            return;
        }
        try {
            $this->applyDirect($post, $this->direct->check($post, $account));
        } catch (SocialApiException $e) {
            if ($e->reconnect) {
                $this->breakAccount($account, $e);
                $this->fail($post, __('账号登录已失效，请在「社媒账号」里重新连接'));
            } elseif (! $e->transient) {
                $this->fail($post, $e->getMessage());
            }
        }
        if ($post->status === 'submitted' && $post->submitted_at?->lt(now()->subDay())) {
            $this->fail($post, __('平台一天都没处理完这条视频，请重试'));
        }
        $post->save();
    }

    /** @param  array{state: string, external_id?: string, link?: ?string, error?: string}  $r */
    private function applyDirect(SocialPost $post, array $r): void
    {
        if ($r['state'] === 'published') {
            $post->fill(['status' => 'published', 'published_at' => $post->published_at ?? now(), 'remote_stage' => null, 'error' => null,
                'external_id' => $r['external_id'] ?? $post->external_id, 'link' => isset($r['link']) ? mb_substr((string) $r['link'], 0, 500) : $post->link]);
        } elseif ($r['state'] === 'failed') {
            $this->fail($post, (string) ($r['error'] ?? __('发布失败')));
        }
        $post->save();
    }

    private function breakAccount(SocialAccount $account, SocialApiException $e): void
    {
        $account->forceFill(['status' => 'broken', 'error' => mb_substr($e->getMessage(), 0, 480)])->save();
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
