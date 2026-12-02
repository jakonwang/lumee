<?php

namespace App\Promotions;

use App\Models\Order;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\Store;
use App\Operator\OperatorSettings;
use App\Storefront\GoogleAttributes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Bundles (组合套装): products sold together for a little less (Promotion type bundle, see App\Promotions\Promotions).
 * Suggestions pair products a shopper would wear together and that the store can afford to discount:
 *   - both on sale, in stock, with a cost price;
 *   - different kinds (earrings + necklace, not two pairs of earrings) — from the product type or title;
 *   - prices in the same range (the dearer at most 2.5× the cheaper);
 *   - the same product line or collection rates higher, and so do products that sell;
 *   - the largest of 15 / 10 / 5 % off that keeps every variant of both above the margin floor;
 *   - not already in a running bundle together.
 * Runs with the store as the current store.
 */
class Bundles
{
    public const PERCENTS = [15, 10, 5];

    public const MAX_RATIO = 2.5;

    /** A bundle ends after this many days at most, so it's looked at again */
    public const MAX_DAYS = 60;

    /** @return list<array{product_ids: int[], titles: string[], percent: int, set_price: float, set_price_after: float, margin_after_pct: float, reason: string}> */
    public function suggest(Store $store, int $limit = 5): array
    {
        $floor = (int) (OperatorSettings::get($store)['limits']['min_margin_pct'] ?? 40);
        $products = Product::active()->with('variants:id,product_id,price,cost,inventory_quantity')->get(['id', 'title', 'product_type', 'product_line_id', 'test_status'])
            ->filter(fn (Product $p) => $p->variants->isNotEmpty() && $p->variants->every(fn ($v) => (int) $v->cost > 0) && $p->variants->contains(fn ($v) => $v->inventory_quantity > 0))
            ->map(fn (Product $p) => ['p' => $p, 'kind' => GoogleAttributes::category($p->product_type, (string) $p->title), 'price' => (int) $p->variants->min(fn ($v) => (int) $v->getAttributes()['price'])])
            ->filter(fn ($x) => $x['kind'] !== null && $x['price'] > 0)->values();
        if ($products->count() < 2) {
            return [];
        }
        $ids = $products->pluck('p.id')->all();
        $collections = DB::table('collection_product')->whereIn('product_id', $ids)->get()->groupBy('product_id')->map(fn ($r) => $r->pluck('collection_id')->all());
        $sold = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')->where('orders.store_id', $store->id)
            ->whereIn('orders.financial_status', Order::PAID_STATUSES)->where('orders.created_at', '>=', now()->subDays(90))->whereIn('order_items.product_id', $ids)
            ->groupBy('order_items.product_id')->selectRaw('order_items.product_id, SUM(order_items.quantity) as n')->pluck('n', 'product_id');
        $taken = $this->running()->map(fn (Promotion $p) => self::key((array) ($p->config['product_ids'] ?? [])))->flip();

        $pairs = [];
        foreach ($products as $i => $a) {
            foreach ($products->slice($i + 1) as $b) {
                if ($a['kind'] === $b['kind'] || max($a['price'], $b['price']) > min($a['price'], $b['price']) * self::MAX_RATIO) {
                    continue;
                }
                $pair = [$a['p']->id, $b['p']->id];
                if ($taken->has(self::key($pair))) {
                    continue;
                }
                $percent = collect(self::PERCENTS)->first(fn ($pct) => $this->marginAfter([$a['p'], $b['p']], $pct) >= $floor);
                if ($percent === null) {
                    continue;
                }
                $sameLine = $a['p']->product_line_id && $a['p']->product_line_id === $b['p']->product_line_id;
                $sameCollection = (bool) array_intersect($collections[$a['p']->id] ?? [], $collections[$b['p']->id] ?? []);
                $score = ($sameLine ? 3 : 0) + ($sameCollection ? 2 : 0) + min(5, (int) ($sold[$a['p']->id] ?? 0) + (int) ($sold[$b['p']->id] ?? 0))
                    + (in_array('hot', [$a['p']->test_status, $b['p']->test_status], true) ? 2 : 0);
                $set = $a['price'] + $b['price'];
                $pairs[] = ['score' => $score, 'product_ids' => $pair, 'titles' => [$a['p']->title, $b['p']->title], 'percent' => $percent,
                    'set_price' => round($set / 100, 2), 'set_price_after' => round($set * (100 - $percent) / 10000, 2),
                    'margin_after_pct' => round($this->marginAfter([$a['p'], $b['p']], $percent), 1),
                    'reason' => trim(($sameLine ? __('同一产品线') : ($sameCollection ? __('同一分类') : __('能搭配佩戴'))).__('，一个是:a，一个是:b', ['a' => $a['p']->product_type ?: __('饰品'), 'b' => $b['p']->product_type ?: __('饰品')]))];
            }
        }
        usort($pairs, fn ($x, $y) => [$y['score'], $y['margin_after_pct']] <=> [$x['score'], $x['margin_after_pct']]);

        return array_map(fn ($x) => array_diff_key($x, ['score' => 1]), array_slice($pairs, 0, $limit));
    }

    /**
     * Checks a bundle before it is created: 2–3 products on sale, a discount within the merchant's maximum, every
     * variant above the margin floor after it, and not the same set as a running bundle.
     *
     * @return Collection<int, Product>
     */
    public function check(Store $store, array $productIds, int $percent): Collection
    {
        $s = OperatorSettings::get($store)['limits'];
        $max = (int) ($s['max_discount_pct'] ?? 30);
        $floor = (int) ($s['min_margin_pct'] ?? 40);
        $ids = array_values(array_unique(array_map('intval', $productIds)));
        if (count($ids) < 2 || count($ids) > 3) {
            throw new RuntimeException('组合套装要 2–3 个商品');
        }
        if ($percent < 1 || $percent > $max) {
            throw new RuntimeException("套装折扣只能在 1–{$max}% 之间（商家设定的上限）");
        }
        $products = Product::active()->with('variants:id,product_id,price,cost')->whereIn('id', $ids)->get();
        if ($products->count() !== count($ids)) {
            throw new RuntimeException('有商品不存在或没有在售');
        }
        foreach ($products as $p) {
            if ($p->variants->contains(fn ($v) => ! $v->cost)) {
                throw new RuntimeException("「{$p->title}」没有成本价，无法确认折后毛利");
            }
        }
        $m = $this->marginAfter($products->all(), $percent);
        if ($m < $floor) {
            throw new RuntimeException("打 {$percent}% 后最低毛利只有 ".round($m, 1)."%，低于底线 {$floor}%");
        }
        if ($this->running()->contains(fn (Promotion $p) => self::key((array) ($p->config['product_ids'] ?? [])) === self::key($ids))) {
            throw new RuntimeException('这几个商品已经有一个进行中的套装了');
        }

        return $products;
    }

    /** The running bundle this product is part of (the newest), or null */
    public function forProduct(Product $product): ?Promotion
    {
        return $this->running()->filter(fn (Promotion $p) => in_array($product->id, array_map('intval', (array) ($p->config['product_ids'] ?? [])), true))
            ->sortByDesc('id')->first();
    }

    /** @return Collection<int, Promotion> */
    private function running(): Collection
    {
        // On the storefront the running promotions are already loaded once for the request (prices, cart): reuse them
        $promotions = app(Promotions::class);
        if ($promotions->enabled()) {
            return $promotions->active()->where('type', 'bundle')->values();
        }

        return Promotion::where('type', 'bundle')->active()->get();
    }

    /** Lowest margin (%) over every variant of these products after $percent off */
    private function marginAfter(array $products, int $percent): float
    {
        $low = 100.0;
        foreach ($products as $p) {
            foreach ($p->variants as $v) {
                $price = (int) $v->getAttributes()['price'] * (100 - $percent) / 100;
                $low = min($low, $price > 0 ? ($price - (int) $v->cost) / $price * 100 : -100);
            }
        }

        return $low;
    }

    private static function key(array $ids): string
    {
        $ids = array_map('intval', $ids);
        sort($ids);

        return implode(',', $ids);
    }
}
