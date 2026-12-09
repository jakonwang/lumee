<?php

namespace App\Operator\Toolkit;

use App\Models\Product;
use App\Models\SocialPost;
use App\Models\SocialVideo;
use App\Operator\Tools;
use App\Social\KlipmillException;
use App\Social\KlipmillSettings;
use App\Social\SocialPosts;
use App\Social\SocialReport;
use App\Social\SocialScript;
use App\Social\SocialVideos;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Social videos (社媒视频): the manager looks at what past videos brought and which products deserve one, makes a
 * short video of a product (script → Klipmill shots → stitched and captioned; billed in Klipmill points) and posts
 * finished videos to the cloud-phone accounts on the owner's computer. Both actions ask first by default.
 */
class Social extends ToolkitGroup
{
    /** Products offered as candidates, and how recently a product may already have had a video */
    public const CANDIDATES = 8;

    public const FRESH_DAYS = 14;

    public static function meta(): array
    {
        return [
            'social_video_report' => ['area' => 'social', 'limit' => null, 'period' => 'day', 'risk' => 'read', 'default' => 'auto', 'undo' => false, 'label' => '社媒视频效果'],
            'make_social_video' => ['area' => 'social', 'limit' => 'social_videos_per_day', 'period' => 'day', 'risk' => 'high', 'default' => 'approve', 'undo' => false, 'label' => '制作社媒视频'],
            'post_social_video' => ['area' => 'social', 'limit' => 'social_posts_per_day', 'period' => 'day', 'risk' => 'high', 'default' => 'approve', 'undo' => false, 'label' => '发布社媒视频'],
        ];
    }

    public function definitions(Tools $ctx, array $settings): array
    {
        if (empty($settings['areas']['social'])) {
            return [];   // the report asks the owner's computer for its accounts: only when the area is on
        }

        return [
            self::def($ctx, 'social_video_report', 'Social videos: what each recent video brought (tracked link clicks, visits, orders, revenue over 30 days, per video and per platform), finished videos not posted yet, the social accounts on the owner\'s computer (account uids for post_social_video; empty when the computer is off), and candidate products for a new video (most viewed on the store lately, with photos, no video in the last '.self::FRESH_DAYS.' days). Look here before making or posting a video.', []),
            self::def($ctx, 'make_social_video', 'Make a short vertical social video of one product: a script is written from its photos and facts, Klipmill animates each shot from a product photo (each shot is one paid generation in Klipmill points), stitches them and burns in short English lines. Takes a few minutes; the video then shows in social_video_report. Pick products that sell or get views and have good photos.', [
                'product_id' => ['type' => 'integer'],
                'shots' => ['type' => 'integer', 'description' => '1–'.SocialVideo::MAX_SHOTS.' shots of 5 seconds (default 3); every shot costs one generation'],
                'reason' => self::reason(),
            ], ['product_id']),
            self::def($ctx, 'post_social_video', 'Post a finished social video to social accounts (cloud phones on the owner\'s computer), now or at a time in the store\'s audience\'s evening. Uses the video\'s English caption and hashtags unless you give one. Post one video to an account at most once.', [
                'video_id' => ['type' => 'integer'],
                'account_uids' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'from social_video_report accounts'],
                'scheduled_at' => ['type' => 'string', 'description' => 'ISO 8601 with time zone; omit to post now'],
                'caption' => ['type' => 'string', 'description' => 'English post text with hashtags; omit to use the video\'s'],
                'reason' => self::reason(),
            ], ['video_id', 'account_uids']),
        ];
    }

    public function propose(string $name, array $in): array
    {
        return match ($name) {
            'make_social_video' => [...$in, 'preview' => $this->checkMake($in)],
            'post_social_video' => [...$in, 'preview' => $this->checkPost($in)],
            default => $in,
        };
    }

    public function act(string $name, array $in, int $remaining): array
    {
        return match ($name) {
            'social_video_report' => [$this->report()],
            'make_social_video' => $this->make($in),
            'post_social_video' => $this->post($in, $remaining),
        };
    }

    private function report(): array
    {
        $store = $this->store();
        $to = CarbonImmutable::now();
        $r = app(SocialReport::class)->build($store, $to->subDays(30), $to);
        $money = fn (array $row) => ['revenue' => Money::format($row['revenue']).' '.$store->baseCurrency()] + $row;
        try {
            $accounts = app(SocialPosts::class)->accounts($store);
        } catch (KlipmillException $e) {
            $accounts = ['online' => false, 'accounts' => [], 'error' => $e->getMessage()];
        }
        $posted = SocialPost::pluck('social_video_id')->unique();
        $recent = SocialVideo::where('created_at', '>=', now()->subDays(self::FRESH_DAYS))->whereNotNull('product_id')->pluck('product_id');
        $views = DB::table('analytics_product_stats')->where('store_id', $store->id)->where('date', '>=', now()->subDays(30)->toDateString())
            ->selectRaw('product_id, SUM(views) as views, SUM(carts) as carts')->groupBy('product_id')->get()->keyBy('product_id');
        $candidates = Product::where('status', 'active')->whereNotIn('id', $recent)->whereHas('images', fn ($q) => $q->where('media_type', '!=', 'video'))
            ->latest('id')->limit(200)->get(['id', 'title'])
            ->sortByDesc(fn (Product $p) => [(int) ($views[$p->id]->views ?? 0), $p->id])->take(self::CANDIDATES)
            ->map(fn (Product $p) => ['product_id' => $p->id, 'title' => $p->title, 'views_30d' => (int) ($views[$p->id]->views ?? 0), 'carts_30d' => (int) ($views[$p->id]->carts ?? 0)])->values();

        return [
            'klipmill_connected' => KlipmillSettings::client($store) !== null,
            'last_30_days' => ['totals' => $money($r['totals']), 'videos' => array_map($money, array_slice($r['videos'], 0, 10)), 'platforms' => array_map($money, $r['platforms'])],
            'not_posted' => SocialVideo::where('status', 'ready')->whereNotIn('id', $posted)->with('product:id,title')->latest('id')->limit(10)->get()
                ->map(fn (SocialVideo $v) => ['video_id' => $v->id, 'product' => $v->product?->title, 'caption' => $v->caption, 'seconds' => $v->duration_sec]),
            'in_progress' => SocialVideo::whereIn('status', ['queued', 'generating'])->count(),
            'computer_online' => $accounts['online'], 'accounts' => $accounts['accounts'],
            'candidates' => $candidates,
        ];
    }

    /** @return array what the merchant sees with the request */
    private function checkMake(array $in): array
    {
        if (! KlipmillSettings::client($this->store())) {
            throw new RuntimeException('还没有连接 Klipmill 账号（社媒 › 视频素材）');
        }
        $product = Product::with('images')->find((int) ($in['product_id'] ?? 0)) ?? throw new RuntimeException('找不到这个商品');
        if ($product->images->reject(fn ($i) => $i->isVideo())->isEmpty()) {
            throw new RuntimeException('这个商品没有图片');
        }
        $shots = $this->shotCount($in);

        return ['product' => $product->title, 'shots' => $shots, 'seconds' => $shots * 5, 'cost' => "{$shots} 次 Klipmill 图生视频"];
    }

    private function make(array $in): array
    {
        $this->checkMake($in);
        $store = $this->store();
        $product = Product::findOrFail((int) $in['product_id']);
        $plan = app(SocialScript::class)->plan($store, $product, $this->shotCount($in));
        $shots = array_map(fn ($s) => ['image_id' => $s['image_id'], 'prompt' => $s['prompt'], 'line' => $s['line'] ?? '', 'duration' => 5], $plan['shots']);
        $video = app(SocialVideos::class)->make($store, $product, $shots, '9:16', true, $plan['caption'], $plan['hashtags'], null);

        return [['video_id' => $video->id, 'product' => $product->title, 'shots' => count($shots), 'status' => $video->status,
            'lines' => array_values(array_filter(array_column($shots, 'line')))], ['social_video', $video->id]];
    }

    /** @return array{video: string, accounts: string[], at: ?string} */
    private function checkPost(array $in): array
    {
        [$video, $accounts, $at] = $this->resolvePost($in);

        return ['video' => $video->product?->title ?? "#{$video->id}", 'accounts' => array_column($accounts, 'name'), 'at' => $at?->toIso8601String() ?? '马上'];
    }

    private function post(array $in, int $remaining): array
    {
        [$video, $accounts, $at] = $this->resolvePost($in);
        $accounts = array_slice($accounts, 0, max(1, $remaining));
        $caption = trim((string) ($in['caption'] ?? '')) ?: trim(implode("\n\n", array_filter([$video->caption, implode(' ', array_map(fn ($h) => "#{$h}", $video->hashtags ?? []))])));
        if ($caption === '') {
            throw new RuntimeException('这个视频没有文案，请给 caption');
        }
        $posts = app(SocialPosts::class)->schedule($this->store(), $video, $accounts, mb_substr($caption, 0, 2200), $at, null);

        return [['posts' => $posts->map(fn (SocialPost $p) => ['post_id' => $p->id, 'account' => $p->account_name, 'status' => $p->status])->all(), 'units' => $posts->count()],
            ['social_video', $video->id]];
    }

    /** @return array{0: SocialVideo, 1: array<int, array{uid: string, name: string, platform: string}>, 2: ?Carbon} */
    private function resolvePost(array $in): array
    {
        $video = SocialVideo::with('product:id,title')->find((int) ($in['video_id'] ?? 0)) ?? throw new RuntimeException('找不到这个视频');
        if ($video->status !== 'ready') {
            throw new RuntimeException('视频还没生成好');
        }
        $uids = array_values(array_unique(array_map('strval', (array) ($in['account_uids'] ?? []))));
        if (! $uids) {
            throw new RuntimeException('需要账号（account_uids）');
        }
        try {
            $live = app(SocialPosts::class)->accounts($this->store());
        } catch (KlipmillException $e) {
            throw new RuntimeException($e->getMessage());
        }
        if (! $live['online']) {
            throw new RuntimeException('电脑端不在线，拿不到社媒账号；等电脑上的 Klipmill 打开后再发');
        }
        $byUid = collect($live['accounts'])->keyBy('uid');
        $accounts = [];
        foreach (array_slice($uids, 0, SocialPost::MAX_ACCOUNTS) as $uid) {
            $a = $byUid->get($uid) ?? throw new RuntimeException("没有这个账号：{$uid}");
            if (SocialPost::where('social_video_id', $video->id)->where('account_uid', $uid)->whereIn('status', ['queued', 'submitted', 'published'])->exists()) {
                throw new RuntimeException("这个视频已经发过 {$a['name']}");
            }
            $accounts[] = ['uid' => $a['uid'], 'name' => $a['name'], 'platform' => $a['platform']];
        }
        $at = null;
        if (! empty($in['scheduled_at'])) {
            try {
                $at = Carbon::parse((string) $in['scheduled_at'])->utc();
            } catch (\Throwable) {
                throw new RuntimeException('scheduled_at 不是有效时间');
            }
            if ($at->gt(now()->addDays(14))) {
                throw new RuntimeException('最多提前 14 天定时');
            }
            $at = $at->gt(now()->addMinutes(5)) ? $at : null;
        }

        return [$video, $accounts, $at];
    }

    private function shotCount(array $in): int
    {
        return max(1, min(SocialVideo::MAX_SHOTS, (int) ($in['shots'] ?? 3)));
    }
}
