<?php

namespace App\Http\Controllers\Storefront;

use App\Analytics\Visits;
use App\Catalog\CollectionFilters;
use App\Currency\CurrencySettings;
use App\Currency\Presentment;
use App\Http\Controllers\Controller;
use App\I18n\Localization;
use App\Markets\MarketContext;
use App\Models\BlogPost;
use App\Models\Collection;
use App\Models\MarketProductExclusion;
use App\Models\Page;
use App\Models\Product;
use App\Models\Store;
use App\Storefront\PageCache;
use App\Tenancy\CurrentStore;
use App\Themes\ThemeContext;
use App\Themes\ThemeService;
use Carbon\CarbonInterface;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

/** Content pages, product search, and the files search engines read (sitemap.xml, robots.txt). */
class ContentController extends Controller
{
    public function page(CurrentStore $current, string $handle): View
    {
        $page = Page::published()->where('handle', $handle)->firstOrFail();
        if ($page->layout === 'blocks') {
            // Campaign landing page: its blocks from the theme (defaults until it's designed)
            $theme = app(ThemeContext::class);
            $blocks = $theme->pageSections($page->id) ?? app(ThemeService::class)->pageDefaults($theme->theme, $page->id);

            return view($current->themeView('landing'), compact('page', 'blocks'));
        }

        return view($current->themeView('page'), compact('page'));
    }

    public function search(Request $request, CurrentStore $current): View
    {
        $q = mb_substr(trim((string) $request->query('q')), 0, 100);
        $products = null;
        $filters = ['groups' => [], 'price' => null, 'active' => [], 'any' => false];

        if ($q !== '') {
            $like = '%'.addcslashes($q, '%_\\').'%';
            $products = Product::active()
                ->where(fn ($w) => $w->where('title', 'like', $like)
                    ->orWhere('vendor', 'like', $like)
                    ->orWhere('product_type', 'like', $like)
                    ->orWhere('tags', 'like', $like)
                    ->orWhere('description', 'like', $like)
                    ->orWhereHas('variants', fn ($v) => $v->where('sku', 'like', $like)))
                // Title matches first, then newest
                ->orderByRaw('CASE WHEN title LIKE ? THEN 0 ELSE 1 END', [$like])
                ->latest('id');
            $filters = app(CollectionFilters::class)->apply($products, $request);   // same filters as collections
            $products = $products
                ->with('variants:id,product_id,price,compare_at_price,inventory_quantity,position')
                ->paginate(24)
                ->withQueryString();
            if ((int) $request->query('page', 1) <= 1 && ! $filters['any']) {
                app(Visits::class)->search($q, $products->total());   // what shoppers look for (and don't find)
            }
        }

        $clearFilters = CollectionFilters::clearUrl($request);

        return view($current->themeView('search'), compact('q', 'products', 'filters', 'clearFilters'));
    }

    /**
     * Search-as-you-type for the header search overlay: up to 6 products (on sale here, title matches first), 4
     * collections and 3 pages. LIKE wildcards in what the shopper typed are taken literally ("!" escape works on every
     * database). Prices in the shopper's display money; none when B2B hides prices.
     */
    public function suggest(Request $request): \Illuminate\Http\JsonResponse
    {
        $q = mb_substr(trim((string) $request->query('q')), 0, 100);
        $out = ['products' => [], 'collections' => [], 'pages' => []];
        if ($q !== '') {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q).'%';
            $match = fn ($w, string $col) => $w->whereRaw($w->getModel()->getTable().".$col LIKE ? ESCAPE '!'", [$like]);
            $l10n = app(Localization::class);
            $px = app(Presentment::class);
            $hide = app(\App\B2B\B2B::class)->hidePrices();

            $out['products'] = Product::active()->with('variants:id,product_id,price')
                ->where(fn ($w) => $match($w, 'title')->orWhere(fn ($o) => $match($o, 'vendor'))->orWhere(fn ($o) => $match($o, 'product_type'))->orWhere(fn ($o) => $match($o, 'tags')))
                ->orderByRaw("CASE WHEN products.title LIKE ? ESCAPE '!' THEN 0 ELSE 1 END", [$like])->latest('id')
                ->limit(6)->get(['id', 'title', 'handle', 'featured_image'])
                ->map(fn ($p) => [
                    'title' => $p->title,
                    'url' => $l10n->url('/products/'.$p->handle),
                    'image' => $p->featured_image ? \App\Media\Img::url($p->featured_image, 160) : null,
                    'price' => $hide || $p->variants->isEmpty() ? null : $px->display((int) $p->variants->min('price')),
                ])->values()->all();
            $out['collections'] = Collection::published()->where(fn ($w) => $match($w, 'title'))->orderBy('title')->limit(4)->get(['id', 'title', 'handle'])
                ->map(fn ($c) => ['title' => $c->title, 'url' => $l10n->url('/collections/'.$c->handle)])->values()->all();
            $out['pages'] = Page::published()->where(fn ($w) => $match($w, 'title'))->orderBy('title')->limit(3)->get(['id', 'title', 'handle'])
                ->map(fn ($p) => ['title' => $p->title, 'url' => $l10n->url('/pages/'.$p->handle)])->values()->all();
        }

        return response()->json($out)->header('Cache-Control', 'no-store, private');
    }

    /** Remember the shopper's display currency for a year (only currencies the store offers). */
    public function currency(Request $request, CurrentStore $current): RedirectResponse
    {
        $code = (string) $request->input('currency');
        $back = redirect()->back(fallback: '/');
        if (! in_array($code, CurrencySettings::for($current->getOrFail())->offered(), true)) {
            return $back;
        }

        return $back->withCookie(cookie()->make(Presentment::COOKIE, $code, 60 * 24 * 365, null, null, null, true, false, 'lax'));
    }

    public function sitemap(Request $request, CurrentStore $current): Response
    {
        $store = $current->getOrFail();
        $base = $store->storefrontUrl();
        // Built once per store version (saving products, pages, markets… clears it), kept an hour
        $urls = Cache::remember('sitemap:'.$store->id.':'.PageCache::version($store->id), 3600,
            fn () => $this->sitemapUrls($store, $base));
        // The sitemap protocol allows 50,000 URLs per file: bigger sites get an index of pages (?page=N)
        $per = max(1, (int) config('lumee.sitemap_page_size', 40000));
        $pages = max(1, (int) ceil(count($urls) / $per));
        $page = (int) $request->query('page', 0);

        if ($pages > 1 && $page === 0) {
            $xml = '<?xml version="1.0" encoding="UTF-8"?>'.'
'.'<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'.'
';
            for ($n = 1; $n <= $pages; $n++) {
                $xml .= '  <sitemap><loc>'.htmlspecialchars($base.'/sitemap.xml?page='.$n, ENT_XML1).'</loc></sitemap>'.'
';
            }

            return response($xml.'</sitemapindex>'.'
', 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
        }
        abort_if($page > $pages || $page < 0, 404);
        $urls = array_slice($urls, (max(1, $page) - 1) * $per, $per);

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
        foreach ($urls as $u) {
            $xml .= '  <url><loc>'.htmlspecialchars($u['loc'], ENT_XML1).'</loc>'
                .($u['lastmod'] ? '<lastmod>'.$u['lastmod']->toAtomString().'</lastmod>' : '')."</url>\n";
        }
        $xml .= '</urlset>'."\n";

        return response($xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    /** Per store: keep cart/checkout/account out of search engines and point to the sitemap. */
    public function robots(CurrentStore $current): Response
    {
        if (! $current->check()) {
            return response("User-agent: *\nDisallow:\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $lines = [
            'User-agent: *',
            'Disallow: /cart',
            'Disallow: /checkout',
            'Disallow: /account',
            'Disallow: /orders/',
            'Disallow: /search',
            'Disallow: /*?_preview=',
            '',
            'Sitemap: '.$current->getOrFail()->storefrontUrl().'/sitemap.xml',
        ];

        return response(implode("\n", $lines)."\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /** @return list<array{loc: string, lastmod: ?CarbonInterface}> */
    private function sitemapUrls(Store $store, string $base): array
    {
        $urls = [['loc' => $base.'/', 'lastmod' => $store->updated_at], ['loc' => $base.'/collections/all', 'lastmod' => null]];

        foreach (Collection::published()->get(['handle', 'updated_at']) as $c) {
            $urls[] = ['loc' => $base.'/collections/'.rawurlencode($c->handle), 'lastmod' => $c->updated_at];
        }
        $lines = app(\App\Catalog\ProductLines::class)->tree();   // only lines with something to buy
        if ($lines->isNotEmpty()) {
            $urls[] = ['loc' => $base.'/lines', 'lastmod' => null];
        }
        foreach ($lines->flatMap(fn ($l) => [$l, ...$l->children]) as $l) {
            $urls[] = ['loc' => $base.'/lines/'.rawurlencode($l->handle), 'lastmod' => $l->updated_at];
        }
        foreach (Product::active()->latest('updated_at')->limit(10000)->get(['id', 'handle', 'updated_at']) as $p) {
            $urls[] = ['loc' => $base.'/products/'.rawurlencode($p->handle), 'lastmod' => $p->updated_at, 'product_id' => $p->id];
        }
        foreach (Page::published()->get(['handle', 'updated_at']) as $p) {
            $urls[] = ['loc' => $base.'/pages/'.rawurlencode($p->handle), 'lastmod' => $p->updated_at];
        }
        $posts = BlogPost::live()->latest('published_at')->limit(5000)->get(['handle', 'updated_at']);
        if ($posts->isNotEmpty()) {
            $urls[] = ['loc' => $base.'/blog', 'lastmod' => $posts->max('updated_at')];
            foreach ($posts as $p) {
                $urls[] = ['loc' => $base.'/blog/'.rawurlencode($p->handle), 'lastmod' => $p->updated_at];
            }
        }

        // Every page again under each extra published language ("/fr/products/…"): only canonical URLs, so no product
        // in a language it has no text in yet, and no market page that mirrors the store's own site ("/en-us" = "/")
        $originals = $urls;
        $translated = \App\Models\Translation::where('type', 'product')->whereNotNull('value')->where('value', '<>', '')
            ->distinct()->get(['locale', 'resource_id'])->mapWithKeys(fn ($t) => [$t->locale.':'.$t->resource_id => true]);
        $missing = fn (array $u, string $code) => isset($u['product_id']) && ! $translated->has($code.':'.$u['product_id']);
        foreach (array_slice(Localization::enabled($store), 1) as $code) {
            foreach ($originals as $u) {
                if ($missing($u, $code)) {
                    continue;
                }
                $path = substr($u['loc'], strlen($base));
                $urls[] = ['loc' => $base.'/'.$code.($path === '/' ? '' : $path), 'lastmod' => $u['lastmod']];
            }
        }

        // …and under each market and its languages ("/es-mx/products/…"), minus products a market doesn't sell
        foreach (MarketContext::live($store) as $m) {
            $excluded = MarketProductExclusion::where('market_id', $m->id)->pluck('product_id')->flip();
            foreach ($m->languages() as $code) {
                if (\App\Markets\Storefront::mirrors($store, $m, $code)) {
                    continue;
                }
                $default = $code === Localization::storeDefault($store);
                foreach ($originals as $u) {
                    if (isset($u['product_id']) && ($excluded->has($u['product_id']) || (! $default && $missing($u, $code)))) {
                        continue;
                    }
                    $path = substr($u['loc'], strlen($base));
                    $urls[] = ['loc' => $base.$m->prefix($code).($path === '/' ? '' : $path), 'lastmod' => $u['lastmod']];
                }
            }
        }

        // Store locator: each site lists its own shops (the market's countries), in each of its languages
        $sites = [[null, array_slice(Localization::enabled($store), 0)]];
        foreach (MarketContext::live($store) as $m) {
            $sites[] = [$m, $m->languages()];
        }
        foreach ($sites as [$m, $codes]) {
            $shops = \App\Inventory\Locations::locatorFor($m, $store->id);
            if ($shops->isEmpty()) {
                continue;
            }
            foreach (array_values($codes) as $i => $code) {
                $prefix = $m ? $m->prefix($code) : ($i === 0 ? '' : '/'.$code);
                $urls[] = ['loc' => $base.$prefix.'/stores', 'lastmod' => $shops->max('updated_at')];
                foreach ($shops as $l) {
                    $urls[] = ['loc' => $base.$prefix.'/stores/'.rawurlencode(strtolower($l->code)), 'lastmod' => $l->updated_at];
                }
            }
        }

        // SEO landing pages: each lives on one site (its market and language) only
        foreach (\App\Models\SeoPage::published()->get() as $sp) {
            $urls[] = ['loc' => \App\Marketing\SeoPages::url($store, $sp), 'lastmod' => $sp->updated_at];
        }

        return array_map(fn ($u) => ['loc' => $u['loc'], 'lastmod' => $u['lastmod']], $urls);
    }
}
