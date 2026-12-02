<?php

namespace App\Http\Controllers\Storefront;

use App\Catalog\ProductSpecs;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductFile;
use App\Tenancy\CurrentStore;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Product comparison (/compare?ids=1,2,3: up to 4 products of this store on sale here, side by side with price in the
 * shopper's currency, rating and the comparable specs, differences marked) and the public downloads of a product page
 * (spec sheets, manuals, certificates: product_files.public — paid digital files are never served here).
 */
class ProductSpecsController extends Controller
{
    public const MAX_COMPARE = 4;

    public function compare(Request $request, CurrentStore $current, ProductSpecs $specs): View
    {
        $ids = collect(explode(',', (string) $request->query('ids')))->map(fn ($id) => (int) trim($id))->filter(fn ($id) => $id > 0)
            ->unique()->take(self::MAX_COMPARE)->values();
        $products = $ids->isEmpty() ? collect() : Product::active()->whereIn('id', $ids)   // this store's, on sale in this market
            ->with('variants:id,product_id,price,compare_at_price,inventory_quantity,position', 'line:id,title,handle,published')->get()
            ->sortBy(fn ($p) => $ids->search($p->id))->values();
        app(\App\Storefront\PageCache::class)->skip();   // the list is each shopper's own

        return view($current->themeView('compare'), [
            'products' => $products,
            'rows' => $products->count() ? $specs->compare($products) : [],
            'reviewSettings' => \App\Reviews\Reviews::settings($current->getOrFail()),
        ]);
    }

    public function download(string $handle, int $file): StreamedResponse
    {
        $product = Product::active()->where('handle', $handle)->firstOrFail();
        $f = ProductFile::where('product_id', $product->id)->where('public', true)->findOrFail($file);   // store-scoped; private files 404
        abort_unless(Storage::disk('local')->exists($f->path), 404);

        return Storage::disk('local')->download($f->path, $f->filename, ['Cache-Control' => 'public, max-age=3600', 'X-Robots-Tag' => 'noindex']);
    }
}
