<?php

namespace App\Console\Commands;

use App\Models\Store;
use App\Ops\Doctor;
use App\Ops\OpsAlerts;
use App\Tenancy\CurrentStore;
use Illuminate\Console\Command;

/** Hourly: every active store's self-check (App\Ops\Doctor); critical issues are emailed to the owner once a day. */
class RunDoctor extends Command
{
    protected $signature = 'lumee:doctor {--store= : Only this store id}';

    protected $description = 'Check each store can take and fulfil orders and its automation is healthy; repair what is safe, alert the owner';

    public function handle(Doctor $doctor, CurrentStore $current): int
    {
        $stores = Store::where('status', 'active')->when($this->option('store'), fn ($q, $id) => $q->whereKey($id))->get();
        $critical = 0;
        $alerts = 0;
        foreach ($stores as $store) {
            $current->set($store);
            // In the owner's language: the report shows on their home page and is emailed to them
            $report = OpsAlerts::inOwnerLocale($store, fn () => rescue(fn () => $doctor->run($store), null));
            if ($report) {
                $critical += collect($report['issues'])->where('level', 'critical')->count();
                $alerts += OpsAlerts::inOwnerLocale($store, fn () => OpsAlerts::fromDoctor($store, $report));
                foreach ($report['fixed'] as $f) {
                    $this->line("#{$store->id} {$f}");
                }
            }
        }
        $current->set(null);
        $this->info("Checked {$stores->count()} store(s): {$critical} critical issue(s), {$alerts} alert(s) sent.");

        return self::SUCCESS;
    }
}
