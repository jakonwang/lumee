<?php

namespace App\Catalog;

use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductOption;
use App\Models\ProductVariant;
use Illuminate\Support\Collection;

/**
 * Colour swatches (颜色色块): when a product has a colour option ("Color", "Colour", "颜色", "Farbe", "Couleur"…) and a
 * variant with that colour has its own picture, the value is shown as a round picture swatch instead of a text pill —
 * on the product page (main_product) and as small dots on product cards that switch the card image on hover.
 */
class Swatches
{
    /** Option names that mean colour, in the storefront languages (and common merchant spellings). */
    public const COLOR_NAMES = '/colou?r|颜色|顏色|色彩|カラー|色|farbe|couleur|colore|\bcor\b|kleur|f[äa]rg|farve|farge|kolor|warna|สี|لون|цвет|renk/iu';

    public static function isColor(?string $optionName): bool
    {
        return $optionName !== null && (bool) preg_match(self::COLOR_NAMES, $optionName);
    }

    /**
     * The colour option of a product and, per value, the picture of the first variant with that value that has one.
     * Values without a picture are left out of 'images' (the page shows those as text pills).
     *
     * @return array{option: string, images: array<string, array{url: string, thumb: string}>}|null
     */
    public static function forProduct(Product $product): ?array
    {
        $options = $product->relationLoaded('options') ? $product->options : $product->options()->get();
        $opt = $options->first(fn ($o) => self::isColor($o->name));
        if (! $opt) {
            return null;
        }
        $variants = $product->relationLoaded('variants') ? $product->variants : $product->variants()->get();
        $images = $product->relationLoaded('images') ? $product->images : $product->images()->get();

        return ['option' => $opt->name, 'images' => self::build($opt, $variants, $images->keyBy('id'))];
    }

    /**
     * Small swatch dots for product cards, for many products in three queries.
     *
     * @param  iterable<Product>  $products
     * @return array<int, array<int, array{value: string, url: string, thumb: string}>>  product id → up to $max swatches
     */
    public static function forCards(iterable $products, int $max = 5): array
    {
        if ($products instanceof \Illuminate\Contracts\Pagination\Paginator || $products instanceof \Illuminate\Contracts\Pagination\CursorPaginator) {
            $products = $products->items();
        }
        $ids = collect($products)->pluck('id')->filter()->unique()->values()->all();
        if (! $ids) {
            return [];
        }
        $options = ProductOption::whereIn('product_id', $ids)->get(['product_id', 'name', 'values', 'position'])->groupBy('product_id');
        $withColor = $options->map(fn ($list) => $list->first(fn ($o) => self::isColor($o->name)))->filter();
        if ($withColor->isEmpty()) {
            return [];
        }
        $variants = ProductVariant::whereIn('product_id', $withColor->keys()->all())->whereNotNull('image_id')
            ->orderBy('position')->get(['id', 'product_id', 'options', 'image_id'])->groupBy('product_id');
        $images = ProductImage::whereIn('id', $variants->flatten()->pluck('image_id')->unique()->all())->get()->keyBy('id');
        $out = [];
        foreach ($withColor as $pid => $opt) {
            $list = [];
            foreach (self::build($opt, $variants->get($pid, collect()), $images) as $value => $img) {
                $list[] = ['value' => (string) $value, ...$img];
            }
            if (count($list) >= 2) {   // one colour isn't a choice
                $out[(int) $pid] = array_slice($list, 0, $max);
            }
        }

        return $out;
    }

    /** @return array<string, array{url: string, thumb: string}> value => picture, in the option's value order */
    private static function build(ProductOption $opt, Collection $variants, Collection $images): array
    {
        $out = [];
        foreach ((array) $opt->values as $value) {
            $v = $variants->first(fn ($v) => $v->image_id && (string) (((array) $v->options)[$opt->name] ?? '') === (string) $value);
            $img = $v ? $images->get($v->image_id) : null;
            if ($img && ! $img->isVideo()) {
                $url = $img->url();
                $out[(string) $value] = ['url' => \App\Media\Img::url($url, 640), 'thumb' => \App\Media\Img::url($url, 160)];
            }
        }

        return $out;
    }
}
