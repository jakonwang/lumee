<?php

namespace App\Http\Middleware;

use App\Tenancy\CurrentStore;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline security headers on every response.
 *  - nosniff: browsers don't guess file types (an upload can't run as a script).
 *  - Referrer-Policy: other sites see only our origin, never full URLs (order / reset-password tokens are in some).
 *  - Permissions-Policy: no camera, microphone or location for any page.
 *  - HSTS on HTTPS: browsers stop trying plain http.
 *  - Framing: storefront pages may be framed by the store itself and the admin (the theme editor previews them):
 *    lumee.admin_url plus any extra origins in lumee.admin_origins (the admin may be served from more than one host
 *    or port). Everything else (API, platform pages) not at all — no clickjacking.
 *  - Embeds: storefront pages may embed the hosts in FRAME_HOSTS (videos, the store locator's OpenStreetMap map, which
 *    needs no API key). There is no frame-src restriction today; the list is what a future one must allow.
 */
class SecurityHeaders
{
    /** Hosts storefront pages embed in iframes (keep in sync with any frame-src policy). */
    public const FRAME_HOSTS = ['https://www.openstreetmap.org', 'https://www.youtube-nocookie.com', 'https://www.youtube.com', 'https://player.vimeo.com'];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $h = $response->headers;

        $h->set('X-Content-Type-Options', 'nosniff', false);
        $h->set('Referrer-Policy', 'strict-origin-when-cross-origin', false);
        $h->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()', false);
        if ($request->isSecure()) {
            $h->set('Strict-Transport-Security', 'max-age=15552000', false);
        }
        if (! $h->has('Content-Security-Policy') && ! $h->has('X-Frame-Options')) {
            $html = str_contains((string) $h->get('Content-Type'), 'text/html');
            $h->set('Content-Security-Policy', $html && app(CurrentStore::class)->check()
                ? "frame-ancestors 'self' ".implode(' ', self::adminOrigins())
                : "frame-ancestors 'none'");
        }

        return $response;
    }

    /** The admin's origin (scheme://host[:port]), allowed to frame storefront pages for the editor preview. */
    public static function adminOrigin(): string
    {
        $u = parse_url((string) config('lumee.admin_url'));

        return ($u['scheme'] ?? 'https').'://'.($u['host'] ?? 'localhost').(isset($u['port']) ? ':'.$u['port'] : '');
    }

    /**
     * Every admin origin allowed to frame storefront pages: admin_url first, then lumee.admin_origins
     * (comma separated). Anything that isn't a bare http(s)://host[:port] (a path, credentials, another
     * scheme, characters that could end the CSP directive) is ignored.
     *
     * @return array<int, string>
     */
    public static function adminOrigins(): array
    {
        $out = [self::adminOrigin()];
        foreach (explode(',', (string) config('lumee.admin_origins')) as $raw) {
            $raw = rtrim(trim($raw), '/');
            if (preg_match('#^(https?)://([a-z0-9]([a-z0-9.-]*[a-z0-9])?)(:(\d{1,5}))?$#i', $raw, $m)) {
                $out[] = strtolower($m[1].'://'.$m[2]).(isset($m[5]) ? ':'.$m[5] : '');
            }
        }

        return array_values(array_unique($out));
    }
}
