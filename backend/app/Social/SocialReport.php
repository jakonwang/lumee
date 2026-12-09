<?php

namespace App\Social;

use App\Models\Order;
use App\Models\SocialPost;
use App\Models\Store;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What social videos brought (视频效果): per post, per video and per platform — clicks on the post's tracked link,
 * the visits it started (utm_content=sp{id}), add-to-carts, paid orders and their revenue (base currency, minor
 * units, net of refunds). Platform views and likes are not known here (GeeLark doesn't report them).
 *
 * TikTok and Instagram don't make links in post text clickable, so their visits mostly arrive from the profile
 * ("link in bio") or without a link: those show per platform as "other visits", credited to no single video.
 */
class SocialReport
{
    public const HOSTS = ['tiktok' => 'tiktok.com', 'instagram' => 'instagram.com', 'youtube' => 'youtube.com', 'facebook' => 'facebook.com'];

    /** @return array{totals: array, posts: array, videos: array, platforms: array} */
    public function build(Store $store, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $posts = SocialPost::with(['video.product:id,title', 'video.image'])->where('store_id', $store->id)
            ->whereRaw('COALESCE(published_at, scheduled_at, created_at) between ? and ?', [$from->utc(), $to->utc()])
            ->orderByDesc('id')->get();
        $stats = $this->stats($store, $posts);

        $rows = $posts->map(fn (SocialPost $p) => [
            'id' => $p->id, 'video_id' => $p->social_video_id, 'platform' => $p->platform, 'account' => $p->account_name, 'status' => $p->status,
            'at' => ($p->published_at ?? $p->scheduled_at ?? $p->created_at)?->toIso8601String(), 'link' => $p->link,
            'views' => $p->views, 'likes' => $p->likes, 'comments' => $p->comments,
            'clicks' => $p->clicks, ...$stats[$p->utmContent()] ?? self::zero(),
        ]);
        $videos = $posts->groupBy('social_video_id')->map(function (Collection $group) use ($rows) {
            $v = $group->first()->video;
            $mine = $rows->whereIn('id', $group->pluck('id'));

            return [
                'video_id' => $group->first()->social_video_id, 'product' => $v?->product?->title, 'product_id' => $v?->product_id, 'image_url' => $v?->image?->url(),
                'posts' => $group->count(), 'published' => $group->where('status', 'published')->count(), 'platforms' => $group->pluck('platform')->unique()->values(),
                ...self::sum($mine),
            ];
        })->sortByDesc(fn ($v) => [$v['revenue'], $v['orders'], $v['visits'], $v['clicks']])->values();

        $other = $this->otherVisits($store, $from, $to);
        $platforms = collect(array_keys(self::HOSTS))->map(fn ($platform) => [
            'platform' => $platform, 'posts' => $posts->where('platform', $platform)->count(),
            ...self::sum($rows->where('platform', $platform)), 'other_visits' => $other[$platform] ?? 0,
        ])->filter(fn ($p) => $p['posts'] || $p['other_visits'])->values();

        return ['totals' => ['posts' => $posts->count(), 'published' => $posts->where('status', 'published')->count(), ...self::sum($rows)],
            'posts' => $rows->values()->all(), 'videos' => $videos->all(), 'platforms' => $platforms->all()];
    }

    /** utm_content => visits, carts, orders, revenue (all the link's visits, whenever they happened) */
    private function stats(Store $store, Collection $posts): array
    {
        if ($posts->isEmpty()) {
            return [];
        }
        $tags = $posts->map(fn (SocialPost $p) => $p->utmContent())->all();
        $base = DB::table('analytics_sessions')->where('analytics_sessions.store_id', $store->id)->whereIn('utm_content', $tags);
        $out = [];
        foreach ((clone $base)->selectRaw('utm_content, COUNT(*) as visits, SUM(CASE WHEN added_to_cart THEN 1 ELSE 0 END) as carts')->groupBy('utm_content')->get() as $r) {
            $out[$r->utm_content] = ['visits' => (int) $r->visits, 'carts' => (int) $r->carts, 'orders' => 0, 'revenue' => 0];
        }
        $paid = Order::PAID_STATUSES;
        $orders = (clone $base)->join('orders', 'orders.id', '=', 'analytics_sessions.order_id')->whereIn('orders.financial_status', $paid)
            ->selectRaw('utm_content, COUNT(DISTINCT orders.id) as orders, SUM((orders.total - orders.refunded_total) / orders.exchange_rate) as revenue')
            ->groupBy('utm_content')->get();
        foreach ($orders as $r) {
            $out[$r->utm_content]['orders'] = (int) $r->orders;
            $out[$r->utm_content]['revenue'] = (int) round((float) $r->revenue);
        }

        return $out;
    }

    /** Social visits from each platform that came without a post's link (profile link, shared URL…) */
    private function otherVisits(Store $store, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $out = [];
        foreach (self::HOSTS as $platform => $host) {
            $out[$platform] = DB::table('analytics_sessions')->where('store_id', $store->id)->whereBetween('started_at', [$from->utc(), $to->utc()])
                ->where('source', 'social')->whereNull('utm_content')
                ->where(fn ($q) => $q->where('utm_source', $platform)->orWhere('referrer_host', 'like', "%{$host}"))->count();
        }

        return $out;
    }

    private static function zero(): array
    {
        return ['visits' => 0, 'carts' => 0, 'orders' => 0, 'revenue' => 0];
    }

    private static function sum(Collection $rows): array
    {
        // views / likes: only where the platform reports them (connected accounts); null when none does
        $known = fn (string $k) => $rows->contains(fn ($r) => $r[$k] !== null) ? (int) $rows->sum($k) : null;

        return ['views' => $known('views'), 'likes' => $known('likes'), 'clicks' => (int) $rows->sum('clicks'), 'visits' => (int) $rows->sum('visits'), 'carts' => (int) $rows->sum('carts'),
            'orders' => (int) $rows->sum('orders'), 'revenue' => (int) $rows->sum('revenue')];
    }
}
