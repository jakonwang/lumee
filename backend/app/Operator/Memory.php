<?php

namespace App\Operator;

use App\Models\Market;
use App\Models\OperatorMemory;
use App\Models\Store;
use App\Themes\DesignInsights;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The AI store manager's memory between runs: the merchant's goals and KPIs (with the actual value so far in
 * the week or month), and what the manager itself noted, learned and decided.
 */
class Memory
{
    /** For the get_memory tool and the run's opening facts */
    public static function forAi(Store $store): array
    {
        $rows = OperatorMemory::current()->latest('id')->get();

        return [
            'goals' => $rows->where('kind', 'goal')->sortByDesc('pinned')->take(10)->map(fn ($m) => self::row($m))->values()->all(),
            'kpis' => self::kpis($store),
            'lessons_and_decisions' => $rows->whereIn('kind', ['lesson', 'decision'])->take(10)->map(fn ($m) => self::row($m))->values()->all(),
            'notes' => $rows->where('kind', 'note')->take(10)->map(fn ($m) => self::row($m))->values()->all(),
        ];
    }

    private static function row(OperatorMemory $m): array
    {
        return array_filter(['kind' => $m->kind, 'title' => $m->title, 'body' => $m->body ? Str::limit($m->body, 400) : null,
            'by' => $m->source, 'pinned' => $m->pinned ?: null, 'date' => $m->created_at?->toDateString()], fn ($v) => $v !== null);
    }

    /** Every KPI the merchant set, with the actual value so far this week / month and the share of the period gone. */
    public static function kpis(Store $store): array
    {
        return OperatorMemory::current()->where('kind', 'kpi')->orderByDesc('pinned')->oldest('id')->get()
            ->map(fn (OperatorMemory $m) => ['id' => $m->id, 'title' => $m->title, ...self::progress($store, (array) $m->data)])->all();
    }

    /** @return array{metric: string, market_id: ?int, period: string, target: float, actual: ?float, period_elapsed_pct: int, on_track: ?bool} */
    public static function progress(Store $store, array $kpi): array
    {
        $metric = (string) ($kpi['metric'] ?? 'revenue');
        $period = ($kpi['period'] ?? 'month') === 'week' ? 'week' : 'month';
        $marketId = isset($kpi['market_id']) && $kpi['market_id'] !== null ? (int) $kpi['market_id'] : null;
        $target = (float) ($kpi['target'] ?? 0);
        $now = CarbonImmutable::now($store->timezone ?: 'UTC');
        $from = $period === 'week' ? $now->startOfWeek() : $now->startOfMonth();
        $end = $period === 'week' ? $now->endOfWeek() : $now->endOfMonth();
        $elapsed = max(0.01, min(1, $from->diffInSeconds($now) / max(1, $from->diffInSeconds($end))));
        $actual = rescue(fn () => self::actual($store, $metric, $marketId, $from, $now), null, false);
        // Totals (revenue, orders) are compared with the pro-rated target; rates (conversion, AOV, ROAS) with the target itself
        $expected = in_array($metric, ['revenue', 'orders', 'profit'], true) ? $target * $elapsed : $target;

        return ['metric' => $metric, 'market_id' => $marketId, 'period' => $period, 'target' => $target, 'actual' => $actual,
            'period_elapsed_pct' => (int) round($elapsed * 100), 'on_track' => $actual === null || $target <= 0 ? null : $actual >= $expected];
    }

    /** revenue in the store currency (major units), conversion in %, AOV in the store currency, ROAS = revenue / ad spend; margin = contribution margin % and profit (store currency) from the profit ledger. */
    public static function actual(Store $store, string $metric, ?int $marketId, CarbonImmutable $from, CarbonImmutable $to): ?float
    {
        if ($metric === 'margin' || $metric === 'profit') {
            // From the profit ledger: margin = contribution margin % (after goods, fees, shipping, returns); profit = after ads and AI too
            $r = app(\App\Profit\ProfitReport::class)->build($store, $from, $to);
            $row = $marketId ? collect($r['markets'])->firstWhere('key', $marketId) : $r['totals'];
            if (! $row) {
                return $metric === 'profit' ? 0.0 : null;
            }

            return $metric === 'margin' ? $row['contribution_margin'] : round(($marketId ? $row['after_ads'] : $row['profit']) / 100, 2);
        }
        $insights = app(DesignInsights::class);
        $market = $marketId ? Market::find($marketId) : null;
        if ($marketId && ! $market) {
            return null;
        }
        $sites = $market ? [$market] : [null, ...Market::where('enabled', true)->get()->all()];
        $sessions = $orders = 0;
        $revenue = 0.0;
        foreach ($sites as $m) {
            $x = $insights->metrics($store, $m, $from->utc(), $to->utc());
            $sessions += $x['sessions'];
            $orders += $x['orders'];
            $revenue += $x['revenue'];
        }
        $revenue = $revenue / 100;   // minor units → store currency

        return match ($metric) {
            'revenue' => round($revenue, 2),
            'orders' => (float) $orders,
            'conversion' => $sessions ? round($orders / $sessions * 100, 2) : 0.0,
            'aov' => $orders ? round($revenue / $orders, 2) : 0.0,
            'roas' => (function () use ($store, $marketId, $from, $to, $revenue) {
                $spend = (int) DB::table('ad_spend')->where('store_id', $store->id)->when($marketId, fn ($q) => $q->where('market_id', $marketId))
                    ->whereBetween('date', [$from->toDateString(), $to->toDateString()])->sum('spend') / 100;

                return $spend > 0 ? round($revenue / $spend, 2) : null;
            })(),
            default => null,
        };
    }

    /** A short version of an action's input for lists (long texts cut) */
    public static function preview(array $input): array
    {
        return array_map(fn ($v) => is_string($v) ? Str::limit(strip_tags($v), 160) : (is_array($v) && count($v) > 10 ? array_slice($v, 0, 10) : $v), $input);
    }
}
