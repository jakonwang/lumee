<?php

namespace App\Console\Commands;

use App\LeadFinder\LeadSettings;
use App\Models\OperatorAction;
use App\Models\OperatorRun;
use App\Models\Store;
use App\Operator\Operator;
use App\Operator\OperatorSettings;
use App\Operator\RunOperator;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Hourly: for every store whose AI store manager is on, start the run that is due in store time (weekly review,
 * daily plan or hourly check; one at a time), and drop approval requests nobody answered in time.
 */
class RunStoreOperators extends Command
{
    protected $signature = 'lumee:operator';

    protected $description = 'Start the AI store manager runs that are due (hourly check, daily plan, weekly review) and expire old approvals';

    public function handle(): int
    {
        $n = 0;
        $expired = 0;
        Store::where('status', 'active')->get()->each(function (Store $store) use (&$n, &$expired) {
            $s = OperatorSettings::get($store);
            $expired += $this->expireApprovals($store, (int) $s['approval_expires_hours']);
            if (! $s['enabled'] || ! LeadSettings::anthropicKey($store)) {
                return;
            }
            $busy = $this->runs($store)->where('kind', '!=', 'chat')->whereIn('status', ['queued', 'running'])->where('created_at', '>=', now()->subHour())->exists();
            if ($busy || Operator::monthSpent($store) >= (float) $s['max_usd_per_month']) {
                return;
            }
            $kind = $this->due($store, $s['schedule'], CarbonImmutable::now($store->timezone ?: 'UTC'));
            if (! $kind) {
                return;
            }
            $run = new OperatorRun(['trigger' => 'schedule', 'kind' => $kind, 'status' => 'queued']);
            $run->forceFill(['store_id' => $store->id])->save();
            RunOperator::dispatch($run->id);
            $n++;
        });
        $this->info("Started {$n} store manager run(s), expired {$expired} approval request(s).");

        return self::SUCCESS;
    }

    /** A failed daily plan or weekly review (AI busy, network, a crash) is tried again the next hour, this many times in all */
    public const ATTEMPTS = 3;

    /** weekly, then daily, then hourly; null when nothing is due */
    public function due(Store $store, array $schedule, CarbonImmutable $now): ?string
    {
        $isWeeklyDay = $now->dayOfWeekIso === (int) $schedule['weekly_day'];
        // Still to do in this period: no run that worked (or is under way), and attempts left
        $owed = function (string $kind, CarbonImmutable $since) use ($store) {
            $runs = $this->runs($store)->where('trigger', 'schedule')->where('kind', $kind)->where('created_at', '>=', $since->utc());

            return ! (clone $runs)->where('status', '!=', 'failed')->exists() && (clone $runs)->count() < self::ATTEMPTS;
        };

        if ($isWeeklyDay && $now->hour >= (int) $schedule['weekly_hour'] && $owed('weekly', $now->startOfWeek())) {
            return 'weekly';
        }
        if ($now->hour >= (int) $schedule['daily_hour'] && $owed('daily', $now->startOfDay())) {
            return 'daily';
        }
        $runHour = $now->hour === (int) $schedule['daily_hour'] || ($isWeeklyDay && $now->hour === (int) $schedule['weekly_hour']);
        if (! empty($schedule['hourly']) && ! $runHour
            && ! $this->runs($store)->where('kind', '!=', 'chat')->where('created_at', '>=', now()->subMinutes(55))->exists()) {
            return 'hourly';
        }

        return null;
    }

    private function runs(Store $store)
    {
        return OperatorRun::withoutGlobalScope('store')->where('store_id', $store->id);
    }

    private function expireApprovals(Store $store, int $hours): int
    {
        return OperatorAction::withoutGlobalScope('store')->where('store_id', $store->id)->where('status', 'pending')
            ->where('created_at', '<', now()->subHours(max(1, $hours)))
            ->update(['status' => 'blocked', 'approval' => 'expired', 'decided_at' => now()]);
    }
}
