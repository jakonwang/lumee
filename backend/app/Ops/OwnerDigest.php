<?php

namespace App\Ops;

use App\Goals\GoalPlanner;
use App\Models\OperatorAction;
use App\Models\OperatorRun;
use App\Models\OperatorTask;
use App\Models\Store;
use App\Orders\Dropship;
use App\Profit\ProfitReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

/**
 * The owner's morning email (经营日报): yesterday's orders, sales and profit, the month against the goal, what the AI
 * manager did, and what is waiting for the owner (approvals, orders to buy from suppliers, urgent to-dos, self-check).
 * Sent once a day at HOUR in the store's time zone, in the owner's admin language; the owner can switch it off.
 * Runs with the store as the current store.
 */
class OwnerDigest
{
    public const HOUR = 8;

    public static function enabled(Store $store): bool
    {
        return (bool) ($store->settings['digest']['enabled'] ?? true);
    }

    public static function setEnabled(Store $store, bool $on): void
    {
        $settings = $store->settings ?? [];
        $settings['digest'] = ['enabled' => $on];
        $store->settings = $settings;
        $store->save();
    }

    /** Is it this store's morning, and today's email not sent yet? */
    public static function due(Store $store, ?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now($store->timezone ?: 'UTC');

        return self::enabled($store) && $store->owner?->email && $now->hour >= self::HOUR
            && ! Cache::has(self::sentKey($store, $now));
    }

    /** @return array{subject: string, lines: list<string>} */
    public function build(Store $store, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now($store->timezone ?: 'UTC');
        $y = $now->subDay();
        $cur = $store->baseCurrency();
        $money = fn (int|float $minor) => $cur.' '.number_format($minor / 100, 2);
        $t = app(ProfitReport::class)->build($store, $y->startOfDay(), $y->endOfDay())['totals'];
        $plan = rescue(fn () => app(GoalPlanner::class)->plan($store), null, false);
        $runs = OperatorRun::whereBetween('created_at', [$y->startOfDay()->utc(), $y->endOfDay()->utc()]);
        $actions = OperatorAction::where('status', 'ok')->whereBetween('created_at', [$y->startOfDay()->utc(), $y->endOfDay()->utc()])->count();
        $pending = OperatorAction::where('status', 'pending')->count();
        $dropship = app(Dropship::class)->counts();
        $urgent = OperatorTask::where('status', 'open')->where('priority', 'high')->count();
        $critical = collect(app(Doctor::class)->latest($store)['issues'])->where('level', 'critical')->pluck('message');

        $lines = [__('昨天（:d）', ['d' => $y->toDateString()]),
            '  '.__(':o 单，净销售额 :r，贡献利润 :c', ['o' => $t['orders'], 'r' => $money($t['revenue']), 'c' => $money($t['contribution'])])];
        if ($plan && $plan['set']) {
            $lines[] = '  '.__('本月已赚 :p，按目前速度月底约 :x（目标 :g）', ['p' => $cur.' '.number_format($plan['month']['profit'], 2),
                'x' => $cur.' '.number_format($plan['month']['projected'], 2), 'g' => $cur.' '.number_format($plan['goal']['monthly_profit'], 2)]);
        }
        $lines[] = '';
        $lines[] = __('AI 店长：运行 :n 次，完成 :a 个动作，AI 花费 $:c', ['n' => (clone $runs)->count(), 'a' => $actions, 'c' => number_format((float) (clone $runs)->sum('cost_usd'), 2)]);
        $lines[] = '';

        $todo = array_values(array_filter([
            $dropship['to_buy'] ? __(':n 个订单待向供应商采购', ['n' => $dropship['to_buy']]).($dropship['late'] ? __('（:n 个已超时）', ['n' => $dropship['late']]) : '') : null,
            $pending ? __(':n 个 AI 店长的操作等你批准', ['n' => $pending]) : null,
            $urgent ? __(':n 条高优先级待办', ['n' => $urgent]) : null,
            ...$critical->map(fn ($m) => __('必须处理：:m', ['m' => $m]))->all(),
        ]));
        $lines[] = $todo ? __('需要你处理：') : __('今天没有需要你处理的事。');
        foreach ($todo as $x) {
            $lines[] = '  · '.$x;
        }
        $lines[] = '';
        $lines[] = __('打开后台：:u', ['u' => rtrim((string) config('lumee.admin_url'), '/')]);
        $lines[] = __('不想收这封邮件：在「AI 店长 › 经营目标」里关掉「每天早上发经营日报」。');

        $subject = $todo ? __(':s 经营日报：:n 件事等你处理', ['s' => $store->name, 'n' => count($todo)]) : __(':s 经营日报：一切正常', ['s' => $store->name]);

        return ['subject' => $subject, 'lines' => $lines];
    }

    /** Send today's email (once) in the owner's language */
    public function send(Store $store, ?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now($store->timezone ?: 'UTC');
        $to = $store->owner?->email;
        if (! $to || ! Cache::add(self::sentKey($store, $now), 1, now()->addHours(30))) {
            return false;
        }
        $mail = OpsAlerts::inOwnerLocale($store, fn () => $this->build($store, $now));
        Mail::raw(implode("\n", [...$mail['lines'], '', '— Lumée']), fn ($m) => $m->to($to)->subject($mail['subject']));

        return true;
    }

    private static function sentKey(Store $store, CarbonImmutable $now): string
    {
        return "lumee:digest:{$store->id}:".$now->toDateString();
    }
}
