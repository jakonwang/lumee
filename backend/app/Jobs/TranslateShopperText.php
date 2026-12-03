<?php

namespace App\Jobs;

use App\I18n\ShopperText;
use App\Models\Store;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Translates the Chinese out of one storefront resource (see ShopperText). Queued a few seconds after the save,
 * once per resource, so a product saved with its options and variants is translated in one go.
 */
class TranslateShopperText implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Seconds to wait after a save: the rest of the same edit (options, variants, specs) lands first */
    public const DELAY = 8;

    public int $tries = 3;

    public array $backoff = [60, 600];

    public int $uniqueFor = 600;

    public function __construct(public int $storeId, public string $type, public int $id) {}

    public static function soon(int $storeId, string $type, int $id): void
    {
        if (! $storeId || ! $id) {
            return;
        }
        // Without a queue worker (sync), wait for the end of the request instead: the edit's options and variants first
        config('queue.default') === 'sync'
            ? self::dispatchAfterResponse($storeId, $type, $id)
            : self::dispatch($storeId, $type, $id)->delay(now()->addSeconds(self::DELAY));
    }

    public function uniqueId(): string
    {
        return "{$this->storeId}:{$this->type}:{$this->id}";
    }

    public function handle(ShopperText $text): void
    {
        $store = Store::find($this->storeId);
        if ($store) {
            $text->fix($store, $this->type, $this->id);
        }
    }
}
