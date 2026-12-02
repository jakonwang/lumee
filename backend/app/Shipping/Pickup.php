<?php

namespace App\Shipping;

use App\Inventory\Locations;
use App\Models\InventoryLevel;
use App\Models\Location;
use App\Models\ShippingRate;
use App\Models\Store;

/**
 * Local pickup and digital delivery as checkout "shipping" options. They're unsaved ShippingRate
 * objects with reserved negative ids, so the rest of checkout (selection, totals, tax, the order's
 * shipping_method) treats them like any rate:
 *   -1                    digital delivery (cart has only digital products)
 *   -100000 - location id pickup at that shop (stable however the shops are reordered)
 *
 * Pickup points are the store's locations with pickup switched on (商品 › 门店与仓库). A shop is offered when it is in
 * the checkout country (or, inside a market, one of the market's countries) and — unless its "pickup requires stock"
 * switch is off — holds every item in the bag. The order keeps the location id, so it is fulfilled (and its stock
 * taken) there.
 */
class Pickup
{
    public const DIGITAL_ID = -1;

    public const ID_BASE = -100000;

    public const MAX_LOCATIONS = 10;

    public static function rateId(int $locationId): int
    {
        return self::ID_BASE - $locationId;
    }

    /** The location id behind a pickup rate id, or null for other rates. */
    public static function locationIdFor(int $rateId): ?int
    {
        return $rateId < self::ID_BASE ? self::ID_BASE - $rateId : null;
    }

    /** The array snapshotted on orders.shipping_method.pickup. */
    public static function present(Location $l): array
    {
        return [
            'location_id' => $l->id,
            'name' => $l->name,
            'address' => $l->addressLine(),
            'hours' => $l->hoursFor() ?: null,
            'instructions' => $l->pickup_instructions,
            'lead_minutes' => $l->pickup_lead_minutes,
            'phone' => $l->phone(),
        ];
    }

    /** @return array{enabled: bool, locations: array<int, array>} */
    public static function settings(Store $store): array
    {
        $locations = Locations::pickupFor(null, $store->id)->take(self::MAX_LOCATIONS)->map(fn (Location $l) => self::present($l))->values()->all();

        return ['enabled' => (bool) $locations, 'locations' => $locations];
    }

    /**
     * Pickup rates for a checkout.
     *
     * @param  array<int, int>  $lines  variant id => quantity of the bag's physical items (empty = skip the stock check)
     * @return ShippingRate[]
     */
    public static function rates(Store $store, ?string $country = null, array $lines = []): array
    {
        $market = app(\App\Markets\MarketContext::class)->market();
        $shops = Locations::pickupForSite($country, $market && $market->store_id === $store->id ? (array) $market->countries : [], $store->id)
            ->take(self::MAX_LOCATIONS);
        if ($shops->isEmpty()) {
            return [];
        }
        $stock = $lines ? InventoryLevel::withoutGlobalScope('store')->whereIn('location_id', $shops->pluck('id'))->whereIn('variant_id', array_keys($lines))
            ->get(['location_id', 'variant_id', 'available'])->groupBy('location_id') : collect();

        $out = [];
        foreach ($shops as $l) {
            if ($lines && ($l->pickup_requires_stock ?? true)) {
                $levels = ($stock[$l->id] ?? collect())->keyBy('variant_id');
                foreach ($lines as $variantId => $qty) {
                    if ((int) ($levels[$variantId]->available ?? 0) < $qty) {
                        continue 2;   // not everything is at this shop
                    }
                }
            }
            $state = $l->openState();
            $r = new ShippingRate(['name' => __('Pick up at :place', ['place' => $l->name]), 'price' => 0]);
            $r->id = self::rateId($l->id);
            $r->description = implode(' · ', array_filter([
                $l->addressLine(),
                $state['today'] ? __('Today :hours', ['hours' => $state['today']]) : ($l->hoursFor() ?: null),
                __('Ready in ~:hours h', ['hours' => $l->leadHours()]),
            ]));
            $out[] = $r;
        }

        return $out;
    }

    public static function digital(): ShippingRate
    {
        $r = new ShippingRate(['name' => __('Digital delivery'), 'price' => 0]);
        $r->id = self::DIGITAL_ID;
        $r->description = __('Download links are emailed after payment');

        return $r;
    }

    /** The pickup location behind a rate id (the shape snapshotted on the order), or null. */
    public static function location(Store $store, int $rateId): ?array
    {
        $id = self::locationIdFor($rateId);
        $l = $id ? Location::withoutGlobalScope('store')->where('store_id', $store->id)->where('pickup_enabled', true)->find($id) : null;

        return $l ? self::present($l) : null;
    }

    /**
     * The old settings screen (enabled + a list of points) kept for API clients: each point becomes (or updates) a
     * shop location with pickup on; shops left out of the list stop offering pickup.
     *
     * @param  array<int, array{name:string, address:string, hours:?string, instructions:?string}>  $points
     */
    public static function syncLegacy(Store $store, bool $enabled, array $points): void
    {
        Locations::defaultFor($store);   // the warehouse exists before any shop, so stock keeps landing there
        $keep = [];
        foreach (array_values($points) as $i => $p) {
            $l = Location::where('name', $p['name'])->first() ?? new Location([
                'code' => self::freeCode('SHOP'), 'type' => 'store', 'ships_online' => false, 'active' => true,
                'priority' => 10 + $i, 'position' => (int) Location::max('position') + 1, 'timezone' => $store->timezone,
                'pickup_requires_stock' => false,   // old pickup points hold no stock of their own (supplied from the warehouse)
            ]);
            $l->fill([
                'name' => $p['name'], 'address' => [...(array) $l->address, 'address1' => $p['address']],
                'hours' => ['days' => $l->hours['days'] ?? [], 'note' => $p['hours'] ?? ''], 'pickup_instructions' => $p['instructions'] ?? null,
                'pickup_enabled' => $enabled,
            ])->save();
            $keep[] = $l->id;
        }
        Location::where('pickup_enabled', true)->whereNotIn('id', $keep ?: [0])->update(['pickup_enabled' => false]);
    }

    public static function freeCode(string $prefix): string
    {
        $taken = Location::pluck('code')->map(fn ($c) => strtoupper($c))->all();
        for ($n = 1; ; $n++) {
            if (! in_array($prefix.$n, $taken, true)) {
                return $prefix.$n;
            }
        }
    }
}
