<?php

namespace App\Operator\Toolkit;

use App\Analytics\AdReport;
use App\Models\Market;
use App\Models\OperatorAction;
use App\Models\OperatorMemory;
use App\Models\OperatorTask;
use App\Models\Store;
use App\Operator\Tools;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Ads (广告 ROAS 建议): spend, attributed revenue, ROAS and CPA per platform, market and campaign (App\Analytics\AdReport).
 * There is no connection to the ad platforms, so the AI never changes a budget: a budget change is a recommendation
 * the merchant carries out (a to-do), kept as a decision in its memory so the next review can check it.
 */
class Ads extends ToolkitGroup
{
    public const MAX_CHANGE_PCT = 50;

    public static function meta(): array
    {
        return [
            'ad_report' => ['area' => 'ads', 'risk' => 'read', 'label' => '查看广告报告'],
            'recommend_ad_budget' => ['area' => 'ads', 'limit' => 'ad_recommendations_per_day', 'period' => 'day', 'risk' => 'low', 'default' => 'auto', 'undo' => true, 'label' => '广告预算建议'],
        ];
    }

    public function definitions(Tools $ctx, array $settings): array
    {
        return [
            self::def($ctx, 'ad_report', 'Ad results over 7, 14 or 30 days: spend, paid visits, attributed orders and revenue, ROAS, CPA, conversion and CPC, per platform, per market and per campaign (store currency), plus the plain-language findings. Spend comes from what the merchant imported.', [
                'days' => ['type' => 'integer', 'enum' => [7, 14, 30]],
            ]),
            self::def($ctx, 'recommend_ad_budget', 'Recommend a budget change for a platform / market / campaign to the merchant (you can\'t change ad budgets yourself): it becomes a to-do for them. Base it on ad_report (ROAS, CPA, enough data), at most ±'.self::MAX_CHANGE_PCT.'% per step.', [
                'platform' => ['type' => 'string', 'enum' => array_keys(AdReport::LABELS)],
                'market_id' => ['type' => ['integer', 'null']],
                'campaign' => ['type' => 'string'],
                'change_pct' => ['type' => 'integer', 'description' => '-'.self::MAX_CHANGE_PCT.' to +'.self::MAX_CHANGE_PCT],
                'reason' => self::reason(),
            ], ['platform', 'change_pct']),
        ];
    }

    public function act(string $name, array $in, int $remaining): array
    {
        return match ($name) {
            'ad_report' => [$this->report(in_array((int) ($in['days'] ?? 7), [7, 14, 30], true) ? (int) $in['days'] : 7)],
            'recommend_ad_budget' => $this->recommend($in),
        };
    }

    public function undo(OperatorAction $a): void
    {
        OperatorTask::whereKey((int) ($a->undo['task_id'] ?? 0))->update(['status' => 'dismissed']);
        OperatorMemory::whereKey((int) ($a->undo['memory_id'] ?? 0))->delete();
    }

    public static function build(Store $store, int $days): array
    {
        $tz = $store->timezone ?: 'UTC';
        $to = CarbonImmutable::now($tz)->endOfDay();

        return app(AdReport::class)->build($store, $to->subDays($days - 1)->startOfDay(), $to);
    }

    private function report(int $days): array
    {
        $r = self::build($this->store(), $days);
        $row = fn (array $x) => ['name' => $x['label'], 'spend' => self::major($x['spend']), 'paid_visits' => $x['paid_sessions'], 'orders' => $x['orders'],
            'revenue' => self::major($x['revenue']), 'roas' => $x['roas'], 'cpa' => self::major($x['cpa']), 'conversion_pct' => $x['conversion'], 'cpc' => self::major($x['cpc'])];

        return [
            'days' => $days, 'currency' => $this->store()->baseCurrency(), 'has_spend' => $r['has_spend'],
            'totals' => ['spend' => self::major($r['totals']['spend']), 'revenue' => self::major($r['totals']['revenue']), 'orders' => $r['totals']['orders'],
                'roas' => $r['totals']['roas'], 'cpa' => self::major($r['totals']['cpa'])],
            'platforms' => array_map(fn ($x) => ['platform' => $x['key'], ...$row($x)], $r['platforms']),
            'markets' => array_map(fn ($x) => ['market_id' => $x['key'] ?: null, ...$row($x)], $r['markets']),
            'campaigns' => array_map($row, array_slice($r['campaigns'], 0, 12)),
            'findings' => array_slice($r['insights'], 0, 6),
        ];
    }

    private function recommend(array $in): array
    {
        $platform = (string) ($in['platform'] ?? '');
        if (! isset(AdReport::LABELS[$platform])) {
            throw new RuntimeException('不认识这个广告平台');
        }
        $change = (int) ($in['change_pct'] ?? 0);
        if ($change === 0 || abs($change) > self::MAX_CHANGE_PCT) {
            throw new RuntimeException('预算变动要在 ±1–'.self::MAX_CHANGE_PCT.'% 之间');
        }
        $market = ! empty($in['market_id']) ? (Market::find((int) $in['market_id']) ?? throw new RuntimeException('找不到这个市场')) : null;
        $campaign = Str::limit(trim((string) ($in['campaign'] ?? '')), 80, '');
        $scope = AdReport::LABELS[$platform].($market ? ' · '.$market->name : '').($campaign !== '' ? ' · '.$campaign : '');
        $title = ($change > 0 ? '提高' : '降低').'广告预算 '.abs($change).'%：'.$scope;
        $why = Str::limit(trim((string) ($in['reason'] ?? '')), 480, '');
        $r = self::build($this->store(), 14);
        $p = collect($r['platforms'])->firstWhere('key', $platform);
        $numbers = $p ? '近 14 天：花费 '.self::money($p['spend']).'，收入 '.self::money($p['revenue']).'，ROAS '.($p['roas'] ?? '—').'，订单 '.$p['orders'] : '近 14 天没有这个平台的数据';
        $task = Tasks::add($this->ctx, ['area' => 'ads', 'title' => $title, 'body' => trim($numbers."\n".$why), 'priority' => abs($change) >= 30 ? 'high' : 'normal']);
        $memory = OperatorMemory::create(['kind' => 'decision', 'source' => 'ai', 'title' => Str::limit($title, 190, ''), 'body' => Str::limit($numbers, 900, ''),
            'data' => ['platform' => $platform, 'market_id' => $market?->id, 'campaign' => $campaign ?: null, 'change_pct' => $change, 'roas' => $p['roas'] ?? null],
            'expires_at' => now()->addDays(60)]);

        return [['task_id' => $task->id, 'title' => $title, 'note' => '已作为待办交给商家执行'], ['operator_task', $task->id], ['task_id' => $task->id, 'memory_id' => $memory->id]];
    }
}
