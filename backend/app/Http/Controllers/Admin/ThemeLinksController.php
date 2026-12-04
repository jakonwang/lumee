<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BlogPost;
use App\Models\Collection;
use App\Models\Page;
use App\Models\Product;
use App\Models\ProductLine;
use App\Models\SeoPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Link picker of the theme editor: the store's pages to link to (relative URLs), searched by title.
 * Empty search: the fixed storefront pages, then the newest of each kind. At most 20 results.
 */
class ThemeLinksController extends Controller
{
    private const MAX = 20;

    public function index(Request $request): JsonResponse
    {
        $q = trim((string) ($request->validate(['q' => ['sometimes', 'nullable', 'string', 'max:100']])['q'] ?? ''));
        // "%" and "_" typed by the merchant are literal ("!" as escape character: the same on MySQL and SQLite)
        $like = $q !== '' ? '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q).'%' : null;
        $each = $like ? 6 : 3;
        $title = fn ($query, string $col = 'title') => $query->when($like, fn ($w) => $w->whereRaw("$col like ? escape '!'", [$like]));

        $static = collect([
            ['kind' => 'static', 'title' => __('首页'), 'url' => '/'],
            ['kind' => 'static', 'title' => __('全部商品'), 'url' => '/collections/all'],
            ['kind' => 'static', 'title' => __('搜索'), 'url' => '/search'],
            ['kind' => 'static', 'title' => __('购物车'), 'url' => '/cart'],
            ['kind' => 'static', 'title' => __('博客'), 'url' => '/blog'],
        ])->when($like, fn ($c) => $c->filter(fn ($l) => mb_stripos($l['title'], $q) !== false || mb_stripos($l['url'], $q) !== false));

        $links = $static
            ->concat($title(Product::where('status', 'active'))->latest('id')->limit($each)->get(['id', 'title', 'handle'])
                ->map(fn ($p) => ['kind' => 'product', 'title' => (string) $p->getRawOriginal('title'), 'url' => '/products/'.$p->handle]))
            ->concat($title(Collection::published())->latest('id')->limit($each)->get(['id', 'title', 'handle'])
                ->map(fn ($c) => ['kind' => 'collection', 'title' => (string) $c->getRawOriginal('title'), 'url' => '/collections/'.$c->handle]))
            ->concat($title(ProductLine::published())->latest('id')->limit($each)->get(['id', 'title', 'handle'])
                ->map(fn ($l) => ['kind' => 'line', 'title' => (string) $l->getRawOriginal('title'), 'url' => '/lines/'.$l->handle]))
            ->concat($title(Page::published())->latest('id')->limit($each)->get(['id', 'title', 'handle'])
                ->map(fn ($p) => ['kind' => 'page', 'title' => (string) $p->getRawOriginal('title'), 'url' => '/pages/'.$p->handle]))
            ->concat($title(BlogPost::live())->latest('id')->limit($each)->get(['id', 'title', 'handle'])
                ->map(fn ($p) => ['kind' => 'blog', 'title' => (string) $p->getRawOriginal('title'), 'url' => '/blog/'.$p->handle]))
            ->concat($title(SeoPage::published())->latest('id')->limit($each)->get(['id', 'title', 'slug'])
                ->map(fn ($p) => ['kind' => 'landing', 'title' => (string) $p->title, 'url' => '/s/'.$p->slug]));

        return response()->json(['data' => $links->take(self::MAX)->values()]);
    }
}
