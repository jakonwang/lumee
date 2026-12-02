<?php

namespace App\Operator\Toolkit;

use App\Markets\MarketContext;
use App\Models\Market;
use App\Models\MarketPrice;
use App\Models\OperatorAction;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Operator\Tools;
use App\Storefront\PageCache;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Pricing per market (分市场定价): the AI reads prices, costs, margins and sales per country site and may set a
 * market's fixed price for a variant (App\Models\MarketPrice, recorded in the price history for the EU 30-day
 * rule). Guardrails are code: never below the margin floor, never more than one step from the current price.
 */
class Pricing extends ToolkitGroup
{
    public static function meta(): array
    {
        return [
            'list_market_prices' => ['area' => 'pricing', 'risk' => 'read', 'label' => '查看分市场价格'],
            'set_market_price' => ['area' => 'pricing', 'limit' => 'price_changes_per_day', 'period' => 'day', 'risk' => 'high', 'default' => 'approve', 'undo' => true, 'label' => '调整市场价格'],
        ];
    }

    public function definitions(Tools $ctx, array $settings): array
    {
        $floor = (int) ($settings['limits']['min_margin_pct'] ?? 40);
        $step = (int) ($settings['limits']['max_price_change_pct'] ?? 15);

        return [
            self::def($ctx, 'list_market_prices', 'Prices per country site (market): for each variant the store price, cost, margin, and per market the price shoppers pay there (fixed or converted), compare-at price, currency, margin there and paid orders in the last 30 days. Without product_id: the 30 best sellers.', [
                'product_id' => ['type' => 'integer'],
            ]),
            self::def($ctx, 'set_market_price', "Set one variant's fixed price in one market (major units in the market's currency, e.g. 39.90). Refused when the margin would fall below {$floor}% or the price moves more than {$step}% from the current one: change prices step by step, based on sales and margin. Never invent a higher compare-at price.", [
                'variant_id' => ['type' => 'integer'], 'market_id' => ['type' => 'integer'],
                'price' => ['type' => 'number', 'description' => "Major units in the market's currency"], 'reason' => self::reason(),
            ], ['variant_id', 'market_id', 'price']),
        ];
    }

    public function act(string $name, array $in, int $remaining): array
    {
        return match ($name) {
            'list_market_prices' => [$this->list(isset($in['product_id']) ? (int) $in['product_id'] : null)],
            'set_market_price' => $this->set($in),
        };
    }

    public function propose(string $name, array $in): array
    {
        $c = $this->check($in);

        return [...$in, 'current_price' => self::major($c['current']), 'currency' => $c['market']->currency, 'new_margin_pct' => $c['margin'], 'change_pct' => $c['change']];
    }

    public function undo(OperatorAction $a): void
    {
        $u = (array) $a->undo;
        $row = MarketPrice::where('market_id', (int) ($u['market_id'] ?? 0))->where('variant_id', (int) ($u['variant_id'] ?? 0))->first();
        if ($row && $row->price !== (int) ($u['set'] ?? 0)) {
            throw new RuntimeException('这个价格之后又被改过，请在市场设置里处理');
        }
        if ($u['price'] === null) {
            $row?->delete();
        } else {
            MarketPrice::updateOrCreate(['market_id' => (int) $u['market_id'], 'variant_id' => (int) $u['variant_id']],
                ['price' => (int) $u['price'], 'compare_at_price' => $u['compare_at_price'] === null ? null : (int) $u['compare_at_price']]);
        }
        PageCache::bump($this->store()->id);
    }

    private function list(?int $productId): array
    {
        $store = $this->store();
        $since = now()->subDays(30);
        $query = ProductVariant::with('product:id,title,status');
        if ($productId) {
            $query->where('product_id', $productId);
        } else {
            $top = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')->where('orders.store_id', $store->id)
                ->whereIn('orders.financial_status', Order::PAID_STATUSES)->where('orders.created_at', '>=', $since)->whereNotNull('order_items.variant_id')
                ->groupBy('order_items.variant_id')->orderByRaw('SUM(order_items.quantity) DESC')->limit(30)->pluck('order_items.variant_id');
            $top->isEmpty() ? $query->whereHas('product', fn ($q) => $q->where('status', 'active'))->latest('id')->limit(30) : $query->whereIn('id', $top);
        }
        $variants = $query->get();
        $markets = Market::where('enabled', true)->orderBy('position')->get();
        $fixed = MarketPrice::whereIn('variant_id', $variants->pluck('id'))->get()->groupBy('variant_id');
        $orders = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')->where('orders.store_id', $store->id)
            ->whereIn('orders.financial_status', Order::PAID_STATUSES)->where('orders.created_at', '>=', $since)->whereIn('order_items.variant_id', $variants->pluck('id'))
            ->groupBy('order_items.variant_id', 'orders.market_id')->selectRaw('order_items.variant_id, orders.market_id, COUNT(DISTINCT orders.id) as n')->get()
            ->groupBy('variant_id');
        $ctx = app(MarketContext::class);

        return ['store_currency' => $store->baseCurrency(), 'min_margin_pct' => $this->setting('min_margin_pct', 40),
            'max_price_change_pct' => $this->setting('max_price_change_pct', 15),
            'variants' => $variants->map(function (ProductVariant $v) use ($markets, $fixed, $orders, $ctx) {
                $price = (int) $v->getAttributes()['price'];
                $cost = $v->cost === null ? null : (int) $v->cost;
                $byMarket = collect($orders[$v->id] ?? [])->pluck('n', 'market_id');

                return ['variant_id' => $v->id, 'product_id' => $v->product_id, 'title' => $v->product?->title.($v->title && $v->title !== 'Default' ? ' · '.$v->title : ''),
                    'price' => self::major($price), 'cost' => self::major($cost), 'margin_pct' => self::margin($price, $cost),
                    'orders_30d_main_site' => (int) ($byMarket[''] ?? 0),
                    'markets' => $markets->map(function (Market $m) use ($v, $price, $cost, $fixed, $byMarket, $ctx) {
                        $row = collect($fixed[$v->id] ?? [])->firstWhere('market_id', $m->id);
                        $rate = $m->rate($this->store());
                        $p = $row?->price ?? $ctx->within($m, fn () => $ctx->convertPrice($price));

                        return ['market_id' => $m->id, 'market' => $m->name, 'currency' => $m->currency, 'price' => self::major($p),
                            'compare_at' => self::major($row?->compare_at_price), 'fixed' => (bool) $row,
                            'margin_pct' => $rate && $cost !== null ? self::margin($p, $cost * $rate) : null, 'orders_30d' => (int) ($byMarket[$m->id] ?? 0)];
                    })->all()];
            })->all()];
    }

    /** Guardrails, the same for a request and for the real change */
    private function check(array $in): array
    {
        $v = ProductVariant::find((int) ($in['variant_id'] ?? 0)) ?? throw new RuntimeException('找不到这个规格');
        $market = Market::find((int) ($in['market_id'] ?? 0)) ?? throw new RuntimeException('找不到这个市场');
        $rate = $market->rate($this->store()) ?: throw new RuntimeException("还没有 {$market->currency} 的汇率，无法计算毛利");
        $new = Money::toMinor($in['price'] ?? 0);
        if ($new <= 0) {
            throw new RuntimeException('价格必须大于 0');
        }
        if ($v->cost === null || (int) $v->cost <= 0) {
            throw new RuntimeException('这个规格没有成本价，无法确认毛利，请商家先填写成本');
        }
        $row = MarketPrice::where('market_id', $market->id)->where('variant_id', $v->id)->first();
        $ctx = app(MarketContext::class);
        $current = $row?->price ?? $ctx->within($market, fn () => $ctx->convertPrice((int) $v->getAttributes()['price']));
        $margin = self::margin($new, (int) $v->cost * $rate);
        $floor = $this->setting('min_margin_pct', 40);
        if ($margin < $floor) {
            throw new RuntimeException("新价格的毛利只有 {$margin}%，低于商家设定的底线 {$floor}%");
        }
        $change = $current > 0 ? round(($new - $current) / $current * 100, 1) : 0.0;
        $step = $this->setting('max_price_change_pct', 15);
        if (abs($change) > $step) {
            throw new RuntimeException("价格变动 {$change}%，超过了单次上限 {$step}%（现价 ".Money::format($current)." {$market->currency}）");
        }

        return ['variant' => $v, 'market' => $market, 'row' => $row, 'new' => $new, 'current' => $current, 'margin' => $margin, 'change' => $change];
    }

    private function set(array $in): array
    {
        ['variant' => $v, 'market' => $m, 'row' => $row, 'new' => $new, 'current' => $current, 'margin' => $margin, 'change' => $change] = $this->check($in);
        $compare = $row?->compare_at_price;
        $saved = MarketPrice::updateOrCreate(['market_id' => $m->id, 'variant_id' => $v->id],
            ['price' => $new, 'compare_at_price' => $compare !== null && $compare > $new ? $compare : null]);   // a compare-at that isn't above the price is dropped
        PageCache::bump($this->store()->id);

        return [['variant_id' => $v->id, 'market' => $m->name, 'currency' => $m->currency, 'from' => self::major($current), 'price' => self::major($new),
            'change_pct' => $change, 'margin_pct' => $margin, 'title' => $v->product?->title],
            ['product', $v->product_id],
            ['market_id' => $m->id, 'variant_id' => $v->id, 'set' => $saved->price, 'price' => $row?->price, 'compare_at_price' => $row?->compare_at_price]];
    }
}
