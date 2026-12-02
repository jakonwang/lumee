<?php

namespace App\Catalog;

use App\Models\Product;
use App\Models\ProductLine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection as Coll;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Product lines (产品线 / 品牌 / 系列) as catalogs: the brand > series tree, which products a line shows
 * (its own plus its series'), handle lookups, and the per-store structure cache.
 *
 * A line is shown to shoppers only while it is published and has at least one product they can buy
 * (active, not B2B-only for retail shoppers, not excluded from the current market) — see visible().
 */
class ProductLines
{
    /** Kept short: menus and the PDP read it on every page. */
    private const TTL = 600;

    /** line id => parent id (null for top-level), for one store. @return array<int, ?int> */
    public function structure(?int $storeId = null): array
    {
        $storeId ??= app(\App\Tenancy\CurrentStore::class)->id();

        return Cache::remember($this->key($storeId), self::TTL, fn () => ProductLine::withoutGlobalScope('store')
            ->where('store_id', $storeId)->orderBy('position')->orderBy('id')->pluck('parent_id', 'id')
            ->map(fn ($p) => $p === null ? null : (int) $p)->all());
    }

    public function forget(int $storeId): void
    {
        Cache::forget($this->key($storeId));
    }

    /** The line and every line below it (series of a brand), loop-safe. @return list<int> */
    public function descendantIds(ProductLine|int $line, bool $includeChildren = true): array
    {
        $id = $line instanceof ProductLine ? $line->id : $line;
        $storeId = $line instanceof ProductLine ? $line->store_id : null;
        if (! $includeChildren) {
            return [$id];
        }
        $map = $this->structure($storeId);
        $out = [$id => true];
        $queue = [$id];
        while ($queue) {
            $current = array_shift($queue);
            foreach ($map as $child => $parent) {
                if ($parent === $current && ! isset($out[$child])) {
                    $out[$child] = true;
                    $queue[] = $child;
                }
            }
        }

        return array_keys($out);
    }

    /** Products a shopper can buy in this line (and its series). */
    public function productsFor(ProductLine $line, bool $includeChildren = true): Builder
    {
        return Product::active()->whereIn('products.product_line_id', $this->descendantIds($line, $includeChildren));
    }

    /** Published line by handle (null when missing or unpublished). */
    public function resolve(string $handle): ?ProductLine
    {
        return ProductLine::published()->where('handle', $handle)->first();
    }

    /**
     * Published top-level lines with their published series, each with `products_count` of sellable
     * products (series included); lines with nothing to buy here are left out.
     *
     * @return Coll<int, ProductLine>
     */
    public function tree(?array $onlyIds = null): Coll
    {
        $lines = ProductLine::published()->with(['heroImage', 'logo'])->orderBy('position')->orderBy('id')->get();
        $counts = $this->counts();
        $byParent = $lines->groupBy(fn ($l) => (int) $l->parent_id);
        $total = function (ProductLine $l) use (&$total, $counts, $byParent): int {
            return ($counts[$l->id] ?? 0) + $byParent->get($l->id, collect())->sum(fn ($c) => $total($c));
        };
        $publishedIds = $lines->pluck('id')->flip();

        return $lines
            ->filter(fn ($l) => $onlyIds !== null ? in_array($l->id, $onlyIds, true) : ($l->parent_id === null || ! isset($publishedIds[$l->parent_id])))
            ->each(function (ProductLine $l) use ($total, $byParent) {
                $l->products_count = $total($l);
                $l->setRelation('children', $byParent->get($l->id, collect())
                    ->each(fn ($c) => $c->products_count = $total($c))
                    ->filter(fn ($c) => $c->products_count > 0)->values());
            })
            ->filter(fn ($l) => $l->products_count > 0)
            ->when($onlyIds !== null, fn ($c) => $c->sortBy(fn ($l) => array_search($l->id, $onlyIds, true)))
            ->values();
    }

    /** Shown to this shopper: published and something to buy (market exclusions, B2B, drafts respected). */
    public function visible(ProductLine $line): bool
    {
        return $line->published && $this->productsFor($line)->exists();
    }

    /** Sellable products per line id (own products only). @return array<int, int> */
    public function counts(): array
    {
        return Product::active()->whereNotNull('products.product_line_id')
            ->selectRaw('products.product_line_id as line_id, COUNT(*) as n')->groupBy('products.product_line_id')
            ->pluck('n', 'line_id')->map(fn ($n) => (int) $n)->all();
    }

    /** Handles of a product's line and the lines above it (for smart collection rules). @return list<string> */
    public static function handlesOf(Product $p): array
    {
        $out = [];
        $id = $p->product_line_id;
        $seen = [];
        while ($id && ! isset($seen[$id]) && count($seen) < 5) {
            $seen[$id] = true;
            $line = ProductLine::withoutGlobalScope('store')->where('store_id', $p->store_id)->find($id, ['id', 'parent_id', 'handle']);
            if (! $line) {
                break;
            }
            $out[] = $line->handle;
            $id = $line->parent_id;
        }

        return $out;
    }

    /** A free handle for this store. */
    public function uniqueHandle(string $source, ?int $ignoreId = null): string
    {
        $base = Str::slug($source) ?: 'line';
        $handle = $base;
        $i = 1;
        while (ProductLine::where('handle', $handle)->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))->exists()) {
            $handle = $base.'-'.(++$i);
        }

        return $handle;
    }

    /**
     * Put products in a line (null = take them out of any line). Store-scoped: other stores' ids are ignored.
     * Smart collections with a "line" rule follow. @return int products changed
     */
    public function assign(?ProductLine $line, array $productIds): int
    {
        $ids = array_values(array_unique(array_map('intval', $productIds)));
        $products = Product::whereIn('id', $ids)->get();
        $n = 0;
        foreach ($products as $p) {
            if ((int) $p->product_line_id === (int) $line?->id) {
                continue;
            }
            $p->product_line_id = $line?->id;
            $p->save();
            $n++;
            rescue(fn () => app(SmartCollections::class)->syncProduct($p->fresh()));
        }

        return $n;
    }

    private function key(int $storeId): string
    {
        return "product_lines:$storeId";
    }
}
