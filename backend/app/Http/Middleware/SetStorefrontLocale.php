<?php

namespace App\Http\Middleware;

use App\I18n\Localization;
use App\Markets\MarketContext;
use App\Tenancy\CurrentStore;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Storefront language from the URL: "/fr/…" = French (if the store publishes it), no prefix =
 * the store's default language; "/es-mx/…" = the Mexico market in Spanish. Unknown or unpublished prefixes 404; "/en/…" for an English
 * store redirects to the canonical unprefixed URL. Also rewrites internal links in the HTML.
 */
class SetStorefrontLocale
{
    /** Paths that are never language-prefixed (assets, webhooks, files for crawlers). */
    // Files served only at the site root: the app manifest, its icons and the service worker too (a prefixed manifest is a 404)
    private const UNPREFIXED = '#^/(storage|css|js|build|brand|favicon|platform-|webhooks|robots\.txt|sitemap\.xml|manifest\.webmanifest|pwa-icon/|sw\.js|up$)#';

    public function handle(Request $request, Closure $next): Response
    {
        $current = app(CurrentStore::class);
        $route = $request->route();
        $prefix = $route?->parameter('locale');
        $site = $route?->parameter('site');
        $route?->forgetParameter('locale');   // controllers receive their own params positionally
        $route?->forgetParameter('site');

        if (! $current->check()) {
            return $next($request);
        }
        $store = $current->getOrFail();
        $l10n = app(Localization::class);
        $default = Localization::storeDefault($store);

        // "/es-mx/…": a market (country site) in one of its languages
        if ($site !== null) {
            [$lang, $handle] = explode('-', $site, 2);
            $market = MarketContext::live($store)->firstWhere('handle', $handle);
            abort_unless($market && in_array($lang, $market->languages(), true), 404);
            app(MarketContext::class)->set($market);
            $l10n->begin($store, $lang, $market);

            return $this->localize($next($request), $l10n->prefix());
        }

        if ($prefix !== null) {
            if ($prefix === $default) {
                return redirect(substr($request->getRequestUri(), strlen('/'.$prefix)) ?: '/', 301);
            }
            abort_unless(in_array($prefix, Localization::enabled($store), true), 404);
        }
        $locale = $prefix ?? $default;
        $l10n->begin($store, $locale);

        $response = $next($request);

        return $locale === $default ? $response : $this->localize($response, $l10n->prefix());
    }

    /** Keep shoppers in their language: internal href/action/redirects get the prefix. */
    private function localize(Response $response, string $prefix): Response
    {
        // A country site's URL ("/es-us/…") already says its language: never prefix it again
        $site = '#^/(?:'.implode('|', array_keys(Localization::languages())).')-[a-z]{2,12}(?:/|$)#';
        $fix = fn (string $path) => preg_match(self::UNPREFIXED, $path) || preg_match($site, $path) || str_starts_with($path, $prefix.'/') || $path === $prefix
            ? $path : $prefix.($path === '/' ? '' : $path);

        if ($response->isRedirection() && ($location = $response->headers->get('Location'))) {
            $host = request()->getSchemeAndHttpHost();
            if (str_starts_with($location, $host.'/')) {
                $response->headers->set('Location', $host.$fix(substr($location, strlen($host))));
            } elseif (str_starts_with($location, '/') && ! str_starts_with($location, '//')) {
                $response->headers->set('Location', $fix($location));
            }

            return $response;
        }

        if (str_contains((string) $response->headers->get('Content-Type'), 'text/html') && method_exists($response, 'getContent')) {
            $html = preg_replace_callback('#\b(href|action)="(/(?!/)[^"]*)"#',
                fn ($m) => $m[1].'="'.$fix($m[2]).'"', (string) $response->getContent());
            $response->setContent($html);
        }

        return $response;
    }
}
