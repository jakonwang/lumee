<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Inventory\Locations;
use App\Markets\MarketContext;
use App\Models\InventoryLevel;
use App\Models\Location;
use App\Models\Product;
use App\Models\Store;
use App\Tenancy\CurrentStore;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Storefront store locator (门店地图) and in-store availability:
 *  - /stores: the shops of this site (the current market's countries), each with open now / closes at, address,
 *    phone, directions and a map; /stores/{code}: one shop with its weekly hours and LocalBusiness structured data.
 *  - /products/{handle}/availability?variant=ID: pickup shops of this site with a stock bucket for that variant
 *    (in_stock 3+ / low 1–2 / out), never the exact count unless the merchant allows it. Not page-cached.
 */
class LocationController extends Controller
{
    public function index(CurrentStore $current): View
    {
        $store = $current->getOrFail();
        $locations = Locations::locatorFor(app(MarketContext::class)->market(), $store->id);

        return view($current->themeView('stores'), [
            'locations' => $locations,
            'cards' => $locations->map(fn (Location $l) => self::card($l))->all(),
            'schema' => $locations->map(fn (Location $l) => self::schema($l, $store))->values()->all(),
        ]);
    }

    public function show(CurrentStore $current, string $code): View
    {
        $store = $current->getOrFail();
        $location = Locations::locatorFor(app(MarketContext::class)->market(), $store->id)
            ->first(fn (Location $l) => strcasecmp($l->code, $code) === 0);
        abort_unless($location, 404);

        return view($current->themeView('store'), [
            'location' => $location,
            'card' => self::card($location),
            'week' => self::week($location),
            'schema' => self::schema($location, $store),
        ]);
    }

    public function availability(Request $request, CurrentStore $current, string $handle): JsonResponse
    {
        $store = $current->getOrFail();
        $product = Product::active()->where('handle', $handle)->firstOrFail(['id', 'store_id', 'handle']);
        $market = app(MarketContext::class);
        abort_unless($market->sells($product->id), 404);
        $variantId = (int) $request->query('variant');
        $variant = $product->variants()->when($variantId, fn ($q) => $q->whereKey($variantId))->orderBy('position')->first(['id']);
        abort_unless($variant, 404);

        $shops = Locations::onSite(Locations::pickupFor(null, $store->id), $market->market(), $store->id)->take(20)->values();
        $levels = InventoryLevel::withoutGlobalScope('store')->where('variant_id', $variant->id)->whereIn('location_id', $shops->pluck('id'))->pluck('available', 'location_id');
        $counts = (bool) (($store->settings['locator']['show_counts'] ?? false));

        $rows = $shops->map(function (Location $l) use ($levels, $counts) {
            $available = (int) ($levels[$l->id] ?? 0);

            return [
                'code' => $l->code,
                'name' => $l->name,
                'address' => $l->addressLine(),
                'city' => $l->address['city'] ?? null,
                'status' => Locations::bucket($available),
                'quantity' => $counts ? max(0, $available) : null,
                'ready_hours' => $l->leadHours(),
                'today_possible' => $available > 0 && self::readyToday($l),
                ...self::openFields($l),
                'url' => '/stores/'.rawurlencode(strtolower($l->code)),
                'directions' => $l->directionsUrl(),
            ];
        })->sortBy(fn ($r) => ['in_stock' => 0, 'low' => 1, 'out' => 2][$r['status']])->values();

        return response()->json(['variant_id' => $variant->id, 'locations' => $rows])
            ->header('Cache-Control', 'private, no-store');
    }

    /** Can an order placed now be collected today (open now, and ready before closing)? */
    private static function readyToday(Location $l): bool
    {
        $s = $l->openState();
        if ($s['open'] !== true || ! $s['closes']) {
            return false;   // closed now, or hours unknown: never promise "today"
        }
        $local = now()->setTimezone($l->tz());

        return $local->copy()->addMinutes((int) $l->pickup_lead_minutes)->format('H:i') <= $s['closes'] && $local->copy()->addMinutes((int) $l->pickup_lead_minutes)->isSameDay($local);
    }

    /** One shop for the list and the page (everything already formatted for the shopper). */
    public static function card(Location $l): array
    {
        return [
            'code' => $l->code,
            'name' => $l->name,
            'type' => $l->type,
            'url' => '/stores/'.rawurlencode(strtolower($l->code)),
            'address' => $l->addressLine(),
            'country' => $l->country,
            'phone' => $l->phone(),
            'tel' => $l->phone() ? 'tel:'.preg_replace('/[^0-9+]/', '', $l->phone()) : null,
            'hours' => $l->hoursFor() ?: null,
            'directions' => $l->directionsUrl(),
            'map' => $l->mapEmbedUrl(),
            'pickup' => (bool) $l->pickup_enabled,
            'ready_hours' => $l->pickup_enabled ? $l->leadHours() : null,
            'instructions' => $l->pickup_instructions,
            ...self::openFields($l),
        ];
    }

    /** "Open now · closes 19:00" / "Closed · opens 10:00" / "Closed · opens Mon 10:00" (null when hours are unknown). */
    private static function openFields(Location $l): array
    {
        $s = $l->openState();
        $label = null;
        if ($s['open'] === true) {
            $label = __('Open now').($s['closes'] ? ' · '.__('closes :time', ['time' => $s['closes']]) : '');
        } elseif ($s['open'] === false) {
            $label = __('Closed').($s['opens'] ? ' · '.__('opens :time', ['time' => ($s['opens_day'] !== null ? self::dayName($s['opens_day']).' ' : '').$s['opens']]) : '');
        }

        return ['open_now' => $s['open'], 'open_label' => $label, 'today' => $s['today']];
    }

    private static function dayName(int $day): string
    {
        return \Illuminate\Support\Carbon::create(2024, 1, 7 + $day)->locale(app()->getLocale())->isoFormat('ddd');   // 2024-01-07 was a Sunday
    }

    /** Monday-first week for the shop page: [{day, name, hours|null (closed), today}]. */
    private static function week(Location $l): array
    {
        $days = $l->days();
        if (! $days) {
            return [];
        }
        $today = now()->setTimezone($l->tz())->dayOfWeek;

        return array_map(fn ($d) => [
            'day' => $d,
            'name' => \Illuminate\Support\Carbon::create(2024, 1, 7 + $d)->locale(app()->getLocale())->isoFormat('dddd'),
            'hours' => $days[$d]['closed'] ? null : $days[$d]['open'].'–'.$days[$d]['close'],
            'today' => $d === $today,
        ], [1, 2, 3, 4, 5, 6, 0]);
    }

    /** schema.org Store (a LocalBusiness) with openingHoursSpecification and geo. */
    public static function schema(Location $l, Store $store): array
    {
        $names = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        $a = (array) $l->address;
        $hours = [];
        foreach ($l->days() as $d) {
            if (! $d['closed'] && $d['open'] && $d['close']) {
                $hours[] = ['@type' => 'OpeningHoursSpecification', 'dayOfWeek' => 'https://schema.org/'.$names[$d['day']], 'opens' => $d['open'], 'closes' => $d['close']];
            }
        }

        return array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'Store',
            '@id' => $store->storefrontUrl().'/stores/'.rawurlencode(strtolower($l->code)),
            'name' => $store->name.' – '.$l->name,
            'url' => $store->storefrontUrl().'/stores/'.rawurlencode(strtolower($l->code)),
            'telephone' => $l->phone(),
            'address' => array_filter([
                '@type' => 'PostalAddress',
                'streetAddress' => trim(($a['address1'] ?? '').' '.($a['address2'] ?? '')) ?: null,
                'addressLocality' => $a['city'] ?? null,
                'addressRegion' => $a['province'] ?? null,
                'postalCode' => $a['zip'] ?? null,
                'addressCountry' => $l->country,
            ]),
            'geo' => $l->hasCoordinates() ? ['@type' => 'GeoCoordinates', 'latitude' => $l->lat, 'longitude' => $l->lng] : null,
            'openingHoursSpecification' => $hours ?: null,
            'hasMap' => $l->hasCoordinates() ? 'https://www.google.com/maps/search/?api=1&query='.$l->lat.','.$l->lng : null,
        ]);
    }
}
