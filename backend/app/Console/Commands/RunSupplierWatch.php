<?php

namespace App\Console\Commands;

use App\Collect\SupplierWatch;
use App\Models\Store;
use App\Ops\OpsAlerts;
use App\Tenancy\CurrentStore;
use Illuminate\Console\Command;

/** Daily: re-read supplier pages of products on sale (App\Collect\SupplierWatch); delisted or now-unprofitable products go back to draft. */
class RunSupplierWatch extends Command
{
    protected $signature = 'lumee:supplier-watch {--store= : Only this store id} {--limit=40 : Products per store}';

    protected $description = 'Check supplier pages of products on sale for delisted products and cost increases';

    public function handle(SupplierWatch $watch, CurrentStore $current): int
    {
        $stores = Store::where('status', 'active')->when($this->option('store'), fn ($q, $id) => $q->whereKey($id))->get();
        foreach ($stores as $store) {
            $current->set($store);
            $r = OpsAlerts::inOwnerLocale($store, fn () => rescue(fn () => $watch->run($store, max(1, (int) $this->option('limit'))), null));
            if ($r && $r['checked']) {
                $this->line("#{$store->id}: ".json_encode($r));
            }
        }
        $current->set(null);

        return self::SUCCESS;
    }
}
