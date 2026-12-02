<?php

namespace App\Http\Controllers\Storefront;

use App\Catalog\CollectionFilters;
use App\Catalog\ProductLines;
use App\Http\Controllers\Controller;
use App\Models\Collection;
use App\Tenancy\CurrentStore;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * Product lines / brands / series as their own branded catalogs:
 * /lines (every line with something to buy here) and /lines/{handle} (hero, story, highlights,
 * series chips and the filterable product grid of the line and its series).
 */
class ProductLineController extends Controller
{
    public function __construct(private ProductLines $lines) {}

    public function index(CurrentStore $current): View
    {
        return view($current->themeView('lines'), ['lines' => $this->lines->tree()]);
    }

    public function show(Request $request, CurrentStore $current, string $handle): View
    {
        $line = $this->lines->resolve($handle);
        abort_unless($line && $this->lines->visible($line), 404);   // hidden when nothing in it is sold in this market
        $line->load('heroImage', 'logo', 'parent');

        $sort = array_key_exists((string) $request->query('sort'), CollectionController::SORTS) ? $request->query('sort') : null;
        $query = Collection::applySort($this->lines->productsFor($line), $sort ?? 'newest');

        $ids = $this->lines->productsFor($line)->pluck('products.id')->all();
        $filters = app(CollectionFilters::class)->apply($query, $request, $ids);   // narrows $query
        $products = $query
            ->with('variants:id,product_id,price,compare_at_price,inventory_quantity,position')
            ->paginate(24)
            ->withQueryString();

        $series = $this->lines->tree($line->children()->published()->pluck('id')->all());   // with something to buy here

        return view($current->themeView('line'), [
            'line' => $line,
            'series' => $series,
            'products' => $products,
            'sort' => $sort ?? 'newest',
            'filters' => $filters,
            'clearFilters' => CollectionFilters::clearUrl($request),
            'sorts' => array_diff_key(CollectionController::SORTS, ['manual' => 1]),
        ]);
    }
}
