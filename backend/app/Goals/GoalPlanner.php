<?php

namespace App\Goals;

use App\Analytics\AdReport;
use App\Currency\ExchangeRates;
use App\Models\OperatorMemory;
use App\Models\Product;
use App\Models\Store;
use App\Operator\Operator;
use App\Operator\OperatorSettings;
use App\Profit\ProfitReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Goal planning (目标拆解): the merchant sets a few numbers, the store works out what a month needs and what today needs.
 *
 *   needed contribution = profit target + ad budget + AI budget          (those come off contribution)
 *   orders              = needed contribution ÷ contribution per order    (last 30 days, else a careful default)
 *   visitors            = orders ÷ conversion rate                        (last 30 days, else 1%)
 *   paid visitors       = ad budget ÷ cost per ad visit                    (from ad results, else a default)
 *   organic visitors    = the rest: SEO pages, Google Shopping, social, outreach
 *
 * Then the month's pace (profit so far, projected month end), the main bottleneck (catalog, traffic, conversion or
 * margin) and today's quotas for the AI manager. Quotas never exceed the merchant's own limits; nothing here spends money.
 */
class GoalPlanner
{
    public const DEFAULTS = [
        'monthly_profit' => 0.0,     // net profit target for a month, store currency (0 = not set)
        'min_margin_pct' => 30.0,    // contribution margin floor (after goods, fees, shipping, returns)
        'ad_budget_month' => 0.0,    // store currency
        'focus' => '',               // market and product focus, in the merchant's words
    ];

    /** Careful assumptions until the store has its own numbers */
    public const ASSUME = ['aov' => 40.0, 'contribution_margin_pct' => 35.0, 'conversion_pct' => 1.0, 'cost_per_ad_visit' => 0.60];

    public const MIN_ORDERS_FOR_ACTUALS = 5;

    public const MIN_VISITS_FOR_ACTUALS = 300;

    /** Today's targets per pace: push (far behind), steady, hold (on target), margin (selling at too thin a margin) */
    public const QUOTAS = [
        'push' => ['publish_per_day' => 5, 'seo_pages_per_day' => 3, 'sourcing_searches_per_day' => 3, 'enroll_per_day' => 30],
        'steady' => ['publish_per_day' => 3, 'seo_pages_per_day' => 2, 'sourcing_searches_per_day' => 2, 'enroll_per_day' => 20],
        'hold' => ['publish_per_day' => 1, 'seo_pages_per_day' => 1, 'sourcing_searches_per_day' => 1, 'enroll_per_day' => 10],
        'margin' => ['publish_per_day' => 1, 'seo_pages_per_day' => 2, 'sourcing_searches_per_day' => 2, 'enroll_per_day' => 20],
    ];

    public static function settings(Store $store): array
    {
        $s = array_intersect_key((array) ($store->settings['goal'] ?? []), self::DEFAULTS);
        $out = [...self::DEFAULTS, ...$s];
        foreach (['monthly_profit', 'min_margin_pct', 'ad_budget_month'] as $k) {
            $out[$k] = (float) $out[$k];
        }
        $out['focus'] = (string) $out['focus'];
        $out['ai_budget_usd'] = (float) OperatorSettings::get($store)['max_usd_per_month'];

        return $out;
    }

    /** Save the goals; the AI budget is the AI manager's monthly budget; profit and margin become pinned KPIs */
    public static function save(Store $store, array $data): array
    {
        $cur = self::settings($store);
        $next = [
            'monthly_profit' => round(max(0, (float) ($data['monthly_profit'] ?? $cur['monthly_profit'])), 2),
            'min_margin_pct' => round(max(0, min(90, (float) ($data['min_margin_pct'] ?? $cur['min_margin_pct']))), 1),
            'ad_budget_month' => round(max(0, (float) ($data['ad_budget_month'] ?? $cur['ad_budget_month'])), 2),
            'focus' => mb_substr(trim((string) ($data['focus'] ?? $cur['focus'])), 0, 500),
        ];
        $settings = $store->settings ?? [];
        $settings['goal'] = $next;
        $store->settings = $settings;
        $store->save();
        if (isset($data['ai_budget_usd'])) {
            OperatorSettings::save($store, ['max_usd_per_month' => max(1, (float) $data['ai_budget_usd'])]);
        }
        self::syncKpis($store, $next);

        return self::settings($store->fresh());
    }

    /** The goals as the AI manager's KPIs (kept in step: edited here, not by hand) */
    private static function syncKpis(Store $store, array $g): void
    {
        $kpis = [
            'profit' => [$g['monthly_profit'], __('本月净利润（目标拆解）')],
            'margin' => [$g['min_margin_pct'], __('贡献利润率（目标拆解）')],
        ];
        foreach ($kpis as $metric => [$target, $title]) {
            $row = OperatorMemory::where('kind', 'kpi')->where('source', 'goal')->get()->first(fn ($m) => ($m->data['metric'] ?? null) === $metric);
            if ($target <= 0) {
                $row?->delete();

                continue;
            }
            $row ??= new OperatorMemory(['kind' => 'kpi', 'source' => 'goal']);
            $row->fill(['title' => $title, 'pinned' => true, 'data' => ['metric' => $metric, 'target' => $target, 'period' => 'month', 'market_id' => null]])->save();
        }
    }

    public function plan(Store $store): array
    {
        $g = self::settings($store);
        $tz = $store->timezone ?: 'UTC';
        $now = CarbonImmutable::now($tz);
        $profit = app(ProfitReport::class);
        $last30 = $profit->build($store, $now->subDays(29)->startOfDay(), $now->endOfDay())['totals'];
        $month = $profit->build($store, $now->startOfMonth(), $now)['totals'];
        $usd = (float) (app(ExchangeRates::class)->rate('USD', $store->baseCurrency()) ?? 1.0);
        $visits30 = (int) DB::table('analytics_sessions')->where('store_id', $store->id)->whereBetween('started_at', [$now->subDays(29)->startOfDay()->utc(), $now->utc()])->count();
        $ads = rescue(fn () => app(AdReport::class)->build($store, $now->subDays(29)->startOfDay(), $now->endOfDay())['totals'], null, false);

        // Assumptions: the store's own numbers once there are enough of them
        $haveOrders = $last30['orders'] >= self::MIN_ORDERS_FOR_ACTUALS;
        $haveVisits = $visits30 >= self::MIN_VISITS_FOR_ACTUALS;
        $perOrder = $haveOrders ? $last30['contribution'] / 100 / $last30['orders'] : self::ASSUME['aov'] * self::ASSUME['contribution_margin_pct'] / 100;
        $conversion = $haveVisits && $last30['orders'] > 0 ? $last30['orders'] / $visits30 * 100 : self::ASSUME['conversion_pct'];
        $perAdVisit = $ads && $ads['paid_sessions'] >= 50 && $ads['spend'] > 0 ? $ads['spend'] / 100 / $ads['paid_sessions'] : self::ASSUME['cost_per_ad_visit'] * $usd;
        $aiBudget = $g['ai_budget_usd'] * $usd;

        // Work back from the target
        $days = $now->daysInMonth;
        $needed = $g['monthly_profit'] + $g['ad_budget_month'] + $aiBudget;
        $orders = $perOrder > 0 ? (int) ceil($needed / $perOrder) : null;
        $visitors = $orders !== null && $conversion > 0 ? (int) ceil($orders / ($conversion / 100)) : null;
        $paid = $perAdVisit > 0 ? (int) floor($g['ad_budget_month'] / $perAdVisit) : 0;

        // This month's pace
        $elapsed = max(0.02, min(1, ($now->day - 1 + $now->hour / 24) / $days));
        $mtd = $month['profit'] / 100;
        $projected = round($mtd / $elapsed, 2);
        $set = $g['monthly_profit'] > 0;
        $pace = $set ? $projected / $g['monthly_profit'] : null;
        $margin30 = $last30['contribution_margin'];
        $lowMargin = $haveOrders && $margin30 !== null && $margin30 < $g['min_margin_pct'];
        $mode = ! $set ? 'steady' : ($lowMargin ? 'margin' : ($pace < 0.6 ? 'push' : ($pace < 1 ? 'steady' : 'hold')));

        // Today's quotas, never above the merchant's limits
        $limits = OperatorSettings::get($store)['limits'];
        $quotas = [];
        foreach (self::QUOTAS[$mode] as $k => $v) {
            $quotas[$k] = min($v, (int) ($limits[$k] ?? $v));
        }

        $r2 = fn ($v) => $v === null ? null : round($v, 2);
        $health = app(BrandHealth::class);
        $brand = $health->measure($store);

        return [
            'goal' => $g, 'set' => $set, 'currency' => $store->baseCurrency(), 'mode' => $mode,
            'assumptions' => ['contribution_per_order' => $r2($perOrder), 'conversion_pct' => round($conversion, 2), 'cost_per_ad_visit' => $r2($perAdVisit),
                'from_actuals' => ['orders' => $haveOrders, 'visits' => $haveVisits, 'ads' => (bool) ($ads && $ads['paid_sessions'] >= 50)], 'ai_budget' => $r2($aiBudget)],
            'month_needs' => ['contribution' => $r2($needed), 'orders' => $orders, 'visitors' => $visitors, 'paid_visitors' => min($paid, $visitors ?? $paid),
                'organic_visitors' => $visitors === null ? null : max(0, $visitors - $paid)],
            'day_needs' => ['orders' => $orders === null ? null : round($orders / $days, 1), 'visitors' => $visitors === null ? null : (int) ceil($visitors / $days)],
            'last_30_days' => ['orders' => $last30['orders'], 'visitors' => $visits30, 'contribution_margin' => $margin30, 'profit' => $r2($last30['profit'] / 100)],
            'month' => ['profit' => $r2($mtd), 'projected' => $projected, 'target' => $g['monthly_profit'], 'elapsed_pct' => (int) round($elapsed * 100),
                'on_track' => $set ? $projected >= $g['monthly_profit'] : null, 'gap' => $set ? $r2(max(0, $g['monthly_profit'] - $projected)) : null],
            'quotas' => $quotas,
            'bottlenecks' => [...$this->bottlenecks($store, $g, $visits30, $visitors, $conversion, $haveVisits, $lowMargin, $margin30), ...$health->advice($brand)],
            'brand' => $brand,
        ];
    }

    /** What holds the goal back most, first; each with what the store does about it */
    private function bottlenecks(Store $store, array $g, int $visits30, ?int $visitors, float $conversion, bool $haveVisits, bool $lowMargin, ?float $margin): array
    {
        $out = [];
        $active = Product::where('status', 'active')->count();
        if ($lowMargin) {
            $out[] = ['code' => 'margin', 'message' => __('贡献利润率 :m% 低于目标 :f%：先给亏钱和薄利的商品调价或下架，少上新品', ['m' => $margin, 'f' => $g['min_margin_pct']])];
        }
        if ($active < 20) {
            $out[] = ['code' => 'catalog', 'message' => __('在售商品只有 :n 件：先补到 20 件以上，再谈流量', ['n' => $active])];
        }
        if ($visitors !== null && $visits30 < $visitors * 0.5) {
            $out[] = ['code' => 'traffic', 'message' => $g['ad_budget_month'] > 0
                ? __('访客不够：近 30 天 :v 人，目标每月约 :t 人。多写 SEO 页、上 Google 免费商品展示，并把广告预算集中在卖得好的商品上', ['v' => $visits30, 't' => $visitors])
                : __('访客不够：近 30 天 :v 人，目标每月约 :t 人。没有广告预算时只能靠 SEO、Google 免费商品展示、社媒和开发信，见效通常要 2–4 个月', ['v' => $visits30, 't' => $visitors])];
        }
        if ($haveVisits && $conversion < 1) {
            $out[] = ['code' => 'conversion', 'message' => __('转化率 :c% 偏低：优化主推商品的图片、价格、评价和运费说明', ['c' => round($conversion, 2)])];
        }

        return $out;
    }

    /** Short version for the AI manager's daily facts */
    public function brief(Store $store): ?array
    {
        $p = $this->plan($store);
        if (! $p['set']) {
            return null;
        }

        return ['monthly_profit_target' => $p['goal']['monthly_profit'], 'contribution_margin_floor_pct' => $p['goal']['min_margin_pct'],
            'ad_budget_month' => $p['goal']['ad_budget_month'], 'focus' => $p['goal']['focus'] ?: null, 'pace' => $p['mode'],
            'month' => $p['month'], 'needs_per_day' => $p['day_needs'], 'todays_quotas' => $p['quotas'],
            'bottlenecks' => array_column($p['bottlenecks'], 'message'),
            'brand_health' => array_map(fn ($m) => ['value' => $m['value'], 'target' => $m['target']], $p['brand'])];
    }
}
