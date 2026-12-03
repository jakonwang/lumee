<?php

namespace App\Markets;

use App\Models\Store;
use App\Tenancy\CurrentStore;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;
use Throwable;

/** Queue job: one-click global sites (see GlobalSites), then product translations for the new languages. */
class SetupGlobalSites implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public int $storeId, public array $regions, public array $options)
    {
        $this->onQueue(\App\Support\Queues::SLOW);   // long work: its own worker
    }

    public function handle(CurrentStore $current, GlobalSites $sites): void
    {
        $store = Store::find($this->storeId);
        if (! $store) {
            return;
        }
        $current->set($store);
        try {
            GlobalSites::setStatus($store, ['status' => 'running', 'step' => 'sites', 'started_at' => now()->toIso8601String(), 'finished_at' => null, 'error' => null, 'log' => []]);
            if (isset($this->options['auto_switch'])) {
                GeoRouting::save($store->fresh(), $this->options['auto_switch'] ? 'redirect' : 'suggest');
            }
            $made = $sites->setup($store, $this->regions, $this->options);
            $translate = ($this->options['translate'] ?? true) && \App\Collect\CollectAi::ready($store);
            if ($made && $translate) {
                TranslateMarketProducts::dispatch($store->id);
            }
            GlobalSites::setStatus($store, ['status' => 'done', 'step' => null, 'finished_at' => now()->toIso8601String(), 'made' => count($made),
                'translating' => $made && $translate]);
            \App\Storefront\PageCache::bump($store->id);
        } catch (Throwable $e) {
            report($e);
            GlobalSites::setStatus($store, ['status' => 'failed', 'finished_at' => now()->toIso8601String(), 'error' => Str::limit($e->getMessage(), 300)]);
        } finally {
            $current->set(null);
        }
    }
}
