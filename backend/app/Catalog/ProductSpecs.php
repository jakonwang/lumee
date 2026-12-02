<?php

namespace App\Catalog;

use App\I18n\Localization;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductAttributeValue;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Structured product data (规格参数): the store's attribute library, each product's values, highlights,
 * materials / care and certifications.
 *
 *  - template(line): the specs the product editor pre-lists — the store-wide attributes plus those of the
 *    product's line and of the brand above it
 *  - setValues(product, specs): saves values (numbers normalised into value_num, "yes/no" into 1/0, select
 *    values matched against the options); an empty value removes the row
 *  - groupedFor(product): the spec table of the product page, by group, in the shopper's language
 *  - compare(products): rows of the comparable specs for /compare, with "differs" marked
 *
 * Translations (Translation model): attribute name / group as type "attribute" fields name, group and
 * option.{value}; per product the text values as spec.{attribute id}, highlights as highlight.{i}, materials, care.
 */
class ProductSpecs
{
    public const MAX_HIGHLIGHTS = 6;

    public const MAX_ATTRIBUTES = 300;

    public const MAX_CERTIFICATIONS = 12;

    /** Certification codes the badges know (anything else is a custom label) */
    public const CERTIFICATIONS = [
        'CE' => 'CE', 'FCC' => 'FCC', 'RoHS' => 'RoHS', 'FDA' => 'FDA', 'ISO9001' => 'ISO 9001', 'OEKO-TEX' => 'OEKO-TEX®',
        'GOTS' => 'GOTS', 'FSC' => 'FSC®', 'UKCA' => 'UKCA', 'PSE' => 'PSE', 'KC' => 'KC',
    ];

    /** Attributes for a product of this line: store-wide, the line's own and its parent's (brand > series). */
    public function template(?int $lineId): Collection
    {
        $lines = [];
        if ($lineId && ($line = \App\Models\ProductLine::find($lineId))) {
            $lines = array_filter([$line->id, $line->parent_id]);
        }

        return ProductAttribute::where(fn ($q) => $q->whereNull('product_line_id')->when($lines, fn ($w) => $w->orWhereIn('product_line_id', $lines)))
            ->orderBy('position')->orderBy('id')->get();
    }

    /** For the product editor: template attributes plus any other attribute the product already has a value for. */
    public function forEditor(Product $product): array
    {
        $values = ProductAttributeValue::where('product_id', $product->id)->pluck('value', 'attribute_id');
        $attrs = $this->template($product->product_line_id);
        $extra = $values->keys()->diff($attrs->pluck('id'));
        if ($extra->isNotEmpty()) {
            $attrs = $attrs->concat(ProductAttribute::whereIn('id', $extra)->orderBy('position')->get());
        }

        return $attrs->map(fn (ProductAttribute $a) => [...$a->toApi(), 'value' => $values[$a->id] ?? null])->values()->all();
    }

    /**
     * Save spec values. $specs: [{attribute_id, value}] or [attribute_id => value]. Attributes of other stores are refused.
     * $replace: attributes not listed are removed (the editor sends them all).
     */
    public function setValues(Product $product, array $specs, bool $replace = true): int
    {
        $pairs = [];
        foreach ($specs as $k => $s) {
            if (is_array($s)) {
                $pairs[(int) ($s['attribute_id'] ?? 0)] = $s['value'] ?? null;
            } else {
                $pairs[(int) $k] = $s;
            }
        }
        unset($pairs[0]);
        $attrs = ProductAttribute::whereIn('id', array_keys($pairs))->get()->keyBy('id');   // store-scoped
        if ($attrs->count() !== count($pairs)) {
            throw ValidationException::withMessages(['specs' => __('规格参数不存在')]);
        }
        $saved = 0;
        $keep = [];
        foreach ($pairs as $id => $raw) {
            $norm = $this->normalise($attrs[$id], $raw);
            if ($norm === null) {
                continue;
            }
            [$value, $num] = $norm;
            $keep[] = $id;
            $q = ProductAttributeValue::where('product_id', $product->id)->where('attribute_id', $id);
            if ($q->exists()) {
                $q->update(['value' => $value, 'value_num' => $num]);
            } else {
                ProductAttributeValue::create(['product_id' => $product->id, 'attribute_id' => $id, 'value' => $value, 'value_num' => $num]);
            }
            $saved++;
        }
        ProductAttributeValue::where('product_id', $product->id)
            ->when(! $replace, fn ($q) => $q->whereIn('attribute_id', array_keys($pairs)))
            ->when($keep, fn ($q) => $q->whereNotIn('attribute_id', $keep))->delete();

        return $saved;
    }

    /**
     * A raw value as stored: [value, value_num] or null when empty.
     * number: "12,5 cm" → ["12.5", 12.5]; bool: yes/no/true/1/是 → "1" / "0"; select: matched to an option (case-insensitive).
     */
    public function normalise(ProductAttribute $a, mixed $raw): ?array
    {
        if (is_bool($raw)) {
            $raw = $raw ? '1' : '0';
        }
        $raw = trim(Str::limit((string) $raw, 250, ''));
        if ($raw === '') {
            return null;
        }
        switch ($a->type) {
            case 'number':
                $num = self::number($raw);
                if ($num === null) {
                    throw ValidationException::withMessages(['specs' => __('「:name」需要填数字', ['name' => $a->getRawOriginal('name')])]);
                }

                return [rtrim(rtrim(number_format($num, 4, '.', ''), '0'), '.'), $num];
            case 'bool':
                $yes = in_array(mb_strtolower($raw), ['1', 'true', 'yes', 'y', 'on', '是', '有'], true);
                $no = in_array(mb_strtolower($raw), ['0', 'false', 'no', 'n', 'off', '否', '无'], true);
                if (! $yes && ! $no) {
                    throw ValidationException::withMessages(['specs' => __('「:name」只能是“是”或“否”', ['name' => $a->getRawOriginal('name')])]);
                }

                return [$yes ? '1' : '0', $yes ? 1.0 : 0.0];
            case 'select':
                $options = array_values((array) $a->options);
                if ($options) {
                    $match = collect($options)->first(fn ($o) => mb_strtolower((string) $o) === mb_strtolower($raw));
                    if ($match === null) {
                        throw ValidationException::withMessages(['specs' => __('「:name」只能选：:options', ['name' => $a->getRawOriginal('name'), 'options' => implode(' / ', $options)])]);
                    }
                    $raw = (string) $match;
                }

                return [$raw, null];
            default:
                return [$raw, self::number($raw) !== null && preg_match('/^-?[\d.,]+$/', $raw) ? self::number($raw) : null];
        }
    }

    /** The first number in a text ("1,5 kg" → 1.5, "1,200 mAh" → 1200) or null */
    public static function number(string $raw): ?float
    {
        if (! preg_match('/-?\d[\d.,\s]*/u', $raw, $m)) {
            return null;
        }
        $n = preg_replace('/\s+/u', '', $m[0]);
        $n = rtrim($n, '.,');
        if (preg_match('/^-?\d{1,3}(,\d{3})+(\.\d+)?$/', $n)) {
            $n = str_replace(',', '', $n);           // 1,200.5
        } elseif (preg_match('/^-?\d{1,3}(\.\d{3})+(,\d+)?$/', $n)) {
            $n = str_replace(['.', ','], ['', '.'], $n);   // 1.200,5
        } else {
            $n = str_replace(',', '.', $n);           // 12,5
        }

        return is_numeric($n) ? (float) $n : null;
    }

    /** A stored value as shoppers see it (unit added, yes/no and options translated). */
    public function display(ProductAttribute $a, string $value, int $productId): string
    {
        $l10n = app(Localization::class);

        return match ($a->type) {
            'bool' => $value === '1' ? __('Yes') : __('No'),
            'number' => $value.($a->unit ? ' '.$a->unit : ''),
            'select' => $l10n->get(ProductAttribute::TRANSLATION_TYPE, $a->id, 'option.'.$value) ?? $value,
            default => ($l10n->get(Product::TRANSLATION_TYPE, $productId, 'spec.'.$a->id) ?? $value).($a->unit && is_numeric($value) ? ' '.$a->unit : ''),
        };
    }

    /**
     * The spec table: [{group, rows: [{name, value}]}] — filled values only, groups in attribute order.
     * Uses the product's loaded specs.attribute when there (one query otherwise).
     */
    public function groupedFor(Product $product): array
    {
        $values = $product->relationLoaded('specs') ? $product->specs : $product->specs()->with('attribute')->get();
        $values = $values->filter(fn ($v) => $v->attribute)->sortBy(fn ($v) => [$v->attribute->position, $v->attribute->id]);
        $groups = [];
        foreach ($values as $v) {
            $group = trim((string) $v->attribute->group) ?: __('Specifications');
            $groups[$group][] = ['name' => (string) $v->attribute->name, 'value' => $this->display($v->attribute, (string) $v->value, $product->id), 'attribute_id' => $v->attribute->id];
        }

        return array_map(fn ($g, $rows) => ['group' => $g, 'rows' => $rows], array_keys($groups), $groups);
    }

    /** schema.org additionalProperty entries for the product's JSON-LD */
    public function structured(Product $product): array
    {
        $out = [];
        foreach ($this->groupedFor($product) as $g) {
            foreach ($g['rows'] as $r) {
                $out[] = ['@type' => 'PropertyValue', 'name' => $r['name'], 'value' => $r['value']];
            }
        }

        return $out;
    }

    /**
     * Comparison rows for several products: comparable attributes any of them has, each with the value per product
     * (null = not given) and whether the values differ. @return list<array{name: string, group: string, values: array<int, ?string>, differs: bool}>
     */
    public function compare(Collection $products): array
    {
        $ids = $products->pluck('id')->all();
        $values = ProductAttributeValue::with('attribute')->whereIn('product_id', $ids)->get()
            ->filter(fn ($v) => $v->attribute && $v->attribute->comparable);
        $rows = [];
        foreach ($values->groupBy('attribute_id') as $attrId => $list) {
            $a = $list->first()->attribute;
            $per = [];
            foreach ($ids as $pid) {
                $v = $list->firstWhere('product_id', $pid);
                $per[$pid] = $v ? $this->display($a, (string) $v->value, $pid) : null;
            }
            $rows[] = ['name' => (string) $a->name, 'group' => (string) ($a->group ?: ''), 'position' => [$a->position, $a->id],
                'values' => $per, 'differs' => count(array_unique(array_map(fn ($x) => (string) $x, $per))) > 1];
        }
        usort($rows, fn ($x, $y) => $x['position'] <=> $y['position']);

        return array_map(fn ($r) => array_diff_key($r, ['position' => 1]), $rows);
    }

    /** Highlights in the shopper's language (≤ 6, empty dropped) */
    public function highlights(Product $product): array
    {
        $l10n = app(Localization::class);
        $out = [];
        foreach (array_values((array) $product->highlights) as $i => $h) {
            $text = $l10n->get(Product::TRANSLATION_TYPE, $product->id, "highlight.$i") ?? (string) $h;
            if (trim($text) !== '') {
                $out[] = $text;
            }
        }

        return array_slice($out, 0, self::MAX_HIGHLIGHTS);
    }

    /** [{code, label, known}] — known codes get their badge */
    public function certifications(Product $product): array
    {
        return array_map(fn ($c) => ['code' => $c, 'label' => self::CERTIFICATIONS[$c] ?? $c, 'known' => isset(self::CERTIFICATIONS[$c])],
            array_values((array) $product->certifications));
    }

    public static function cleanHighlights(mixed $list): ?array
    {
        $out = collect((array) $list)->map(fn ($h) => Str::limit(trim(preg_replace('/\s+/u', ' ', (string) $h)), 160, ''))->filter()->unique()->take(self::MAX_HIGHLIGHTS)->values()->all();

        return $out ?: null;
    }

    /** Known codes written the canonical way; custom labels kept (short, plain) */
    public static function cleanCertifications(mixed $list): ?array
    {
        $known = array_change_key_case(array_combine(array_keys(self::CERTIFICATIONS), array_keys(self::CERTIFICATIONS)));
        $out = [];
        foreach ((array) $list as $c) {
            $c = trim(strip_tags((string) $c));
            if ($c === '') {
                continue;
            }
            $key = strtolower(str_replace([' ', '®'], '', $c));
            $out[] = $known[$key] ?? Str::limit($c, 40, '');
        }
        $out = array_slice(array_values(array_unique($out)), 0, self::MAX_CERTIFICATIONS);

        return $out ?: null;
    }

    /** How complete the specs are: share of the line's template filled (1.0 when there is no template) */
    public function fillRatio(Product $product): ?float
    {
        $template = $this->template($product->product_line_id)->pluck('id');
        if ($template->isEmpty()) {
            return null;
        }
        $filled = ProductAttributeValue::where('product_id', $product->id)->whereIn('attribute_id', $template)->count();

        return $filled / $template->count();
    }
}
