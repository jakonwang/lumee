<?php

namespace App\I18n;

use App\Ai\AiModels;
use App\Jobs\TranslateShopperText;
use App\LeadFinder\LeadAi;
use App\LeadFinder\LeadSettings;
use App\Models\BlogPost;
use App\Models\Collection;
use App\Models\Menu;
use App\Models\Page;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductAttributeValue;
use App\Models\ProductLine;
use App\Models\ProductOption;
use App\Models\ProductVariant;
use App\Models\ShippingRate;
use App\Models\Store;
use App\Models\StoreTheme;
use App\Models\StoreThemeMarket;
use App\Models\Translation;
use App\Storefront\PageCache;
use App\Tenancy\CurrentStore;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Storefronts sell abroad, so shoppers must never see Chinese: text a merchant types or collects (1688 titles,
 * "颜色 / 尺码" options, descriptions, pages, menus, theme text…) is translated by AI into the store's language
 * right after it is saved (queued: TranslateShopperText). The admin itself stays in Chinese.
 *
 * Writes back quietly (no model events, so the job doesn't trigger itself) and drops the store's cached pages.
 * Without an AI key nothing changes; the store's self-check (Doctor) then lists what still has Chinese.
 */
class ShopperText
{
    /** What a saved model means for translation: [job type, resource id, the attributes shoppers see] */
    private const WATCH = [
        Product::class => ['product', null, ['title', 'description', 'product_type', 'materials', 'care', 'highlights', 'seo']],
        ProductOption::class => ['product', 'product_id', ['name', 'values']],
        ProductVariant::class => ['product', 'product_id', ['title', 'options']],
        ProductAttributeValue::class => ['product', 'product_id', ['value']],
        Collection::class => ['collection', null, ['title', 'description', 'seo']],
        Page::class => ['page', null, ['title', 'body', 'seo']],
        BlogPost::class => ['post', null, ['title', 'excerpt', 'body', 'tags', 'seo']],
        ProductLine::class => ['line', null, ['title', 'tagline', 'story', 'highlights', 'seo']],
        ShippingRate::class => ['shipping', null, ['name', 'description']],
        ProductAttribute::class => ['attribute', null, ['name', 'group', 'options']],
        Menu::class => ['menu', null, ['items']],
        StoreTheme::class => ['theme', null, ['draft', 'published']],
        StoreThemeMarket::class => ['theme_market', null, ['draft', 'published']],
        Translation::class => ['translation', null, ['value']],
    ];

    /** Plain fields per resource type (anything nested — seo, highlights, theme settings — is walked). */
    private const FIELDS = [
        'collection' => [Collection::class, ['title', 'description', 'seo']],
        'page' => [Page::class, ['title', 'body', 'seo']],
        'post' => [BlogPost::class, ['title', 'excerpt', 'body', 'tags', 'seo']],
        'line' => [ProductLine::class, ['title', 'tagline', 'story', 'highlights', 'seo']],
        'shipping' => [ShippingRate::class, ['name', 'description']],
        'theme' => [StoreTheme::class, ['draft', 'published']],
        'theme_market' => [StoreThemeMarket::class, ['draft', 'published']],
    ];

    /** Queue a translation whenever a save puts Chinese into something shoppers see. */
    public static function watch(): void
    {
        foreach (self::WATCH as $class => [$type, $idKey, $fields]) {
            $class::saved(function (Model $m) use ($type, $idKey, $fields) {
                $changed = $m->wasRecentlyCreated && ! $m->getChanges() ? $fields : array_intersect($fields, array_keys($m->getChanges()));
                $locale = $m instanceof Translation ? (string) $m->locale : null;
                foreach ($changed as $f) {
                    if (self::needs($m->getAttributeValue($f), $locale)) {
                        TranslateShopperText::soon((int) $m->getAttribute('store_id'), $type, (int) ($idKey ? $m->getAttribute($idKey) : $m->getKey()));

                        return;
                    }
                }
            });
        }
    }

    /** Chinese anywhere in a value (strings, nested arrays). For Japanese, kanji next to kana is Japanese, not Chinese. */
    public static function needs(mixed $value, ?string $locale = null): bool
    {
        if (is_array($value)) {
            foreach ($value as $v) {
                if (self::needs($v, $locale)) {
                    return true;
                }
            }

            return false;
        }
        if (! is_string($value) || ! preg_match('/\p{sc=Han}/u', $value)) {
            return false;
        }

        return ! (str_starts_with((string) $locale, 'ja') && preg_match('/[\p{Hiragana}\p{Katakana}]/u', $value));
    }

    public static function ready(Store $store): bool
    {
        return LeadSettings::anthropicKey($store) !== null;
    }

    /** Translate one resource; false when there was nothing to do or no AI. Runs with $store as the current store. */
    public function fix(Store $store, string $type, int $id): bool
    {
        if (! self::ready($store)) {
            return false;
        }
        $current = app(CurrentStore::class);
        $previous = $current->get();
        $current->set($store);
        try {
            $done = rescue(fn () => match ($type) {
                'product' => ($p = Product::find($id)) ? $this->product($store, $p) : false,
                'attribute' => ($a = ProductAttribute::find($id)) ? $this->attribute($store, $a) : false,
                'menu' => ($m = Menu::find($id)) ? $this->fields($store, $m, ['items']) : false,
                'translation' => ($t = Translation::find($id)) ? $this->fields($store, $t, ['value'], (string) $t->locale) : false,
                default => isset(self::FIELDS[$type]) && ($m = self::FIELDS[$type][0]::find($id)) ? $this->fields($store, $m, self::FIELDS[$type][1]) : false,
            }, false);   // AI unavailable or unusable: left as it is, the hourly self-check queues it again
        } finally {
            $current->set($previous);
        }
        if ($done) {
            PageCache::bump($store->id);
        }

        return $done;
    }

    /**
     * Title, description, SEO, specs, and the options — renamed together with every variant that uses them.
     * Tags are left alone: shoppers don't see them and smart-collection rules match them as typed.
     */
    private function product(Store $store, Product $p): bool
    {
        $p->load(['options', 'variants', 'specs.attribute']);
        $locale = Localization::storeDefault($store);
        $own = ['title', 'description', 'product_type', 'materials', 'care', 'highlights', 'seo'];
        $texts = [];
        foreach ($own as $f) {
            $texts[] = $p->getAttributeValue($f);
        }
        foreach ($p->options as $o) {
            $texts[] = $o->getRawOriginal('name');
            $texts[] = (array) json_decode((string) $o->getRawOriginal('values'), true);
        }
        foreach ($p->variants as $v) {
            $texts[] = $v->getRawOriginal('title');
            $options = (array) $v->getAttributeValue('options');
            $texts[] = [array_keys($options), array_values($options)];
        }
        $specs = $p->specs->filter(fn ($s) => $s->attribute && $s->attribute->type === 'text' && ! is_numeric($s->value));
        $texts[] = $specs->pluck('value')->all();
        if (! self::needs($texts, $locale)) {
            return false;
        }
        $map = $this->translate($store, self::strings($texts, $locale), $locale);
        $tr = fn ($v) => self::walk($v, $map);

        foreach ($own as $f) {
            $p->setAttribute($f, $tr($p->getAttributeValue($f)));
        }
        $p->saveQuietly();

        // Options: new names / values must stay distinct, or variants would collide
        $rename = [];   // old option name => [new name, [old value => new value]]
        foreach ($p->options as $o) {
            $oldName = (string) $o->getRawOriginal('name');
            $oldValues = (array) json_decode((string) $o->getRawOriginal('values'), true);
            $values = [];
            $taken = [];
            foreach ($oldValues as $v) {
                $new = $tr((string) $v);
                for ($n = 2; in_array(mb_strtolower($new), $taken, true); $n++) {
                    $new = $tr((string) $v)." ($n)";
                }
                $taken[] = mb_strtolower($new);
                $values[(string) $v] = $new;
            }
            $rename[$oldName] = [$tr($oldName), $values];
            $o->forceFill(['name' => $rename[$oldName][0], 'values' => array_values($values)])->saveQuietly();
        }
        foreach ($p->variants as $v) {
            $options = [];
            foreach ((array) $v->getAttributeValue('options') as $name => $value) {
                [$newName, $values] = $rename[$name] ?? [$tr((string) $name), []];
                $options[$newName] = $values[(string) $value] ?? $tr($value);
            }
            $v->forceFill(['options' => $options, 'title' => $options ? implode(' / ', array_map('strval', $options)) : $tr($v->getRawOriginal('title'))])->saveQuietly();
        }
        // The other languages' option translations are keyed by the option name and value
        foreach (Translation::where('type', 'product')->where('resource_id', $p->id)->where('field', 'like', 'option.%')->get() as $t) {
            foreach ($rename as $old => [$newName, $values]) {
                if ($t->field === "option.$old") {
                    $t->forceFill(['field' => "option.$newName"])->saveQuietly();
                } elseif (str_starts_with($t->field, "option.$old.") && isset($values[$v = substr($t->field, strlen("option.$old."))])) {
                    $t->forceFill(['field' => "option.$newName.{$values[$v]}"])->saveQuietly();
                }
            }
        }
        foreach ($specs as $s) {
            $s->forceFill(['value' => $tr($s->value)])->saveQuietly();
        }

        return true;
    }

    /** Spec attribute: name, group, and select options (the products' chosen values follow). */
    private function attribute(Store $store, ProductAttribute $a): bool
    {
        $locale = Localization::storeDefault($store);
        $texts = [$a->getRawOriginal('name'), $a->getRawOriginal('group'), (array) $a->options];
        if (! self::needs($texts, $locale)) {
            return false;
        }
        $map = $this->translate($store, self::strings($texts, $locale), $locale);
        $old = (array) $a->options;
        $a->forceFill(['name' => self::walk($a->getRawOriginal('name'), $map), 'group' => self::walk($a->getRawOriginal('group'), $map), 'options' => self::walk($old, $map)])->saveQuietly();
        if ($a->type === 'select') {
            foreach ($old as $o) {
                if (isset($map[$o])) {
                    ProductAttributeValue::where('attribute_id', $a->id)->where('value', $o)->update(['value' => $map[$o]]);
                }
            }
        }

        return true;
    }

    /** Any model whose listed attributes hold shopper text (strings or nested arrays). */
    private function fields(Store $store, Model $m, array $attributes, ?string $locale = null): bool
    {
        $locale ??= Localization::storeDefault($store);
        $values = array_map(fn ($f) => $m->getAttributeValue($f), $attributes);
        if (! self::needs($values, $locale)) {
            return false;
        }
        $map = $this->translate($store, self::strings($values, $locale), $locale);
        foreach ($attributes as $f) {
            $m->setAttribute($f, self::walk($m->getAttributeValue($f), $map));
        }
        $m->saveQuietly();

        return true;
    }

    /**
     * Claude translates the strings into the language; returns original => translation (strings it couldn't make
     * Chinese-free are left out, so they stay as they were and the self-check still shows them).
     *
     * @param  string[]  $strings
     * @return array<string, string>
     */
    public function translate(Store $store, array $strings, string $locale): array
    {
        $language = Localization::languages()[$locale] ?? $locale;
        $map = [];
        foreach (self::batches($strings) as $batch) {
            $prompt = implode("\n", [
                "Translate every text below into $language. They are shown to shoppers on an international online store.",
                'Write natural, concise retail copy a native speaker would use. Translate all Chinese; keep text already in '.$language.' as it is.',
                'Keep HTML tags and attributes, Markdown, URLs, numbers, sizes, units, model numbers, brand names and placeholders like :name or {{ x }} exactly.',
                'Option values (colors, sizes, materials) stay short: "红色" → "Red", "均码" → "One size".',
                'The result must not contain any Chinese characters.',
                'Return {"items": [{"i": <index>, "text": <translation>}]} with one item per text.',
                '',
                json_encode(array_map(fn ($i, $s) => ['i' => $i, 'text' => $s], array_keys($batch), $batch), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
            $out = app(LeadAi::class)->json($store, $prompt, [
                'type' => 'object',
                'properties' => ['items' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => ['i' => ['type' => 'integer'], 'text' => ['type' => 'string']],
                    'required' => ['i', 'text'], 'additionalProperties' => false,
                ]]],
                'required' => ['items'], 'additionalProperties' => false,
            ], 'low', 16000, [], AiModels::for($store, 'routine'), 'auto_translate');
            foreach ((array) ($out['items'] ?? []) as $item) {
                $src = $batch[$item['i'] ?? -1] ?? null;
                $text = trim((string) ($item['text'] ?? ''));
                if ($src !== null && $text !== '' && ! self::needs($text, $locale)) {
                    $map[$src] = $text;
                }
            }
        }
        if (! $map && $strings) {
            throw new RuntimeException('AI translation returned nothing usable');
        }

        return $map;
    }

    /** @return string[] the distinct strings in $values that need translating */
    private static function strings(mixed $values, ?string $locale): array
    {
        $out = [];
        array_walk_recursive($values, function ($v) use (&$out, $locale) {
            if (is_string($v) && self::needs($v, $locale)) {
                $out[$v] = true;
            }
        });

        return array_keys($out);
    }

    /** Replace every translated string in a value (nested arrays kept as they are, keys included). */
    private static function walk(mixed $value, array $map): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($v) => self::walk($v, $map), $value);
        }

        return is_string($value) ? ($map[$value] ?? $value) : $value;
    }

    /** Up to 60 strings / ~12,000 characters per request; a longer single text goes alone. */
    private static function batches(array $strings): array
    {
        $batches = [];
        $cur = [];
        $len = 0;
        foreach (array_values($strings) as $s) {
            if ($cur && (count($cur) >= 60 || $len + mb_strlen($s) > 12000)) {
                $batches[] = $cur;
                [$cur, $len] = [[], 0];
            }
            $cur[] = $s;
            $len += mb_strlen($s);
        }

        return $cur ? [...$batches, $cur] : $batches;
    }

    /**
     * What shoppers can still see in Chinese (for the self-check and the backfill command).
     *
     * @return list<array{0: string, 1: int}> [type, id] pairs, current store
     */
    public static function pending(Store $store, int $limit = 500): array
    {
        $locale = Localization::storeDefault($store);
        $found = [];
        $add = function (string $type, $rows, array $fields) use (&$found, $locale, $limit) {
            foreach ($rows as $r) {
                if (count($found) >= $limit) {
                    return;
                }
                if (self::needs(array_map(fn ($f) => $r->getAttributeValue($f), $fields), $r instanceof Translation ? $r->locale : $locale)) {
                    $found[$type.':'.$r->getKey()] = [$type, (int) $r->getKey()];
                }
            }
        };
        Product::with('options', 'variants')->where('status', '!=', 'archived')->lazyById(200)->each(function (Product $p) use (&$found, $locale, $limit) {
            if (count($found) >= $limit) {
                return false;
            }
            if (self::needs([
                array_map(fn ($f) => $p->getAttributeValue($f), ['title', 'description', 'product_type', 'materials', 'care', 'highlights', 'seo']),
                $p->options->map(fn ($o) => [$o->getRawOriginal('name'), (array) json_decode((string) $o->getRawOriginal('values'), true)])->all(),
                $p->variants->map(fn ($v) => $v->getRawOriginal('title'))->all(),
            ], $locale)) {
                $found['product:'.$p->id] = ['product', $p->id];
            }
        });
        foreach (self::FIELDS as $type => [$class, $fields]) {
            $add($type, $class::query()->lazyById(200), $fields);
        }
        $add('attribute', ProductAttribute::query()->lazyById(200), ['name', 'group', 'options']);
        $add('menu', Menu::query()->lazyById(200), ['items']);
        $add('translation', Translation::query()->lazyById(500), ['value']);

        return array_values($found);
    }
}
