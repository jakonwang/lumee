<?php

namespace App\Services;

use App\Catalog\SmartCollections;
use App\Inventory\Locations;
use App\Marketing\StockAlerts;
use App\Models\InventoryAdjustment;
use App\Models\InventoryLevel;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Storefront\PageCache;

/**
 * Every stock change goes through here (or the ProductVariant "saved" hook for editor/import saves),
 * so each variant has a history: who/what changed it, by how much, where, and what was left. Stock is kept per
 * location (inventory_levels); product_variants.inventory_quantity is the total over all locations.
 */
class Inventory
{
    /** Reason used by the model hook while a block runs (editor = "edit", CSV = "import", API = "api"). */
    private static string $reason = 'edit';

    public static function as(string $reason, callable $fn): mixed
    {
        $prev = self::$reason;
        self::$reason = $reason;
        try {
            return $fn();
        } finally {
            self::$reason = $prev;
        }
    }

    public static function currentReason(): string
    {
        return self::$reason;
    }

    /**
     * Add (or remove, with a negative delta) stock at a location (the store's default location when none is given)
     * and log it. The level changes with an atomic SQL increment; product_variants.inventory_quantity is then
     * recomputed as the sum over all locations (the total the storefront, feeds and collections read).
     */
    public static function change(int $variantId, int $delta, string $reason, ?int $orderId = null, ?string $note = null, ?int $locationId = null): void
    {
        if ($delta === 0) {
            return;
        }
        $v = ProductVariant::withoutGlobalScope('store')->find($variantId, ['id', 'store_id', 'product_id', 'inventory_quantity']);
        if (! $v) {
            return;
        }
        $before = (int) $v->inventory_quantity;
        $locationId ??= Locations::defaultId((int) $v->store_id);
        self::ensureLevels($v);
        $level = fn () => InventoryLevel::withoutGlobalScope('store')->where('location_id', $locationId)->where('variant_id', $v->id);
        if ($level()->increment('available', $delta) === 0) {
            InventoryLevel::withoutGlobalScope('store')->insertOrIgnore([
                'store_id' => $v->store_id, 'location_id' => $locationId, 'variant_id' => $v->id, 'available' => 0, 'reserved' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $level()->increment('available', $delta);
        }
        $after = self::syncTotal($v->id);
        $v->inventory_quantity = $after;

        self::log($v, $delta, $reason, $orderId, $note, $locationId);
        if ($delta > 0) {
            rescue(fn () => app(StockAlerts::class)->restocked($v->id, $before, $after));
        }
        if (($before > 0) !== ($after > 0)) {   // in / out of stock → "stock" rules
            PageCache::bump($v->store_id);   // cached pages show "Sold out" / back in stock right away
            rescue(fn () => app(SmartCollections::class)->syncProduct(Product::withoutGlobalScope('store')->find($v->product_id)));
        }
    }

    /** Set the count at one location (stocktake); returns the change. */
    public static function set(int $variantId, int $available, string $reason, int $locationId, ?string $note = null): int
    {
        $v = ProductVariant::withoutGlobalScope('store')->find($variantId, ['id', 'store_id', 'product_id', 'inventory_quantity']);
        if (! $v) {
            return 0;
        }
        self::ensureLevels($v);
        $current = (int) InventoryLevel::withoutGlobalScope('store')->where('location_id', $locationId)->where('variant_id', $variantId)->value('available');
        self::change($variantId, $available - $current, $reason, null, $note, $locationId);

        return $available - $current;
    }

    /** inventory_quantity = SUM(levels.available). Plain query (no model events: the caller logs the change). */
    public static function syncTotal(int $variantId): int
    {
        $total = (int) InventoryLevel::withoutGlobalScope('store')->where('variant_id', $variantId)->sum('available');
        ProductVariant::withoutGlobalScope('store')->whereKey($variantId)->update(['inventory_quantity' => $total]);

        return $total;
    }

    /**
     * A variant without any level yet (created before locations, or inserted directly) keeps its stock at the default
     * location. A total written straight to the database (SQL, old code) wins too: the difference goes to the default location.
     */
    public static function ensureLevels(ProductVariant $v): void
    {
        $q = fn () => InventoryLevel::withoutGlobalScope('store')->where('variant_id', $v->id);
        if ($q()->exists()) {
            $drift = (int) $v->inventory_quantity - (int) $q()->sum('available');
            if ($drift !== 0) {
                $locationId = Locations::defaultId((int) $v->store_id);
                if ($q()->where('location_id', $locationId)->increment('available', $drift) === 0) {
                    InventoryLevel::withoutGlobalScope('store')->insert([
                        'store_id' => $v->store_id, 'location_id' => $locationId, 'variant_id' => $v->id, 'available' => $drift, 'reserved' => 0,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }

            return;
        }
        InventoryLevel::withoutGlobalScope('store')->insertOrIgnore([
            'store_id' => $v->store_id, 'location_id' => Locations::defaultId((int) $v->store_id), 'variant_id' => $v->id,
            'available' => (int) $v->inventory_quantity, 'reserved' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * The editor, CSV import or API set inventory_quantity on the model itself: the difference goes to the default
     * location, so the levels keep adding up to the total. Returns the location id used.
     */
    public static function absorbDirectChange(ProductVariant $v, int $before, int $after, bool $created): int
    {
        $locationId = Locations::defaultId((int) $v->store_id);
        $q = fn () => InventoryLevel::withoutGlobalScope('store')->where('variant_id', $v->id);
        if ($created || ! $q()->exists()) {
            InventoryLevel::withoutGlobalScope('store')->updateOrInsert(
                ['location_id' => $locationId, 'variant_id' => $v->id],
                ['store_id' => $v->store_id, 'available' => $after, 'reserved' => 0, 'created_at' => now(), 'updated_at' => now()],
            );

            return $locationId;
        }
        if ($q()->where('location_id', $locationId)->increment('available', $after - $before) === 0) {
            InventoryLevel::withoutGlobalScope('store')->insert([
                'store_id' => $v->store_id, 'location_id' => $locationId, 'variant_id' => $v->id, 'available' => $after - $before, 'reserved' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $total = (int) $q()->sum('available');
        if ($total !== $after) {   // the levels had drifted: the total that was typed wins, on the default location
            $q()->where('location_id', $locationId)->increment('available', $after - $total);
        }

        return $locationId;
    }

    public static function log(ProductVariant $v, int $delta, string $reason, ?int $orderId = null, ?string $note = null, ?int $locationId = null): void
    {
        $user = request()?->user();
        InventoryAdjustment::withoutGlobalScope('store')->forceCreate([
            'store_id' => $v->store_id,
            'product_id' => $v->product_id,
            'variant_id' => $v->id,
            'location_id' => $locationId,
            'delta' => $delta,
            'quantity_after' => (int) $v->inventory_quantity,
            'reason' => $reason,
            'order_id' => $orderId,
            'user_id' => $user instanceof User ? $user->id : null,
            'note' => $note !== null ? mb_substr($note, 0, 255) : null,
            'created_at' => now(),
        ]);
    }
}
