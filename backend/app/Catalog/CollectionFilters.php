<?php

namespace App\Catalog;

use App\Currency\Presentment;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;

/**
 * Filters on a collection page: option values (Size, Color…), product type, product line, in stock, and a price range in the
 * shopper's currency. Worked out in PHP from the collection's variants, so it is the same on MySQL and SQLite and
 * uses the translated option names and the prices shoppers see.
 *
 * Query string: ?f[o][Color][]=Red&f[type][]=Rings&f[line][]=aurora-classic&f[stock]=1&f[min]=10&f[max]=50
 * (product lines are matched by handle and shown by their translated title)
 * Filterable spec attributes (规格参数): f[a12][]=Cotton (text / select / yes-no), numbers as a range f[a7][min]=10&f[a7][max]=20.
 * Counts are "how many products you'd get if you also picked this" (other groups' choices applied, not this one's).
 */
class CollectionFilters
{
    /** Bigger collections skip filters rather than load every variant. */
    public const MAX_PRODUCTS = 3000;

    private const MAX_VALUES = 40;

    public function __construct(private Presentment $px) {}

    /**
     * @param  Builder|Relation  $query  the collection's products (narrowed in place)
     * @param  list<int>|null  $productIds  the page's product set when already known (product line pages); else read from $query
     * @return array{groups: list<array>, price: ?array, active: list<array>, any: bool}
     */
    public function apply($query, Request $request, ?array $productIds = null): array
    {
        $none = ['groups' => [], 'price' => null, 'active' => [], 'any' => false];
        if ($productIds !== null) {
            $ids = array_values(array_unique(array_map('intval', $productIds)));
        } else {
            // A deep copy (cloning a relation would share its query builder and lose the page's sort order)
            $base = $query instanceof Relation ? $query->getQuery()->clone() : $query->clone();
            $ids = $base->reorder()->pluck('products.id')->all();
        }
        if (! $ids || count($ids) > self::MAX_PRODUCTS) {
            return $none;
        }

        $f = (array) $request->query('f', []);
        $picked = [];   // group key => list of values
        foreach ((array) ($f['o'] ?? []) as $name => $values) {
            $values = array_values(array_filter(array_map('strval', (array) $values), fn ($v) => $v !== ''));
            if ($values) {
                $picked['o:'.$name] = $values;
            }
        }
        if ($types = array_values(array_filter(array_map('strval', (array) ($f['type'] ?? []))))) {
            $picked['type'] = $types;
        }
        if ($lines = array_values(array_filter(array_map('strval', (array) ($f['line'] ?? []))))) {
            $picked['line'] = $lines;
        }
        // Spec attributes: lists (text / select / bool) and number ranges
        $attrs = \App\Models\ProductAttribute::where('filterable', true)->orderBy('position')->orderBy('id')->get()->keyBy('id');
        $ranges = [];   // attribute id => [min, max] (either may be null)
        foreach ($attrs as $id => $a) {
            $given = $f['a'.$id] ?? null;
            if ($given === null) {
                continue;
            }
            if ($a->type === 'number') {
                $lo = is_array($given) && is_numeric($given['min'] ?? null) ? (float) $given['min'] : null;
                $hi = is_array($given) && is_numeric($given['max'] ?? null) ? (float) $given['max'] : null;
                if ($lo !== null || $hi !== null) {
                    $ranges[$id] = [$lo, $hi];
                }
            } elseif ($values = array_values(array_filter(array_map('strval', array_filter((array) $given, 'is_scalar')), fn ($v) => $v !== ''))) {
                $picked['a:'.$id] = $values;
            }
        }
        $stock = ! empty($f['stock']);
        $min = is_numeric($f['min'] ?? null) ? (int) round((float) $f['min'] * 100) : null;
        $max = is_numeric($f['max'] ?? null) ? (int) round((float) $f['max'] * 100) : null;

        // Variants with the shopper's price and (translated) options; product types
        $types = Product::whereIn('id', $ids)->pluck('product_type', 'id')->all();
        $lineOf = Product::whereIn('id', $ids)->whereNotNull('product_line_id')->pluck('product_line_id', 'id')->all();
        $lineRows = $lineOf ? \App\Models\ProductLine::published()->whereIn('id', array_unique($lineOf))->orderBy('position')->get(['id', 'handle', 'title']) : collect();
        $lineHandle = $lineRows->pluck('handle', 'id')->all();
        $lineLabels = $lineRows->mapWithKeys(fn ($l) => [$l->handle => (string) $l->title])->all();
        $specOf = [];   // product id => attribute id => [value, number]
        if ($attrs->isNotEmpty()) {
            foreach (array_chunk($ids, 500) as $chunk) {
                foreach (\App\Models\ProductAttributeValue::whereIn('product_id', $chunk)->whereIn('attribute_id', $attrs->keys())->get(['product_id', 'attribute_id', 'value', 'value_num']) as $v) {
                    $specOf[$v->product_id][$v->attribute_id] = [(string) $v->value, $v->value_num];
                }
            }
        }
        $rows = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (ProductVariant::whereIn('product_id', $chunk)->orderBy('position')->orderBy('id')->get() as $v) {
                $rows[] = ['p' => $v->product_id, 'o' => (array) $v->options, 'price' => $this->px->convert((int) $v->price),
                    'stock' => (int) $v->inventory_quantity > 0, 'type' => trim((string) ($types[$v->product_id] ?? '')),
                    'line' => (string) ($lineHandle[$lineOf[$v->product_id] ?? 0] ?? ''), 'a' => $specOf[$v->product_id] ?? []];
            }
        }

        // Does a variant pass every choice (except one group, for that group's counts)?
        $valueOf = fn (array $r, string $group) => match (true) {
            in_array($group, ['type', 'line'], true) => $r[$group],
            str_starts_with($group, 'a:') => $r['a'][(int) substr($group, 2)][0] ?? null,
            default => $r['o'][substr($group, 2)] ?? null,
        };
        $passes = function (array $r, ?string $except = null) use ($picked, $ranges, $stock, $min, $max, $valueOf): bool {
            foreach ($picked as $group => $values) {
                if ($group === $except) {
                    continue;
                }
                if (! in_array((string) $valueOf($r, $group), $values, true)) {
                    return false;
                }
            }
            foreach ($ranges as $id => [$lo, $hi]) {
                if ($except === 'a:'.$id) {
                    continue;
                }
                $n = $r['a'][$id][1] ?? null;
                if ($n === null || ($lo !== null && $n < $lo) || ($hi !== null && $n > $hi)) {
                    return false;
                }
            }
            if ($stock && $except !== 'stock' && ! $r['stock']) {
                return false;
            }
            if ($except !== 'price' && (($min !== null && $r['price'] < $min) || ($max !== null && $r['price'] > $max))) {
                return false;
            }

            return true;
        };

        // Groups: every option name used, plus product type when there's more than one
        $groups = [];
        foreach ($rows as $r) {
            foreach ($r['o'] as $name => $value) {
                $groups['o:'.$name]['label'] ??= (string) $name;
                $groups['o:'.$name]['values'][(string) $value] ??= [];
            }
            if ($r['type'] !== '') {
                $groups['type']['label'] = __('Product type');
                $groups['type']['values'][$r['type']] ??= [];
            }
            if ($r['line'] !== '') {
                $groups['line']['label'] = __('Product line');
                $groups['line']['values'][$r['line']] ??= [];
            }
            foreach ($r['a'] as $id => [$value]) {
                if (isset($attrs[$id]) && $attrs[$id]->type !== 'number') {
                    $groups['a:'.$id]['label'] = (string) $attrs[$id]->name;
                    $groups['a:'.$id]['values'][$value] ??= [];
                }
            }
        }
        foreach ($rows as $r) {
            foreach ($groups as $key => $g) {
                $value = (string) ($valueOf($r, $key) ?? '');
                if ($value !== '' && $passes($r, $key)) {
                    $groups[$key]['values'][$value][$r['p']] = true;
                }
            }
        }
        $out = [];
        foreach ($groups as $key => $g) {
            $values = array_slice($g['values'], 0, self::MAX_VALUES, true);
            if (count($g['values']) < 2 && ! isset($picked[$key])) {
                continue;   // nothing to choose between
            }
            $out[] = [
                'key' => $key, 'label' => $g['label'],
                'param' => match (true) { in_array($key, ['type', 'line'], true) => "f[$key][]", str_starts_with($key, 'a:') => 'f[a'.substr($key, 2).'][]', default => 'f[o]['.substr($key, 2).'][]' },
                'values' => array_map(fn ($value, $products) => ['value' => (string) $value, 'count' => count($products),
                    'label' => $this->valueLabel($key, (string) $value, $lineLabels, $attrs),
                    'checked' => in_array((string) $value, $picked[$key] ?? [], true)], array_keys($values), $values),
            ];
        }
        // Number specs: a range of what the other choices leave
        foreach ($attrs->where('type', 'number') as $id => $a) {
            $nums = [];
            foreach ($rows as $r) {
                if (isset($r['a'][$id][1]) && $passes($r, 'a:'.$id)) {
                    $nums[] = (float) $r['a'][$id][1];
                }
            }
            if (! $nums || (max($nums) <= min($nums) && ! isset($ranges[$id]))) {
                continue;
            }
            $out[] = ['key' => 'a:'.$id, 'type' => 'range', 'label' => (string) $a->name, 'unit' => $a->unit,
                'param_min' => "f[a{$id}][min]", 'param_max' => "f[a{$id}][max]", 'min' => floor(min($nums)), 'max' => ceil(max($nums)),
                'from' => $ranges[$id][0] ?? null, 'to' => $ranges[$id][1] ?? null, 'values' => []];
        }
        $rank = fn ($g) => ['line' => 0, 'type' => 3][$g['key']] ?? (str_starts_with($g['key'], 'a:') ? 2 : 1);
        usort($out, fn ($a, $b) => $rank($a) <=> $rank($b));   // lines, then options, then specs, then type

        // Price range of what the other choices leave
        $prices = array_column(array_filter($rows, fn ($r) => $passes($r, 'price')), 'price');
        $price = $prices ? ['min' => intdiv(min($prices), 100), 'max' => (int) ceil(max($prices) / 100),
            'from' => $min !== null ? $min / 100 : null, 'to' => $max !== null ? $max / 100 : null, 'currency' => $this->px->currency()] : null;

        // Chips for what's picked, each with a link that removes it
        $active = [];
        foreach ($picked as $key => $values) {
            foreach ($values as $value) {
                $label = $this->valueLabel($key, $value, $lineLabels, $attrs);
                $attr = str_starts_with($key, 'a:') ? ($attrs[(int) substr($key, 2)] ?? null) : null;
                $active[] = ['label' => $attr ? $attr->name.': '.$label : $label, 'url' => $this->without($request, $key, $value)];
            }
        }
        foreach ($ranges as $id => [$lo, $hi]) {
            $unit = $attrs[$id]->unit ? ' '.$attrs[$id]->unit : '';
            $active[] = ['label' => $attrs[$id]->name.': '.($lo ?? '0').' – '.($hi ?? '∞').$unit, 'url' => $this->without($request, 'a:'.$id)];
        }
        if ($stock) {
            $active[] = ['label' => __('In stock'), 'url' => $this->without($request, 'stock')];
        }
        if ($min !== null || $max !== null) {
            $active[] = ['label' => $this->px->display($min ?? 0).' – '.($max !== null ? $this->px->display($max) : '∞'), 'url' => $this->without($request, 'price')];
        }

        $any = $picked || $ranges || $stock || $min !== null || $max !== null;
        if ($any) {
            $keep = array_values(array_unique(array_column(array_filter($rows, fn ($r) => $passes($r)), 'p')));
            $query->whereIn('products.id', $keep ?: [0]);
        }

        return ['groups' => $out, 'price' => $price, 'active' => $active, 'any' => $any, 'stock' => $stock,
            'in_stock_count' => count(array_unique(array_column(array_filter($rows, fn ($r) => $r['stock'] && $passes($r, 'stock')), 'p')))];
    }

    /** This page's URL without one choice (and back on page 1). */
    private function without(Request $request, string $key, ?string $value = null): string
    {
        $q = $request->query();
        unset($q['page']);
        if ($key === 'stock') {
            unset($q['f']['stock']);
        } elseif ($key === 'price') {
            unset($q['f']['min'], $q['f']['max']);
        } elseif (str_starts_with($key, 'a:')) {
            $param = 'a'.substr($key, 2);
            if ($value === null) {
                unset($q['f'][$param]);   // a number range
            } else {
                $q['f'][$param] = array_values(array_filter((array) ($q['f'][$param] ?? []), fn ($v) => (string) $v !== $value));
            }
        } else {
            $name = substr($key, 2);
            $flat = in_array($key, ['type', 'line'], true);
            $list = $flat ? ($q['f'][$key] ?? []) : ($q['f']['o'][$name] ?? []);
            $list = array_values(array_filter((array) $list, fn ($v) => (string) $v !== $value));
            if ($flat) {
                $q['f'][$key] = $list;
            } else {
                $q['f']['o'][$name] = $list;
            }
        }

        return $request->url().($q ? '?'.http_build_query($q) : '');
    }

    /** What a filter value reads as: a line's title, yes / no, a translated spec option, else the value */
    private function valueLabel(string $key, string $value, array $lineLabels, $attrs): string
    {
        if ($key === 'line') {
            return $lineLabels[$value] ?? $value;
        }
        if (str_starts_with($key, 'a:') && ($a = $attrs[(int) substr($key, 2)] ?? null)) {
            return match ($a->type) {
                'bool' => $value === '1' ? __('Yes') : __('No'),
                'select' => app(\App\I18n\Localization::class)->get(\App\Models\ProductAttribute::TRANSLATION_TYPE, $a->id, 'option.'.$value) ?? $value,
                default => $value.($a->unit && is_numeric($value) ? ' '.$a->unit : ''),
            };
        }

        return $value;
    }

    /** The page without any filters (sort kept). */
    public static function clearUrl(Request $request): string
    {
        $q = array_diff_key($request->query(), ['f' => 1, 'page' => 1]);

        return $request->url().($q ? '?'.http_build_query($q) : '');
    }
}
