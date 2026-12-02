<?php

namespace App\Console\Commands;

use App\Models\Store;
use App\Ops\OwnerDigest;
use App\Tenancy\CurrentStore;
use Illuminate\Console\Command;

/** Hourly: each store's morning email to its owner (App\Ops\OwnerDigest), once a day at 8:00 store time. */
class SendOwnerDigests extends Command
{
    protected $signature = 'lumee:owner-digest {--store= : Only this store id} {--force : Send now, whatever the hour}';

    protected $description = 'Email each store owner the morning summary: yesterday\'s orders and profit, the AI manager\'s work, what waits for them';

    public function handle(OwnerDigest $digest, CurrentStore $current): int
    {
        $sent = 0;
        $stores = Store::where('status', 'active')->with('owner')->when($this->option('store'), fn ($q, $id) => $q->whereKey($id))->get();
        foreach ($stores as $store) {
            if (! $this->option('force') && ! OwnerDigest::due($store)) {
                continue;
            }
            $current->set($store);
            $sent += (int) rescue(fn () => $digest->send($store), false);
        }
        $current->set(null);
        $this->info("Sent {$sent} owner digest(s).");

        return self::SUCCESS;
    }
}
