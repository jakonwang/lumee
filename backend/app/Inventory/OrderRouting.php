<?php

namespace App\Inventory;

use App\Models\InventoryLevel;
use App\Models\Location;
use App\Models\Market;
use App\Models\Order;

/**
 * Which location fulfils an order. A pickup order is fulfilled where it is picked up; otherwise the first location
 * (in the market's routing order, see Locations::forMarket) that has stock for every line wins, else the one with
 * the most lines in stock, else the first one. The choice is stored on orders.location_id, and stock is taken
 * there (and put back there on refunds and cancellations).
 */
class OrderRouting
{
    /** Choose and store the order's location (keeps one already set). Returns the location id. */
    public static function assign(Order $order): int
    {
        if ($order->location_id) {
            return (int) $order->location_id;
        }
        $order->loadMissing('items');
        $id = self::choose(
            (int) $order->store_id,
            $order->market_id ? Market::withoutGlobalScope('store')->find($order->market_id) : null,
            $order->shipping_address['country'] ?? null,
            $order->items->filter(fn ($i) => $i->variant_id)->map(fn ($i) => [(int) $i->variant_id, (int) $i->quantity])->values()->all(),
            self::pickupLocationId($order),
        );
        $order->forceFill(['location_id' => $id])->save();

        return $id;
    }

    /**
     * @param  array<int, array{0:int,1:int}>  $lines  [variant id, quantity]
     */
    public static function choose(int $storeId, ?Market $market, ?string $country, array $lines, ?int $pickupLocationId = null): int
    {
        if ($pickupLocationId && Location::withoutGlobalScope('store')->where('store_id', $storeId)->whereKey($pickupLocationId)->exists()) {
            return $pickupLocationId;
        }
        $candidates = Locations::forMarket($market, $storeId, $country);
        if ($candidates->isEmpty()) {
            return Locations::defaultId($storeId);
        }
        if (! $lines || $candidates->count() === 1) {
            return $candidates->first()->id;
        }
        $need = [];
        foreach ($lines as [$variantId, $qty]) {
            $need[$variantId] = ($need[$variantId] ?? 0) + $qty;
        }
        $stock = InventoryLevel::withoutGlobalScope('store')->whereIn('location_id', $candidates->pluck('id'))->whereIn('variant_id', array_keys($need))
            ->get(['location_id', 'variant_id', 'available'])->groupBy('location_id');

        $best = null;
        $bestCovered = -1;
        foreach ($candidates as $l) {
            $levels = ($stock[$l->id] ?? collect())->keyBy('variant_id');
            $covered = 0;
            foreach ($need as $variantId => $qty) {
                if ((int) ($levels[$variantId]->available ?? 0) >= $qty) {
                    $covered++;
                }
            }
            if ($covered === count($need)) {
                return $l->id;   // everything ships from one place
            }
            if ($covered > $bestCovered) {
                [$best, $bestCovered] = [$l->id, $covered];
            }
        }

        return $best ?? $candidates->first()->id;
    }

    /** The location behind a pickup order (stored with the shipping method at checkout). */
    public static function pickupLocationId(Order $order): ?int
    {
        $m = (array) $order->shipping_method;

        return ($m['type'] ?? null) === 'pickup' && ! empty($m['pickup']['location_id']) ? (int) $m['pickup']['location_id'] : null;
    }
}
