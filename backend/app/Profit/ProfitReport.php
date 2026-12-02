<?php

namespace App\Profit;

use App\Ai\AiModels;
use App\Console\Commands\ExpireUnpaidOrders;
use App\Currency\ExchangeRates;
use App\Models\Market;
use App\Models\Order;
use App\Models\OperatorRun;
use App\Models\Store;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Profit ledger (利润台账): what the store really made, not just what it sold. Per paid order (store currency, minor):
 *
 *   net sales     = amount paid + gift card part − tax − refunds   (at the order's exchange rate)
 *   − goods       = cost at the time of sale × units kept          (order_items.unit_cost)
 *   − payment fee = fee % × amount charged + fixed fee              (online payments only)
 *   − shipping    = the store's own cost to ship one order          (not for in-store pickup)
 *   − reserve     = reserve % × net sales                           (returns still to come)
 *   = contribution
 *
 * For the period, ad spend and the store's AI spend come off the total too: profit = contribution − ads − AI.
 * Breakdowns by product (order costs shared by each line's share of the order) and by country site.
 */
class ProfitReport
{
    public function build(Store $store, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $s = ProfitSettings::get($store);
        $orders = Order::whereIn('financial_status', Order::PAID_STATUSES)->whereBetween('created_at', [$from->utc(), $to->utc()])
            ->with('items:id,order_id,product_id,title,quantity,refunded_quantity,total,unit_cost')
            ->get(['id', 'market_id', 'payment_gateway', 'pickup_status', 'total', 'gift_card_total', 'tax_total', 'refunded_total', 'exchange_rate', 'created_at']);

        $zero = ['orders' => 0, 'units' => 0, 'revenue' => 0.0, 'goods' => 0.0, 'fees' => 0.0, 'shipping' => 0.0, 'reserve' => 0.0];
        $totals = $zero;
        $products = [];
        $markets = [];
        $missing = 0;
        foreach ($orders as $o) {
            $rate = (float) $o->exchange_rate ?: 1.0;
            $revenue = max(0, ((int) $o->total + (int) $o->gift_card_total - (int) $o->tax_total - (int) $o->refunded_total) / $rate);
            $fee = in_array($o->payment_gateway, ExpireUnpaidOrders::ONLINE, true) ? (int) $o->total / $rate * $s['payment_fee_pct'] / 100 + $s['payment_fee_fixed'] * 100 : 0.0;
            $ship = $o->pickup_status ? 0.0 : $s['shipping_cost_per_order'] * 100;
            $reserve = $revenue * $s['return_reserve_pct'] / 100;

            $lines = [];
            foreach ($o->items as $i) {
                $kept = max(0, (int) $i->quantity - (int) $i->refunded_quantity);
                if ($kept > 0 && $i->unit_cost === null) {
                    $missing++;
                }
                $lines[] = ['item' => $i, 'kept' => $kept, 'net' => $i->quantity ? (int) $i->total * $kept / (int) $i->quantity : 0, 'goods' => (int) $i->unit_cost * $kept];
            }
            $sumNet = array_sum(array_column($lines, 'net'));
            $row = ['orders' => 1, 'units' => array_sum(array_column($lines, 'kept')), 'revenue' => $revenue,
                'goods' => array_sum(array_column($lines, 'goods')), 'fees' => $fee, 'shipping' => $ship, 'reserve' => $reserve];
            $totals = self::add($totals, $row);
            $markets[$o->market_id ?? 0] = self::add($markets[$o->market_id ?? 0] ?? $zero, $row);

            foreach ($lines as $l) {
                $share = $sumNet > 0 ? $l['net'] / $sumNet : (count($lines) ? 1 / count($lines) : 0);
                $key = $l['item']->product_id ?? 't:'.$l['item']->title;
                $products[$key] = [...self::add($products[$key] ?? $zero, ['orders' => 1, 'units' => $l['kept'], 'revenue' => $revenue * $share,
                    'goods' => $l['goods'], 'fees' => $fee * $share, 'shipping' => $ship * $share, 'reserve' => $reserve * $share]),
                    'product_id' => $l['item']->product_id, 'label' => $l['item']->title];
            }
        }

        $ads = (int) DB::table('ad_spend')->where('store_id', $store->id)->whereBetween('date', [$from->toDateString(), $to->toDateString()])->sum('spend');
        $adsByMarket = DB::table('ad_spend')->where('store_id', $store->id)->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('market_id')->selectRaw('market_id, SUM(spend) as spend')->pluck('spend', 'market_id');
        $usd = (float) (app(ExchangeRates::class)->rate('USD', $store->baseCurrency()) ?? 1.0);
        $aiUsd = (float) OperatorRun::withoutGlobalScope('store')->where('store_id', $store->id)->whereBetween('created_at', [$from->utc(), $to->utc()])->sum('cost_usd')
            + (float) DB::table('ai_usage')->where('store_id', $store->id)->whereBetween('created_at', [$from->utc(), $to->utc()])->sum('cost_usd');
        $ai = $aiUsd * 100 * $usd;

        $names = Market::pluck('name', 'id');
        $marketRows = [];
        foreach ($markets as $id => $m) {
            $marketRows[] = [...self::finish($m, (int) ($adsByMarket[$id ?: ''] ?? 0)), 'key' => $id ?: 'main', 'label' => $id ? ($names[$id] ?? '#'.$id) : __('主站点')];
        }
        $productRows = array_map(fn ($p) => [...self::finish($p), 'key' => $p['product_id'] ?? $p['label'], 'product_id' => $p['product_id'], 'label' => $p['label']], array_values($products));
        usort($productRows, fn ($a, $b) => $b['contribution'] <=> $a['contribution']);
        usort($marketRows, fn ($a, $b) => $b['revenue'] <=> $a['revenue']);

        $t = self::finish($totals, $ads);
        $t['ai'] = (int) round($ai);
        $t['profit'] = $t['contribution'] - $t['ads'] - $t['ai'];
        $t['profit_margin'] = $t['revenue'] > 0 ? round($t['profit'] / $t['revenue'] * 100, 1) : null;

        return ['settings' => $s, 'totals' => $t, 'products' => $productRows, 'markets' => $marketRows,
            'notes' => self::notes($s, $t, $missing, $productRows)];
    }

    /** Contribution margin % (after goods, fees, shipping and reserve) for the AI manager's KPIs; null without sales */
    public function margin(Store $store, CarbonImmutable $from, CarbonImmutable $to): ?float
    {
        return $this->build($store, $from, $to)['totals']['contribution_margin'];
    }

    private static function add(array $a, array $b): array
    {
        foreach (['orders', 'units', 'revenue', 'goods', 'fees', 'shipping', 'reserve'] as $k) {
            $a[$k] = ($a[$k] ?? 0) + ($b[$k] ?? 0);
        }

        return $a;
    }

    /** Rounded minor units, contribution and margins */
    private static function finish(array $r, int $ads = 0): array
    {
        $out = ['orders' => (int) $r['orders'], 'units' => (int) $r['units']];
        foreach (['revenue', 'goods', 'fees', 'shipping', 'reserve'] as $k) {
            $out[$k] = (int) round($r[$k]);
        }
        $out['contribution'] = $out['revenue'] - $out['goods'] - $out['fees'] - $out['shipping'] - $out['reserve'];
        $out['contribution_margin'] = $out['revenue'] > 0 ? round($out['contribution'] / $out['revenue'] * 100, 1) : null;
        $out['ads'] = $ads;
        $out['after_ads'] = $out['contribution'] - $ads;

        return $out;
    }

    private static function notes(array $s, array $t, int $missing, array $products): array
    {
        $notes = [];
        if ($s['shipping_cost_per_order'] <= 0) {
            $notes[] = __('还没有设置每单运费成本，利润会偏高：在「成本设置」里填上你实际付给物流或供应商的运费');
        }
        if ($missing) {
            $notes[] = __(':n 条订单明细没有成本价，按 0 计算，利润会偏高：给这些商品填上成本价', ['n' => $missing]);
        }
        if ($t['revenue'] > 0 && $t['profit'] < 0) {
            $notes[] = __('这段时间整体亏损：先停掉亏钱的商品和广告，或者调高售价');
        }
        $losing = array_filter($products, fn ($p) => $p['contribution'] < 0);
        if ($losing) {
            $notes[] = __(':n 个商品卖一单亏一单（扣掉成本、手续费和运费后为负）：调价或下架', ['n' => count($losing)]);
        }

        return $notes;
    }
}
