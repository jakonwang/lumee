<?php

namespace App\Markets;

use App\I18n\Localization;
use App\Models\Market;
use App\Models\Store;
use App\Models\Translation;
use App\Support\Countries;

/**
 * What the storefront layout needs about markets: hreflang alternates, the language and
 * country/region pickers, and the "shop in your country's store?" suggestion.
 * $path is the page path without any language/market prefix ("/products/rose-ring").
 */
class Storefront
{
    /** Live markets of the store, once per request. */
    public static function markets(Store $store): \Illuminate\Support\Collection
    {
        $key = 'lumee_markets_'.$store->id;
        if (! request()->attributes->has($key)) {
            request()->attributes->set($key, MarketContext::live($store));
        }

        return request()->attributes->get($key);
    }

    private static function url(Store $store, string $prefix, string $path): string
    {
        return $store->storefrontUrl().($prefix === '' ? $path : $prefix.($path === '/' ? '' : $path));
    }

    /** Request attribute the product page sets: its canonical and hreflang leave out languages it has no text in yet. */
    public const PRODUCT = 'lumee_seo_product';

    /**
     * A market page in the store's default language and currency is the store's own page again (e.g. "/en-us"
     * next to "/" for a US-dollar store): search engines get "/" for both, never two copies.
     */
    public static function mirrors(Store $store, Market $m, string $code): bool
    {
        return $code === Localization::storeDefault($store)
            && strtoupper((string) $m->currency) === strtoupper($store->baseCurrency());
    }

    /** Languages a product has its own text in: the store's default plus each translated one. Once per request. */
    public static function productLanguages(Store $store, int $productId): array
    {
        $key = 'lumee_product_langs_'.$store->id.'_'.$productId;
        if (! request()->attributes->has($key)) {
            $codes = Translation::where('type', 'product')->where('resource_id', $productId)
                ->whereNotNull('value')->where('value', '<>', '')->distinct()->pluck('locale')->all();
            request()->attributes->set($key, array_values(array_unique([Localization::storeDefault($store), ...$codes])));
        }

        return request()->attributes->get($key);
    }

    /**
     * Canonical URL of this request's page ($path without prefix, no query). A product page in a language it isn't
     * translated into yet shows the original text, so the original-language page of the same site is canonical;
     * a market page that mirrors the store's own site points there.
     */
    public static function canonical(Store $store, string $path): string
    {
        $market = app(MarketContext::class)->market();
        $default = Localization::storeDefault($store);
        $code = app(Localization::class)->locale();
        $product = request()->attributes->get(self::PRODUCT);
        if ($product && $code !== $default && ! in_array($code, self::productLanguages($store, (int) $product), true)) {
            $code = $default;
        }
        if ($market && in_array($code, $market->languages(), true) && ! self::mirrors($store, $market, $code)) {
            return self::url($store, $market->prefix($code), $path);
        }

        return self::url($store, $code === $default ? '' : '/'.$code, $path);
    }

    /**
     * The same page in every language of every market, for <link rel="alternate" hreflang>.
     * Primary market languages are plain ("fr"); markets are language + country ("es-MX").
     * Only canonical URLs: a product's untranslated languages are left out, mirroring markets point to the store's own page.
     *
     * @return array<int, array{hreflang: string, href: string}>
     */
    public static function alternates(Store $store, string $path, ?int $product = null): array
    {
        $default = Localization::storeDefault($store);   // translations are looked up only for other languages
        $ok = fn (string $code) => ! $product || $code === $default || in_array($code, self::productLanguages($store, $product), true);
        $out = [];
        foreach (Localization::enabled($store) as $i => $code) {
            if ($ok($code)) {
                $out[] = ['hreflang' => $code, 'href' => self::url($store, $i === 0 ? '' : '/'.$code, $path)];
            }
        }
        foreach (self::markets($store) as $m) {
            foreach ($m->languages() as $code) {
                if (! $ok($code)) {
                    continue;
                }
                $href = self::url($store, self::mirrors($store, $m, $code) ? '' : $m->prefix($code), $path);
                foreach ((array) $m->countries as $country) {
                    $out[] = ['hreflang' => $code.'-'.strtoupper($country), 'href' => $href];
                }
            }
        }
        if (count($out) > 1) {
            $out[] = ['hreflang' => 'x-default', 'href' => self::url($store, '', $path)];
        }

        return count($out) > 1 ? $out : [];
    }

    /** Languages for the language picker: the current market's, else the store's published ones. */
    public static function languages(Store $store): array
    {
        return app(MarketContext::class)->market()?->languages() ?? Localization::enabled($store);
    }

    /**
     * Country/region picker: the store's own site plus every live market.
     *
     * @return array<int, array{label: string, href: string, current: bool}>
     */
    public static function regions(Store $store, string $path): array
    {
        $markets = self::markets($store);
        if ($markets->isEmpty()) {
            return [];
        }
        $current = app(MarketContext::class)->market()?->id;
        $out = [[
            'label' => __('International').' · '.$store->baseCurrency(),
            'href' => self::url($store, '', $path),
            'current' => $current === null,
            'choice' => 'stay',
        ]];
        foreach ($markets as $m) {
            $out[] = ['label' => $m->name.' · '.$m->currency, 'href' => self::url($store, $m->prefix(), $path), 'current' => $current === $m->id, 'choice' => $m->handle];
        }

        return $out;
    }

    /**
     * A shopper on the store's own site whose country has its own market: suggest it (never redirect,
     * so shoppers and search engines can always see every site). Country from the CDN header.
     *
     * @return array{market: Market, country: string, href: string}|null
     */
    public static function suggestion(Store $store, string $path): ?array
    {
        if (app(MarketContext::class)->active() || request()->cookie(GeoRouting::COOKIE) || request()->isMethodSafe() === false) {
            return null;
        }
        $country = GeoRouting::country(request());
        if (! $country) {
            return null;
        }
        $market = self::markets($store)->first(fn (Market $m) => in_array($country, array_map('strtoupper', (array) $m->countries), true));

        return $market ? ['market' => $market, 'country' => Countries::all()[$country] ?? $country, 'href' => self::url($store, $market->prefix(), $path)] : null;
    }
}
