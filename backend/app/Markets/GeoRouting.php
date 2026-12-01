<?php

namespace App\Markets;

use App\Models\Market;
use App\Models\Store;
use Illuminate\Http\Request;

/**
 * Which country site a shopper belongs on (stores.settings['markets']['auto_switch']).
 *   - "suggest" (default): the main site shows "Shopping from Mexico? Visit our Mexico store".
 *   - "redirect": the shopper is sent there straight away (people only, never search engines).
 * The shopper's own choice wins either way: cookie lumee_market_choice = a market handle or "stay".
 */
class GeoRouting
{
    public const COOKIE = 'lumee_market_choice';

    public const MODES = ['suggest', 'redirect'];

    /** Request headers a CDN or proxy uses for the visitor's country. */
    public const HEADERS = ['CF-IPCountry', 'CloudFront-Viewer-Country', 'X-Country-Code', 'X-Geo-Country', 'Fastly-Geo-Country'];

    private const BOTS = '/bot|crawl|spider|slurp|mediapartners|facebookexternalhit|facebot|embedly|preview|lighthouse|headless|pingdom|uptime|monitor|curl|wget|python|java\/|go-http|okhttp|feedfetcher/i';

    public static function mode(Store $store): string
    {
        $m = $store->settings['markets']['auto_switch'] ?? 'suggest';

        return in_array($m, self::MODES, true) ? $m : 'suggest';
    }

    public static function enabled(Store $store): bool
    {
        return self::mode($store) === 'redirect';
    }

    public static function save(Store $store, string $mode): void
    {
        $settings = $store->settings ?? [];
        $settings['markets']['auto_switch'] = in_array($mode, self::MODES, true) ? $mode : 'suggest';
        $store->settings = $settings;
        $store->save();
    }

    public static function country(Request $request): ?string
    {
        foreach (self::HEADERS as $h) {
            $c = strtoupper(trim((string) $request->header($h)));
            if (preg_match('/^[A-Z]{2}$/', $c) && ! in_array($c, ['XX', 'T1'], true)) {   // XX unknown, T1 Tor (Cloudflare)
                return $c;
            }
        }

        return null;
    }

    public static function isBot(Request $request): bool
    {
        $ua = (string) $request->userAgent();

        return $ua === '' || (bool) preg_match(self::BOTS, $ua);
    }

    /**
     * Where to send this shopper from the main site, or null to stay.
     *
     * @return array{market: Market, locale: string}|null
     */
    public static function target(Store $store, Request $request): ?array
    {
        if (self::isBot($request) || $request->query('site') === 'main') {
            return null;
        }
        $choice = (string) $request->cookie(self::COOKIE);
        if ($choice === 'stay') {
            return null;
        }
        // Moving around the shop (or coming back from the country picker) is a choice too
        $referer = (string) parse_url((string) $request->headers->get('referer'), PHP_URL_HOST);
        if ($referer !== '' && strcasecmp($referer, $request->getHost()) === 0) {
            return null;
        }
        $live = MarketContext::live($store);
        $market = $choice !== ''
            ? $live->firstWhere('handle', $choice)
            : (($c = self::country($request)) ? $live->first(fn (Market $m) => in_array($c, array_map('strtoupper', (array) $m->countries), true)) : null);
        if (! $market) {
            return null;
        }

        return ['market' => $market, 'locale' => self::locale($market, $request)];
    }

    /** The market language closest to the browser's (Accept-Language), else the market's default. */
    public static function locale(Market $market, Request $request): string
    {
        $offered = $market->languages();
        foreach ($request->getLanguages() as $lang) {
            $code = strtolower(substr(str_replace('_', '-', $lang), 0, 2));
            if (in_array($code, $offered, true)) {
                return $code;
            }
        }

        return $market->default_locale;
    }
}
