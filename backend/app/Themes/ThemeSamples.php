<?php

namespace App\Themes;

use App\Models\Collection;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\ProductService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The sample catalogue of an industry (config/theme_stock.php "products"): a few products with photos
 * and their collections, so a template looks finished in a store that has nothing to show yet.
 * Everything made here is marked is_sample and removed again by clear(). Works on the current store.
 */
class ThemeSamples
{
    public const STOCK = 25;

    public function __construct(private ProductService $products) {}

    /** Industries that have a sample catalogue. */
    public static function industries(): array
    {
        return array_keys(array_filter((array) config('theme_stock.industries'), fn ($d) => ! empty($d['products'])));
    }

    public function count(): int
    {
        return Product::where('is_sample', true)->count();
    }

    /** Samples are for a store without products of its own (and never a second set). */
    public function available(): bool
    {
        return ! Product::exists();
    }

    /** Create the industry's sample products and collections; returns how many products were made. */
    public function import(string $industry): int
    {
        $items = array_values((array) config("theme_stock.industries.$industry.products"));
        if (! $items || ! $this->available()) {
            return 0;
        }

        return DB::transaction(function () use ($items, $industry) {
            $collections = [];
            foreach ($items as $n => $item) {
                $title = $item['collection'];
                $collections[$title] ??= $this->collection($title);

                $product = $this->products->save(null, [
                    'title' => $item['title'], 'description' => '<p>'.e($item['description']).'</p>', 'status' => 'active',
                    'product_type' => $item['type'], 'price' => $item['price'], 'compare_at_price' => $item['compare_at_price'],
                    'inventory' => self::STOCK, 'collection_ids' => [$collections[$title]->id],
                ]);
                $product->forceFill(['is_sample' => true])->save();

                $key = "$industry/product-".($n + 1);
                if ($file = ThemeStock::copyFile($key, 'products')) {
                    ProductImage::create([...$file, 'product_id' => $product->id, 'alt' => $item['title'], 'position' => 0]);
                    ProductImage::syncCover($product->id);
                }
            }

            return count($items);
        });
    }

    /** Remove every sample product (with its photos) and sample collection; returns how many products went. */
    public function clear(): int
    {
        return DB::transaction(function () {
            $products = Product::where('is_sample', true)->get();
            foreach ($products as $product) {
                $product->images()->get()->each->delete();   // one by one, so the files go too
                $product->delete();
            }
            Collection::where('is_sample', true)->get()->each->delete();

            return $products->count();
        });
    }

    private function collection(string $title): Collection
    {
        $base = Str::slug($title) ?: 'collection';
        $handle = $base;
        for ($i = 2; Collection::where('handle', $handle)->exists(); $i++) {
            $handle = "$base-$i";
        }
        $c = new Collection(['title' => $title, 'published' => true, 'sort_order' => 'manual']);
        $c->handle = $handle;
        $c->is_sample = true;
        $c->save();

        return $c;
    }
}
