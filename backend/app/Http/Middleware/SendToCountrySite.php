<?php

namespace App\Http\Middleware;

use App\Markets\GeoRouting;
use App\Markets\MarketContext;
use App\Tenancy\CurrentStore;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Open the shop, see your own country's site": a shopper who lands on the store's main site from outside
 * (search, ads, a typed address) is sent to the market for their country, in its language and currency.
 * Only when the merchant turned it on (Settings › Markets), only for people (search engines always see every
 * site, as hreflang tells them), and never against a choice: picking another site in the country picker,
 * or "stay here", is remembered and respected. Runs before the page cache, so cached pages stay per site.
 */
class SendToCountrySite
{
    private const ROUTES = ['store.home', 'store.product', 'store.collections', 'store.collection', 'store.page', 'store.blog', 'store.article'];

    public function __construct(private CurrentStore $current) {}

    public function handle(Request $request, Closure $next): Response
    {
        $store = $this->current->get();
        $route = preg_replace('/^l\./', '', (string) $request->route()?->getName());
        if (! $store || ! $request->isMethod('GET') || ! in_array($route, self::ROUTES, true)
            || app(MarketContext::class)->active() || ! GeoRouting::enabled($store)) {
            return $next($request);
        }

        $target = GeoRouting::target($store, $request);
        if (! $target) {
            return $next($request);
        }

        // The rest of the URL, without the "/fr" language prefix of the main site
        $path = '/'.ltrim($request->path(), '/');
        if (str_starts_with((string) $request->route()?->getName(), 'l.')) {
            $path = preg_replace('#^/[^/]+#', '', $path) ?: '/';
        }
        $query = $request->getQueryString();
        $url = $store->storefrontUrl().$target['market']->prefix($target['locale']).($path === '/' ? '/' : $path).($query ? '?'.$query : '');

        return redirect()->away($url, 302)
            ->withHeaders(['Cache-Control' => 'private, no-store', 'Vary' => 'CF-IPCountry, Cookie'])
            ->withCookie(cookie(GeoRouting::COOKIE, $target['market']->handle, 60 * 24 * 365, '/', null, null, false, false, 'lax'));
    }
}
