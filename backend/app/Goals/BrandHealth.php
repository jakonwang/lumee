<?php

namespace App\Goals;

use App\Content\BrandKit;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use Illuminate\Support\Facades\DB;

/**
 * Brand health (品牌健康): is the store turning from a dropshipping shop into a brand? Four numbers with targets:
 *   repeat     — share of paid orders (90 days) from customers who had ordered before         target ≥ 20%
 *   organic    — share of visits (30 days) that did not come from paid ads                    target ≥ 40%
 *   rating     — published reviews and their average                                           target ≥ 4.5
 *   focus      — share of products on sale inside the brand's categories and price band        target ≥ 80%
 * A number is null until there is enough data to mean something.
 */
class BrandHealth
{
    public const TARGETS = ['repeat' => 20, 'organic' => 40, 'rating' => 4.5, 'focus' => 80];

    public function measure(Store $store): array
    {
        // Repeat purchases: an order whose customer had an earlier paid order
        $orders = Order::whereIn('financial_status', Order::PAID_STATUSES)->where('created_at', '>=', now()->subDays(90))->whereNotNull('customer_id');
        $total = (clone $orders)->count();
        $repeat = (clone $orders)->whereExists(fn ($q) => $q->from('orders as p')->whereColumn('p.customer_id', 'orders.customer_id')
            ->whereColumn('p.id', '<', 'orders.id')->whereIn('p.financial_status', Order::PAID_STATUSES))->count();

        // Visits that were not paid for
        $visits = DB::table('analytics_sessions')->where('store_id', $store->id)->where('started_at', '>=', now()->subDays(30));
        $allVisits = (clone $visits)->count();
        $organic = (clone $visits)->where('source', '!=', 'paid')->count();

        // Reviews
        $reviews = DB::table('product_reviews')->where('store_id', $store->id)->where('status', 'published');
        $reviewCount = (clone $reviews)->count();
        $rating = $reviewCount ? round((float) (clone $reviews)->avg('rating'), 2) : null;

        // Focus: products on sale that fit the brand kit
        $kit = BrandKit::for($store);
        $focused = $kit->all()['categories'] || $kit->all()['price_min'] > 0 || $kit->all()['price_max'] > 0;
        $active = Product::where('status', 'active')->with('variants:id,product_id,price')->get(['id', 'title', 'product_type', 'tags']);
        $fit = $focused ? $active->filter(fn (Product $p) => $kit->misfit($p->product_type, (array) $p->tags, (string) $p->title,
            $p->variants->min(fn ($v) => (int) $v->getAttributes()['price'])) === null)->count() : null;

        $pct = fn (int $part, int $of, int $min) => $of >= $min ? round($part / $of * 100, 1) : null;
        $m = [
            'repeat' => ['value' => $pct($repeat, $total, 20), 'orders' => $total, 'target' => self::TARGETS['repeat']],
            'organic' => ['value' => $pct($organic, $allVisits, 100), 'visits' => $allVisits, 'target' => self::TARGETS['organic']],
            'rating' => ['value' => $reviewCount >= 3 ? $rating : null, 'reviews' => $reviewCount, 'target' => self::TARGETS['rating']],
            'focus' => ['value' => $focused && $active->count() ? round($fit / $active->count() * 100, 1) : null, 'set' => $focused,
                'outside' => $focused ? $active->count() - $fit : null, 'target' => self::TARGETS['focus']],
        ];
        foreach ($m as $k => $row) {
            $m[$k]['ok'] = $row['value'] === null ? null : $row['value'] >= $row['target'];
        }

        return $m;
    }

    /** What to do about the brand, for the plan's bottlenecks (after the money ones) */
    public function advice(array $m): array
    {
        $out = [];
        if (! $m['focus']['set']) {
            $out[] = ['code' => 'focus', 'message' => __('还没有定主营品类和价格带：在「内容工坊 › 品牌规范」里用 AI 生成品牌资料，选定 1–2 个品类')];
        } elseif ($m['focus']['ok'] === false) {
            $out[] = ['code' => 'focus', 'message' => __(':n 件在售商品不在主营品类或价格带里：店铺像杂货铺会伤品牌，逐步下架或换成主营品类', ['n' => $m['focus']['outside']])];
        }
        if ($m['rating']['value'] === null && $m['repeat']['orders'] > 0) {
            $out[] = ['code' => 'reviews', 'message' => __('真实评价还不到 3 条：确认发货后的求评邮件已开启，新品页没有评价会影响转化')];
        }

        return $out;
    }
}
