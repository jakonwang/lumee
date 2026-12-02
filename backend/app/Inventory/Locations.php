<?php

namespace App\Inventory;

use App\Models\Location;
use App\Models\Market;
use App\Models\Store;
use App\Tenancy\CurrentStore;
use Illuminate\Support\Collection;

/**
 * Which locations do what: the default location (where stock lands when nobody says otherwise), the locations
 * that fulfil a market's web orders (in routing order), and the shops that offer local pickup.
 */
class Locations
{
    private static function query(int $storeId)
    {
        return Location::withoutGlobalScope('store')->where('store_id', $storeId);
    }

    /**
     * The store's default location: the first active location that ships online (by priority), else the first
     * location; a store without any gets a "Default warehouse" on first use.
     */
    public static function defaultFor(Store|int $store): Location
    {
        $storeId = $store instanceof Store ? $store->id : $store;
        $l = self::query($storeId)->where('active', true)->where('ships_online', true)->orderBy('priority')->orderBy('position')->orderBy('id')->first()
            ?? self::query($storeId)->orderBy('position')->orderBy('id')->first();
        if (! $l) {
            $tz = $store instanceof Store ? $store->timezone : Store::whereKey($storeId)->value('timezone');
            $l = (new Location)->forceFill([
                'store_id' => $storeId, 'name' => 'Default warehouse', 'code' => 'MAIN', 'type' => 'warehouse', 'ships_online' => true,
                'active' => true, 'priority' => 0, 'position' => 0, 'timezone' => $tz,
            ]);
            $l->save();
        }

        return $l;
    }

    public static function defaultId(int $storeId): int
    {
        return self::defaultFor($storeId)->id;
    }

    /**
     * Locations that fulfil web orders for a market (null = the main site), in routing order: locations picked for
     * this market first, then those serving every market; within each by priority, same country as the buyer first.
     *
     * @return Collection<int, Location>
     */
    public static function forMarket(?Market $market, ?int $storeId = null, ?string $country = null): Collection
    {
        $storeId ??= $market?->store_id ?? app(CurrentStore::class)->id();
        $marketId = $market?->id;
        $country = $country ? strtoupper($country) : null;

        return self::query($storeId)->where('active', true)->where('ships_online', true)->get()
            ->filter(fn (Location $l) => $l->servesMarket($marketId))
            ->sortBy(fn (Location $l) => [
                $marketId !== null && in_array($marketId, array_map('intval', (array) $l->market_ids), true) ? 0 : 1,
                $l->priority,
                $country !== null && $l->country === $country ? 0 : 1,
                $l->position,
                $l->id,
            ])->values();
    }

    /**
     * Shops offering local pickup (null country = all of them), in display order.
     *
     * @return Collection<int, Location>
     */
    public static function pickupFor(?string $country = null, ?int $storeId = null): Collection
    {
        $storeId ??= app(CurrentStore::class)->id();

        return self::query($storeId)->where('active', true)->where('pickup_enabled', true)
            ->when($country, fn ($q, $c) => $q->where(fn ($q) => $q->where('country', strtoupper($c))->orWhereNull('country')))
            ->orderBy('position')->orderBy('id')->get();
    }

    /**
     * Shops a shopper on this site can pick up from: the checkout country's own shops, plus (inside a market) shops in any
     * of the market's countries; shops without a country count everywhere.
     *
     * @param  array<int, string>  $marketCountries
     * @return Collection<int, Location>
     */
    public static function pickupForSite(?string $country, array $marketCountries = [], ?int $storeId = null): Collection
    {
        $allowed = array_values(array_unique(array_filter(array_map(fn ($c) => strtoupper((string) $c), [$country, ...$marketCountries]))));

        return self::pickupFor(null, $storeId)
            ->filter(fn (Location $l) => $l->country === null || ! $allowed || in_array($l->country, $allowed, true))->values();
    }

    /**
     * Locations listed on the storefront store locator (/stores) for a site: active shops and pop-ups switched on for the
     * locator; inside a market only those in the market's countries, on the main site those in no live market's countries.
     *
     * @return Collection<int, Location>
     */
    public static function locatorFor(?Market $market, ?int $storeId = null): Collection
    {
        $storeId ??= $market?->store_id ?? app(CurrentStore::class)->id();
        $all = self::query($storeId)->where('active', true)->where('show_on_locator', true)->whereIn('type', ['store', 'popup'])
            ->orderBy('position')->orderBy('id')->get();

        return self::onSite($all, $market, $storeId);
    }

    /**
     * Keep the locations that belong to a site: inside a market those in the market's countries, on the main site those
     * in no live market's countries. Locations without a country belong everywhere.
     *
     * @param  Collection<int, Location>  $locations
     * @return Collection<int, Location>
     */
    public static function onSite(Collection $locations, ?Market $market, int $storeId): Collection
    {
        if ($market) {
            $countries = array_map('strtoupper', (array) $market->countries);

            return $locations->filter(fn (Location $l) => $l->country === null || in_array($l->country, $countries, true))->values();
        }
        $store = Store::find($storeId);
        $claimed = $store ? \App\Markets\MarketContext::live($store)->flatMap(fn (Market $m) => array_map('strtoupper', (array) $m->countries))->unique()->all() : [];

        return $locations->filter(fn (Location $l) => $l->country === null || ! in_array($l->country, $claimed, true))->values();
    }

    /** Stock bucket shown to shoppers: in_stock (3+), low (1–2) or out. */
    public static function bucket(int $available): string
    {
        return $available >= 3 ? 'in_stock' : ($available > 0 ? 'low' : 'out');
    }

    /** Show "Find a store" in the footer: this site has shops on the locator and the footer menu doesn't link /stores already. */
    public static function footerLink(?Store $store, array $footerMenu): bool
    {
        if (! $store) {
            return false;
        }
        foreach ($footerMenu as $item) {
            foreach ([$item['href'] ?? '', ...array_column($item['children'] ?? [], 'href')] as $href) {
                if (str_ends_with((string) (parse_url((string) $href, PHP_URL_PATH) ?? ''), '/stores')) {
                    return false;
                }
            }
        }

        $market = app(\App\Markets\MarketContext::class)->market();

        // On every page: cached per store version (admin changes bump it), so the footer costs no query
        return \Illuminate\Support\Facades\Cache::remember('locator-link:'.$store->id.':'.($market?->id ?? 0).':'.\App\Storefront\PageCache::version($store->id), 3600,
            fn () => self::locatorFor($market, $store->id)->isNotEmpty());
    }
}
