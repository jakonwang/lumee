<?php

namespace App\Console\Commands;

use App\LeadFinder\LeadSettings;
use App\Models\OperatorRun;
use App\Models\Store;
use App\Operator\OperatorSettings;
use App\Operator\RunOperator;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** Hourly: stores whose AI store manager is on, whose run hour has come (store time) and that haven't run today. */
class RunStoreOperators extends Command
{
    protected $signature = 'lumee:operator';

    protected $description = 'Start the daily run of the AI store manager for stores that are due';

    public function handle(): int
    {
        $n = 0;
        Store::where('status', 'active')->get()->each(function (Store $store) use (&$n) {
            $s = OperatorSettings::get($store);
            if (! $s['enabled'] || ! LeadSettings::anthropicKey($store)) {
                return;
            }
            $now = CarbonImmutable::now($store->timezone ?: 'UTC');
            if ($now->hour < (int) $s['run_hour']) {
                return;
            }
            $ranToday = OperatorRun::withoutGlobalScope('store')->where('store_id', $store->id)->where('trigger', 'schedule')
                ->where('created_at', '>=', $now->startOfDay()->utc())->exists();
            $busy = OperatorRun::withoutGlobalScope('store')->where('store_id', $store->id)->whereIn('status', ['queued', 'running'])
                ->where('created_at', '>=', now()->subHour())->exists();
            if ($ranToday || $busy) {
                return;
            }
            $run = new OperatorRun(['trigger' => 'schedule', 'status' => 'queued']);
            $run->forceFill(['store_id' => $store->id])->save();
            RunOperator::dispatch($run->id);
            $n++;
        });
        $this->info("Started {$n} store manager run(s).");

        return self::SUCCESS;
    }
}
