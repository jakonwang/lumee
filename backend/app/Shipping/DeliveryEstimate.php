<?php

namespace App\Shipping;

use App\Markets\GeoRouting;
use App\Markets\MarketContext;
use App\Markets\MarketSettings;
use App\Models\Market;
use App\Models\Product;
use App\Models\ShippingRate;
use App\Models\ShippingZone;
use App\Models\Store;
use App\Support\Countries;
use App\Themes\SectionData;
use Carbon\CarbonImmutable;

/**
 * "Order within 3h 20m — arrives in Germany between 12 and 15 May" on the product page (按国家显示送达时间).
 *
 *   country     the shopper's country: the CDN's geo header, if the current market sells there; else the market's
 *               first country; on the main site the geo country (null when unknown → the block's own defaults).
 *   transit     the shipping zone serving that country (else the rest-of-world zone): its standard rate — the
 *               cheapest one with transit days filled in (shipping_rates.transit_min_days / transit_max_days) that
 *               any bag can use (no minimum order or weight; else the cheapest of all timed rates).
 *   cutoff      that rate's cutoff_hour (store time zone): orders before it leave the same business day; after it
 *               (or at the weekend) the clock starts the next business day.
 *   processing  the market's own handling days (markets.settings.delivery.processing_days), else the block's.
 *   free over   the lowest free-shipping threshold of that zone (display currency of the market).
 *
 * Anything not set falls back to the block's processing / transit settings, so the old behaviour stays the default.
 */
class DeliveryEstimate
{
    /**
     * @param  array{processing: int, transit_min: int, transit_max: int}  $defaults  the block's own settings
     * @return array{country: ?string, country_name: ?string, flag: ?string, from: CarbonImmutable, to: CarbonImmutable,
     *               cutoff: ?CarbonImmutable, free_over: ?int, zone: ?string, rate: ?string, source: string, processing: int}
     */
    public static function forCountry(Store $store, ?string $country, ?Product $product = null, array $defaults = [], ?Market $market = null): array
    {
        $processing = (int) ($defaults['processing'] ?? 1);
        $min = (int) ($defaults['transit_min'] ?? 5);
        $max = (int) ($defaults['transit_max'] ?? 10);
        $country = $country ? strtoupper($country) : null;

        // The market's own processing time (its warehouse / handling), when set
        $market ??= app(MarketContext::class)->market() ?? ($country ? self::marketFor($country) : null);
        $override = $market ? MarketSettings::of($market)['delivery']['processing_days'] : null;
        if ($override !== null) {
            $processing = $override;
        }

        $zone = $country ? self::zoneFor($country) : null;
        $rate = null;
        $free = null;
        $source = 'default';
        $cutoffHour = null;
        if ($zone) {
            $rates = ShippingRate::where('zone_id', $zone->id)->orderBy('position')->get();
            // Standard = cheapest rate with transit days that any bag can use (no minimum order / weight), else any
            $timed = $rates->filter(fn ($r) => $r->transit_min_days !== null || $r->transit_max_days !== null);
            $open = $timed->filter(fn ($r) => $r->min_subtotal === null && $r->min_weight === null);
            $rate = ($open->isNotEmpty() ? $open : $timed)->sortBy(fn ($r) => [(int) $r->getRawOriginal('price'), $r->position])->first();
            if ($rate) {
                $min = (int) ($rate->transit_min_days ?? $rate->transit_max_days);
                $max = max($min, (int) ($rate->transit_max_days ?? $rate->transit_min_days));
                $cutoffHour = $rate->cutoff_hour;
                $source = 'rate';
            }
            $threshold = ShippingRate::where('zone_id', $zone->id)->where('price', 0)->whereNotNull('min_subtotal')->min('min_subtotal');
            $free = $threshold ? app(MarketContext::class)->money((int) $threshold) : null;
        }
        // Pre-orders ship on their own date: the window starts then
        $start = null;
        if ($product && ($pre = \App\Catalog\Preorders::config($product))['enabled'] && $pre['ships_at']
            && (int) $product->variants->sum('inventory_quantity') <= 0) {
            $start = CarbonImmutable::parse($pre['ships_at'], $store->timezone ?: 'UTC');
        }

        [$from, $to, $cutoff] = SectionData::deliveryWindow($processing, $min, $max, $cutoffHour, $start);

        return [
            'country' => $country,
            'country_name' => $country ? self::countryName($country) : null,
            'flag' => $country ? self::flag($country) : null,
            'from' => $from, 'to' => $to, 'cutoff' => $start ? null : $cutoff,
            'free_over' => $free,
            'zone' => $zone?->name, 'rate' => $rate?->name,
            'source' => $source, 'processing' => $processing,
        ];
    }

    /** The shopper's country on this request (see the class comment). */
    public static function shopperCountry(?\Illuminate\Http\Request $request = null): ?string
    {
        $request ??= request();
        $geo = $request ? GeoRouting::country($request) : null;
        $market = app(MarketContext::class)->market();
        if ($market) {
            $countries = array_map('strtoupper', (array) $market->countries);

            return $geo && in_array($geo, $countries, true) ? $geo : ($countries[0] ?? $geo);
        }

        return $geo;
    }

    /** The zone that lists the country, else the rest-of-world zone (no countries). */
    public static function zoneFor(string $country): ?ShippingZone
    {
        $zones = ShippingZone::orderBy('position')->get();

        return $zones->first(fn ($z) => in_array($country, array_map('strtoupper', (array) $z->countries), true))
            ?? $zones->first(fn ($z) => $z->isRestOfWorld());
    }

    private static function marketFor(string $country): ?Market
    {
        return Market::where('enabled', true)->orderBy('position')->get()
            ->first(fn ($m) => in_array($country, array_map('strtoupper', (array) $m->countries), true));
    }

    /** Country name in the shopper's language (intl when available). */
    public static function countryName(string $code): string
    {
        if (class_exists(\Locale::class)) {
            $name = \Locale::getDisplayRegion('-'.$code, str_replace('_', '-', app()->getLocale()));
            if ($name && $name !== $code) {
                return $name;
            }
        }

        return Countries::all()[$code] ?? $code;
    }

    /** 🇩🇪 from "DE" (regional indicator symbols). */
    public static function flag(string $code): ?string
    {
        if (! preg_match('/^[A-Z]{2}$/', $code)) {
            return null;
        }

        return mb_chr(0x1F1E6 + ord($code[0]) - 65).mb_chr(0x1F1E6 + ord($code[1]) - 65);
    }
}
