<?php

namespace App\Themes;

use App\Models\Store;
use App\Models\StoreMedia;
use App\Models\StoreTheme;
use Illuminate\Support\Str;
use InvalidArgumentException;

class ThemeService
{
    /** Valid collection / product ids for the sanitize() call in progress (null = don't check). */
    private ?array $collectionIds = null;

    private ?array $lineIds = null;

    private ?array $productIds = null;

    /** Where a block may go when its schema doesn't say (the theme's own home blocks). */
    public const DEFAULT_PLACEMENT = ['home', 'page'];

    /** Shown on every block: show it everywhere, or only on computers / phones. */
    public const VISIBILITY_FIELD = ['type' => 'select', 'label' => '显示在', 'options' => ['all' => '电脑和手机', 'desktop' => '只在电脑上', 'mobile' => '只在手机上'], 'default' => 'all'];

    /**
     * Shown on every block, in the editor's "block style" group: a colour scheme (settings.schemes; "default" =
     * the page colours), top / bottom spacing ("theme" = the block's own) and width. The defaults are today's look.
     * A block that already has a field of the same name (the video's own "width") keeps it.
     */
    public const SECTION_STYLE_FIELDS = [
        'color_scheme' => ['type' => 'select', 'label' => '配色方案', 'group' => 'style', 'ui' => 'scheme',
            'options' => ['default' => '跟随页面', 's1' => '配色 1', 's2' => '配色 2', 's3' => '配色 3', 's4' => '配色 4'], 'default' => 'default'],
        'padding_top' => ['type' => 'select', 'label' => '上边距', 'group' => 'style',
            'options' => ['theme' => '主题默认', '0' => '无', 's' => '小', 'm' => '中', 'l' => '大', 'xl' => '特大'], 'default' => 'theme'],
        'padding_bottom' => ['type' => 'select', 'label' => '下边距', 'group' => 'style',
            'options' => ['theme' => '主题默认', '0' => '无', 's' => '小', 'm' => '中', 'l' => '大', 'xl' => '特大'], 'default' => 'theme'],
        'width' => ['type' => 'select', 'label' => '内容宽度', 'group' => 'style',
            'options' => ['contained' => '居中（页面宽度）', 'full' => '通栏'], 'default' => 'contained'],
    ];

    /** Shown on every block, in the editor's collapsed "advanced" group: CSS that only applies to this block. */
    public const SECTION_ADVANCED_FIELDS = [
        'custom_css' => ['type' => 'css', 'label' => '自定义 CSS（只作用于本模块）', 'group' => 'advanced', 'max' => 5000, 'default' => ''],
    ];

    /** Section ids the header / footer regions use (sections never get them). */
    public const RESERVED_IDS = ['header', 'footer'];

    /** Templates that can have alternate versions ("product.gift", "collection.bridal"). */
    public const VARIANT_BASES = ['product', 'collection'];

    /** The part after the dot of an alternate template's key ("default" is reserved for the base template). */
    public const VARIANT_SUFFIX = '/^[a-z0-9][a-z0-9_-]{0,29}$/';

    /** Alternate templates per base. */
    public const MAX_VARIANTS = 20;

    /** "product.gift" → ['product', 'gift']; null when it isn't a valid alternate template key. */
    public static function variantKey(string $key): ?array
    {
        $parts = explode('.', $key, 2);
        if (count($parts) !== 2) {
            return null;
        }
        [$base, $suffix] = $parts;

        return in_array($base, self::VARIANT_BASES, true) && $suffix !== 'default' && preg_match(self::VARIANT_SUFFIX, $suffix) ? [$base, $suffix] : null;
    }

    public function schema(string $theme): array
    {
        $schema = config("themes.$theme") ?? throw new InvalidArgumentException("Unknown theme [$theme]");
        foreach ($schema['sections'] as $type => $def) {
            $schema['sections'][$type]['on'] = $def['on'] ?? self::DEFAULT_PLACEMENT;
            $schema['sections'][$type]['fields'] = [...$def['fields'], 'visibility' => self::VISIBILITY_FIELD]
                + self::SECTION_STYLE_FIELDS + self::SECTION_ADVANCED_FIELDS;
            if (! empty($def['blocks'])) {
                $schema['sections'][$type]['min_blocks'] = $def['min_blocks'] ?? 0;
                $schema['sections'][$type]['max_blocks'] = $def['max_blocks'] ?? SectionBlocks::DEFAULT_MAX;
                $schema['sections'][$type]['default_blocks'] = $def['default_blocks'] ?? [];
            }
        }
        $schema['templates'] ??= [];
        $schema['regions'] ??= [];

        return $schema;
    }

    /** Fresh config for a theme: every setting at its default, the default home sections and page templates. */
    public function defaults(string $theme): array
    {
        $schema = $this->schema($theme);
        $sections = [];
        foreach ($schema['default_sections'] as $i => $s) {
            $sections[] = $this->withStyle($this->newSection($theme, $s['type'], $s['type'].'-'.($i + 1)), $s);
        }

        return ['settings' => $this->fieldDefaults($schema['settings']), 'sections' => $sections,
            'templates' => $this->templateDefaults($theme), 'template_names' => (object) [], 'pages' => (object) [], 'regions' => $this->emptyRegions($schema)];
    }

    /** Default blocks of the product / collection / cart templates (ids prefixed with the template). */
    public function templateDefaults(string $theme): array
    {
        $out = [];
        foreach ($this->schema($theme)['templates'] as $key => $t) {
            if ($key !== 'page') {
                $out[$key] = array_map(fn ($type) => $this->newSection($theme, $type, "$key-$type"), $t['default']);
            }
        }

        return $out;
    }

    /** Starting blocks of a new campaign landing page. */
    public function pageDefaults(string $theme, int $pageId): array
    {
        return array_map(fn ($type) => $this->newSection($theme, $type, "p{$pageId}-$type"), $this->schema($theme)['templates']['page']['default'] ?? ['hero']);
    }

    /** A new section: field defaults ("new_default" where a field has one, unless $fresh is false: a saved config's gap). */
    public function newSection(string $theme, string $type, ?string $id = null, bool $fresh = true): array
    {
        $def = $this->schema($theme)['sections'][$type] ?? throw new InvalidArgumentException("Unknown section [$type]");

        return [
            'id' => $id ?? $type.'-'.Str::lower(Str::random(6)),
            'type' => $type,
            'enabled' => true,
            'settings' => $fresh ? self::newSettings($def['fields']) : SectionBlocks::fieldDefaults($def['fields']),
            'blocks' => SectionBlocks::defaults($def),
        ];
    }

    /** A new section's values: the field defaults, with "new_default" where a field has one (saved sections keep "default"). */
    private static function newSettings(array $fields): array
    {
        $values = SectionBlocks::fieldDefaults($fields);
        foreach ($fields as $key => $f) {
            if (array_key_exists('new_default', $f) && array_key_exists($key, $values)) {
                $values[$key] = $f['new_default'];
            }
        }

        return $values;
    }

    /** {header: {blocks: []}, footer: {blocks: []}} for the theme's regions. */
    private function emptyRegions(array $schema): array
    {
        return array_map(fn () => ['blocks' => []], $schema['regions'] ?? []);
    }

    /**
     * A block's style from a short form (theme default home pages, industry templates):
     * "scheme" => s1…s4, "pad" => top and bottom spacing, "width" => contained / full. Cleaned by sanitize().
     */
    public function withStyle(array $section, array $style): array
    {
        foreach (['scheme' => ['color_scheme'], 'pad' => ['padding_top', 'padding_bottom'], 'width' => ['width']] as $key => $fields) {
            if (isset($style[$key])) {
                foreach ($fields as $f) {
                    $section['settings'][$f] = (string) $style[$key];
                }
            }
        }

        return $section;
    }

    /**
     * Clean untrusted editor input against the schema: unknown keys are dropped,
     * every value is coerced/validated, missing values fall back to defaults.
     */
    public function sanitize(string $theme, array $input, bool $checkMedia = true): array
    {
        $schema = $this->schema($theme);
        // Referenced records must belong to the current store (all three models are store-scoped)
        $mediaIds = $checkMedia ? $this->existingMediaIds($input) : null;
        $this->collectionIds = $checkMedia ? \App\Models\Collection::pluck('id')->all() : null;
        $this->lineIds = $checkMedia ? \App\Models\ProductLine::pluck('id')->all() : null;
        $this->productIds = $checkMedia ? $this->existingProductIds($input) : null;

        $settings = [];
        foreach ($schema['settings'] as $group => $def) {
            foreach ($def['fields'] as $key => $field) {
                if (! SectionBlocks::isDisplay($field)) {
                    $settings[$group][$key] = $this->coerce($field, $input['settings'][$group][$key] ?? null, $mediaIds);
                }
            }
        }

        // Block ids are unique across the whole config (market overrides and translations key on them)
        $usedIds = [];
        $sections = $this->sanitizeList($schema, 'home', $input['sections'] ?? [], $mediaIds, $usedIds);

        $templates = [];
        foreach ($schema['templates'] as $key => $t) {
            if ($key === 'page') {
                continue;
            }
            $raw = $input['templates'][$key] ?? null;
            if (is_array($raw)) {
                $templates[$key] = $this->sanitizeList($schema, $key, $raw, $mediaIds, $usedIds);

                continue;
            }
            $templates[$key] = [];   // saved before this template: its default blocks, today's look
            foreach ($t['default'] as $type) {
                $templates[$key][] = $this->newSection($theme, $type, $this->freeId("$key-$type", $usedIds), false);
            }
        }

        // Alternate templates ("product.gift"): cleaned like their base, at most 20 per base, in the order given
        $names = [];
        $perBase = [];
        $rawNames = is_array($input['template_names'] ?? null) || is_object($input['template_names'] ?? null) ? (array) $input['template_names'] : [];
        foreach ((array) ($input['templates'] ?? []) as $key => $raw) {
            $variant = is_string($key) ? self::variantKey($key) : null;
            if (! $variant || ! is_array($raw) || ! isset($schema['templates'][$variant[0]]) || isset($templates[$key])) {
                continue;
            }
            [$base, $suffix] = $variant;
            if (($perBase[$base] = ($perBase[$base] ?? 0) + 1) > self::MAX_VARIANTS) {
                continue;
            }
            $templates[$key] = $this->sanitizeList($schema, $base, $raw, $mediaIds, $usedIds);
            $name = is_string($rawNames[$key] ?? null) ? self::plainName($rawNames[$key]) : '';
            $names[$key] = $name !== '' ? $name : $suffix;
        }

        // Campaign landing pages: blocks per page id
        $pages = [];
        foreach ((array) ($input['pages'] ?? []) as $pageId => $raw) {
            if (ctype_digit((string) $pageId) && is_array($raw) && count($pages) < 200) {
                $pages[(string) $pageId] = $this->sanitizeList($schema, 'page', $raw, $mediaIds, $usedIds);
            }
        }

        // Header / footer regions: their own blocks (configs saved before them have none)
        $regions = [];
        $coerce = fn (array $f, mixed $v) => $this->coerce($f, $v, $mediaIds);
        foreach ($schema['regions'] as $name => $def) {
            $raw = $input['regions'][$name]['blocks'] ?? null;
            $regions[$name] = ['blocks' => SectionBlocks::sanitize($def, $raw, $coerce)];
        }

        return ['settings' => $settings, 'sections' => $sections, 'templates' => $templates, 'template_names' => (object) $names,
            'pages' => (object) $pages, 'regions' => $regions];
    }

    /** An alternate template's name: plain text, one line, at most 60 characters. */
    private static function plainName(string $name): string
    {
        $name = preg_replace('/\p{C}/u', '', strip_tags($name)) ?? '';

        return trim(Str::limit(trim($name), 60, ''));
    }

    /**
     * One section from outside a config (the saved-sections library): {type, settings, blocks} cleaned against the
     * theme's schema as if it were placed on the first page its type can go on. Null when the type is unknown here,
     * or is a template's own content (product info, the product grid, the bag).
     */
    public function sanitizeSection(string $theme, array $raw, bool $checkMedia = true): ?array
    {
        $schema = $this->schema($theme);
        $type = is_string($raw['type'] ?? null) ? $raw['type'] : null;
        $def = $type !== null ? ($schema['sections'][$type] ?? null) : null;
        $fixed = array_filter(array_column($schema['templates'], 'fixed'));
        if (! $def || in_array($type, $fixed, true) || ! $def['on']) {
            return null;
        }
        $mediaIds = $checkMedia ? $this->existingMediaIds($raw) : null;
        $this->collectionIds = $checkMedia ? \App\Models\Collection::pluck('id')->all() : null;
        $this->lineIds = $checkMedia ? \App\Models\ProductLine::pluck('id')->all() : null;
        $this->productIds = $checkMedia ? $this->existingProductIds($raw) : null;
        $usedIds = [];
        $place = $def['on'][0];
        // sanitizeList puts a template's fixed block back; a place without one keeps just this section
        $schema['templates'][$place]['fixed'] = null;
        $one = ['type' => $type, 'enabled' => true, 'settings' => is_array($raw['settings'] ?? null) ? $raw['settings'] : []];
        if (is_array($raw['blocks'] ?? null)) {
            $one['blocks'] = $raw['blocks'];   // without a list: the type's default blocks
        }
        $list = $this->sanitizeList($schema, $place, [$one], $mediaIds, $usedIds);
        $s = $list[0] ?? null;

        return $s ? ['type' => $s['type'], 'settings' => $s['settings'], 'blocks' => $s['blocks']] : null;
    }

    /** One list of blocks for a place (home, page, product, collection, cart). */
    private function sanitizeList(array $schema, string $place, array $input, ?array $mediaIds, array &$usedIds): array
    {
        $sections = [];
        $perType = [];
        foreach (array_slice(array_values($input), 0, $schema['max_sections']) as $raw) {
            $type = is_array($raw) ? ($raw['type'] ?? null) : null;
            $def = is_string($type) ? ($schema['sections'][$type] ?? null) : null;
            if (! $def || ! in_array($place, $def['on'], true)) {
                continue;
            }
            $perType[$type] = ($perType[$type] ?? 0) + 1;
            if (isset($def['max_per_page']) && $perType[$type] > $def['max_per_page']) {
                continue;
            }

            $id = is_string($raw['id'] ?? null) && preg_match('/^[a-z0-9_-]{1,40}$/', $raw['id']) && ! isset($usedIds[$raw['id']])
                && ! in_array($raw['id'], self::RESERVED_IDS, true)
                ? $raw['id'] : $this->freeId($type.'-'.Str::lower(Str::random(6)), $usedIds);
            $usedIds[$id] = true;

            $rawSettings = is_array($raw['settings'] ?? null) ? $raw['settings'] : [];
            $values = [];
            foreach ($def['fields'] as $key => $field) {
                if (! SectionBlocks::isDisplay($field)) {
                    $values[$key] = $this->coerce($field, $rawSettings[$key] ?? null, $mediaIds);
                }
            }

            $sections[] = ['id' => $id, 'type' => $type, 'enabled' => (bool) ($raw['enabled'] ?? true), 'settings' => $values,
                'blocks' => $this->sanitizeBlocks($def, $raw, $rawSettings, $mediaIds)];
        }

        // A template's own content (product info, the product grid, the bag) is always there and shown
        $fixed = $schema['templates'][$place]['fixed'] ?? null;
        if ($fixed) {
            $at = array_search($fixed, array_column($sections, 'type'), true);
            if ($at === false) {
                $def = $schema['sections'][$fixed];
                $id = $this->freeId("$place-$fixed", $usedIds);
                array_unshift($sections, ['id' => $id, 'type' => $fixed, 'enabled' => true,
                    'settings' => SectionBlocks::fieldDefaults($def['fields']), 'blocks' => SectionBlocks::defaults($def)]);
            } else {
                $sections[$at]['enabled'] = true;
            }
        }

        return $sections;
    }

    /**
     * A section's blocks: cleaned when it has a "blocks" list; built from its numbered fields when it was
     * saved before blocks existed (old defaults of this theme for anything missing).
     */
    private function sanitizeBlocks(array $def, array $raw, array $rawSettings, ?array $mediaIds): array
    {
        if (empty($def['blocks'])) {
            return [];
        }
        $coerce = fn (array $f, mixed $v) => $this->coerce($f, $v, $mediaIds);
        $blocks = is_array($raw['blocks'] ?? null) ? $raw['blocks'] : SectionBlocks::migrate($def, $rawSettings, $coerce);

        return SectionBlocks::sanitize($def, $blocks, $coerce);
    }

    private function freeId(string $id, array &$usedIds): string
    {
        $id = substr($id, 0, 33);
        while (isset($usedIds[$id])) {
            $id = substr($id, 0, 33).'-'.Str::lower(Str::random(4));
        }
        $usedIds[$id] = true;

        return $id;
    }

    /**
     * The config to render for a store: the live theme's published config (or a theme's draft when
     * previewing), else template defaults. $ref = a template key or "r{id}" for one library theme.
     */
    public function resolve(Store $store, bool $preview = false, ?string $ref = null, ?array $proposal = null): ThemeContext
    {
        // Previewing an industry template ("p-{key}") on this store's products, before it's added to the library
        if ($preview && $ref !== null && ($preset = self::presetRef($ref)) !== null) {
            $config = app(ThemePresets::class)->config($preset);

            [$urls, $meta] = ThemeStock::media($config);   // the template's own pictures, from the platform's library

            return new ThemeContext($store, $config, $urls, true, ThemePresets::theme($preset), [], $meta);   // already sanitized (blocks present)
        }

        $row = $ref !== null ? $this->rowForRef($store, $ref) : null;
        if (! $row && ($ref === null || ! config("themes.$ref"))) {
            $row = $this->liveRow($store);
        }
        $theme = $row?->theme && config("themes.{$row->theme}") ? $row->theme
            : ($ref && config("themes.$ref") ? $ref : $this->activeTheme($store));

        $raw = $preview ? ($row?->draft ?? $row?->published) : $row?->published;
        $config = $raw ? $this->sanitize($theme, $raw, checkMedia: false) : $this->defaults($theme);

        // Inside a market: its own design on top (draft while previewing)
        $localized = [];
        $market = app(\App\Markets\MarketContext::class)->activeFor($store->id) ? app(\App\Markets\MarketContext::class)->market() : null;
        if ($proposal && $row && $proposal['row_id'] === $row->id && $proposal['market_id'] === $market?->id) {
            // Previewing an AI proposal: its complete config (already including the market's changes)
            $config = $this->sanitize($theme, $proposal['config'], checkMedia: false);
            $localized = MarketThemes::localizedKeys($proposal['layer'] ?? null);
        } elseif (! $market && ! $preview && $row && $row->theme === $theme && ($variant = app(DesignExperiments::class)->variantFor($row, null)) !== null) {
            // A/B test of the main site's design: visitors in arm B see the tested config
            $config = $this->sanitize($theme, $variant, checkMedia: false);
        } elseif ($market && $row && $row->theme === $theme) {
            $mt = app(MarketThemes::class);
            $m = $mt->row($row, $market);
            $layer = $m ? ($preview ? ($m->draft ?? $m->published) : $m->published) : null;
            // A/B test of this market's design: visitors in arm B see the tested layer
            if (! $preview && ($variant = app(DesignExperiments::class)->variantFor($row, $market)) !== null) {
                $layer = $variant;
            }
            if ($layer) {
                $config = $this->sanitize($theme, $mt->apply($config, $layer), checkMedia: false);
                $localized = MarketThemes::localizedKeys($layer);
            }
        }

        $media = StoreMedia::withoutGlobalScope('store')
            ->where('store_id', $store->id)
            ->whereIn('id', $this->collectImageIds($config, $theme))
            ->get();
        $urls = $media->mapWithKeys(fn ($m) => [$m->id => $m->url()])->all();
        $meta = $media->mapWithKeys(fn ($m) => [$m->id => [(string) $m->alt, $m->focal_x ?? 50, $m->focal_y ?? 50, $m->focal_mobile_x, $m->focal_mobile_y]])->all();

        return new ThemeContext($store, $config, $urls, $preview, $theme, $localized, $meta);
    }

    public function activeTheme(Store $store): string
    {
        if ($store->theme_id && ($row = $this->liveRow($store)) && config("themes.{$row->theme}")) {
            return $row->theme;
        }

        return $store->theme && config("themes.{$store->theme}") ? $store->theme : config('lumee.default_theme');
    }

    /** The library theme that is live: stores.theme_id, else (older stores) the first row of the live template. */
    public function liveRow(Store $store): ?StoreTheme
    {
        $q = fn () => StoreTheme::withoutGlobalScope('store')->where('store_id', $store->id);
        if ($store->theme_id && ($row = $q()->whereKey($store->theme_id)->first())) {
            return $row;
        }
        $key = $store->theme && config("themes.{$store->theme}") ? $store->theme : config('lumee.default_theme');

        return $q()->where('theme', $key)->orderBy('id')->first();
    }

    /** The live theme row, created if missing and pinned in stores.theme_id (call before adding library rows). */
    public function ensureLive(Store $store): StoreTheme
    {
        $row = $this->liveRow($store) ?? StoreTheme::withoutGlobalScope('store')->create([
            'store_id' => $store->id, 'theme' => $this->activeTheme($store), 'source' => 'template',
        ]);
        if ($store->theme_id !== $row->id) {
            $store->forceFill(['theme_id' => $row->id])->save();
        }

        return $row;
    }

    /** "r12" → that library theme of this store; a template key → its live row or first row. */
    public function rowForRef(Store $store, string $ref): ?StoreTheme
    {
        $q = StoreTheme::withoutGlobalScope('store')->where('store_id', $store->id);
        if (preg_match('/^r(\d+)$/', $ref, $m)) {
            return $q->whereKey((int) $m[1])->first();
        }
        if (! config("themes.$ref")) {
            return null;
        }
        $live = $this->liveRow($store);

        return $live && $live->theme === $ref ? $live : $q->where('theme', $ref)->orderBy('id')->first();
    }

    /** Publish a theme's draft and make it the live theme. */
    public function publish(Store $store, StoreTheme $row, ?int $userId = null): void
    {
        $row->published = $row->draft ?? $this->defaults($row->theme);
        $row->draft ??= $row->published;
        $row->published_at = now();
        $row->save();
        app(MarketThemes::class)->snapshot($row, null, $row->published, 'publish', $userId);

        $store->forceFill(['theme' => $row->theme, 'theme_id' => $row->id])->save();
    }

    /** Themes merchants can choose from, with a few colors for the picker. */
    public function catalog(): array
    {
        return collect(config('themes'))->map(fn ($t, $key) => [
            'key' => $key,
            'name' => $t['name'],
            'description' => $t['description'],
            'swatches' => [
                $t['settings']['colors']['fields']['primary']['default'],
                $t['settings']['colors']['fields']['background']['default'],
                $t['settings']['colors']['fields']['text']['default'],
                $t['settings']['colors']['fields']['accent']['default'],
            ],
        ])->values()->all();
    }

    // ── Preview tokens ────────────────────────────────────────────────────────
    // Lets the admin editor iframe show the unpublished draft. Read-only and short-lived.

    /** Token format: {storeId}.{ref}.{expires}.{signature}; ref = template key or "r{id}", signed too. */
    public function previewToken(Store $store, ?string $theme = null, int $ttlSeconds = 7200): string
    {
        $theme ??= $this->activeTheme($store);
        $exp = time() + $ttlSeconds;

        return "{$store->id}.{$theme}.{$exp}.".$this->sign($store->id, $theme, $exp);
    }

    /** @return string|null the theme ref to preview, or null when the token is invalid/expired/for another store */
    public function verifyPreviewToken(Store $store, ?string $token): ?string
    {
        if (! $token || substr_count($token, '.') !== 3) {
            return null;
        }
        [$id, $theme, $exp, $sig] = explode('.', $token);

        $valid = (int) $id === $store->id
            && (int) $exp >= time()
            && (config("themes.$theme") !== null || self::presetRef($theme) !== null
                || (preg_match('/^r\d+$/', $theme) && $this->rowForRef($store, $theme)))
            && hash_equals($this->sign((int) $id, $theme, (int) $exp), $sig);

        return $valid ? $theme : null;
    }

    /** "p-{key}" → the industry template key, when it exists. */
    public static function presetRef(string $ref): ?string
    {
        return preg_match('/^p-([a-z0-9_]+)$/', $ref, $m) && ThemePresets::exists($m[1]) ? $m[1] : null;
    }

    private function sign(int $storeId, string $theme, int $exp): string
    {
        return hash_hmac('sha256', "theme-preview|$storeId|$theme|$exp", (string) config('app.key'));
    }

    // ── Internals ─────────────────────────────────────────────────────────────

    private function fieldDefaults(array $groups): array
    {
        $out = [];
        foreach ($groups as $group => $def) {
            foreach ($def['fields'] as $key => $field) {
                if (! SectionBlocks::isDisplay($field)) {
                    $out[$group][$key] = $field['default'] ?? null;
                }
            }
        }

        return $out;
    }

    private function coerce(array $field, mixed $value, ?array $mediaIds): mixed
    {
        $default = $field['default'] ?? null;

        switch ($field['type']) {
            case 'text':
            case 'textarea':
                if (! is_string($value)) {
                    return $default ?? '';
                }
                // Strip control chars (keep newlines for textarea); output is always HTML-escaped on render
                $value = preg_replace($field['type'] === 'textarea' ? '/[^\P{C}\n]/u' : '/\p{C}/u', '', $value) ?? '';

                return Str::limit(trim($value), $field['max'] ?? ($field['type'] === 'textarea' ? 2000 : 255), '');

            case 'url':
                if (! is_string($value) || ($value = trim($value)) === '') {
                    return $default ?? '';
                }
                // Only relative paths, anchors and http(s) — never javascript:, data:, etc.
                $ok = preg_match('~^(/(?!/)|#|https?://)~i', $value) === 1 && ! preg_match('/[\s<>"\']/', $value);

                return $ok ? Str::limit($value, 500, '') : ($default ?? '');

            case 'color':
                return \App\Support\Color::isHex($value) ? strtoupper($value) : $default;

            case 'select':
                return is_scalar($value) && array_key_exists((string) $value, $field['options']) ? (string) $value : $default;

            case 'range':
                if (! is_numeric($value)) {
                    return $default;
                }

                return max($field['min'], min($field['max'], (int) $value));

            case 'checkbox':
                return $value === null ? (bool) $default : filter_var($value, FILTER_VALIDATE_BOOLEAN);

            case 'image':
                if (! is_numeric($value)) {
                    return null;
                }
                $id = (int) $value;

                return $mediaIds === null || in_array($id, $mediaIds, true) ? $id : null;

            case 'collection':
                if (! is_numeric($value)) {
                    return null;
                }
                $id = (int) $value;

                return $this->collectionIds === null || in_array($id, $this->collectionIds, true) ? $id : null;

            case 'line':
                if (! is_numeric($value)) {
                    return null;
                }
                $id = (int) $value;

                return $this->lineIds === null || in_array($id, $this->lineIds, true) ? $id : null;

            case 'product':
                if (! is_numeric($value)) {
                    return null;
                }
                $id = (int) $value;

                return $this->productIds === null || in_array($id, $this->productIds, true) ? $id : null;

            case 'richtext':
                return is_string($value) ? \App\Support\SafeHtml::limit($value, $field['max'] ?? 4000) : ($default ?? '');

            case 'html':
                return is_string($value) ? \App\Support\SafeHtml::limit($value, $field['max'] ?? 20000, true) : ($default ?? '');

            case 'css':
                return is_string($value) ? CustomCss::clean($value, $field['max'] ?? 5000) : ($default ?? '');

            case 'header':
            case 'paragraph':
                return null;

            case 'datetime':
                // "2026-11-28T23:59" (store time zone); anything else → not set
                return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $value) && strtotime($value) !== false ? $value : null;
        }

        return $default;
    }

    /** Product ids referenced by "product" fields (point1_product, a hotspot block's product, featured_product) that belong to the current store. */
    private function existingProductIds(array $input): array
    {
        $ids = [];
        array_walk_recursive($input, function ($v, $k) use (&$ids) {
            if (is_numeric($v) && is_string($k) && ($k === 'product' || str_ends_with($k, '_product'))) {
                $ids[] = (int) $v;
            }
        });

        return $ids ? \App\Models\Product::whereIn('id', array_unique($ids))->pluck('id')->all() : [];
    }

    /** Media ids referenced in raw input that actually belong to the current store. */
    private function existingMediaIds(array $input): array
    {
        $ids = [];
        array_walk_recursive($input, function ($v, $k) use (&$ids) {
            if (is_numeric($v) && is_string($k)) {
                $ids[] = (int) $v;
            }
        });

        // StoreMedia is store-scoped, so ids from other stores are simply not found
        return $ids ? StoreMedia::whereIn('id', array_unique($ids))->pluck('id')->all() : [];
    }

    /** Media ids a config shows: image fields of the settings, sections, their blocks and the regions (by field type). */
    public function collectImageIds(array $config, ?string $theme = null): array
    {
        $schema = $theme !== null && config("themes.$theme") ? $this->schema($theme) : null;
        $ids = [];
        $isImage = fn (?array $f, string $k) => $f !== null ? $f['type'] === 'image' : (str_contains($k, 'image') || str_starts_with($k, 'logo'));
        foreach ((array) ($config['settings'] ?? []) as $g => $group) {
            foreach ((array) $group as $k => $v) {
                if (is_int($v) && $isImage($schema ? ($schema['settings'][$g]['fields'][$k] ?? ['type' => '']) : null, (string) $k)) {
                    $ids[] = $v;
                }
            }
        }
        $blocks = function (array $list, ?array $defs) use (&$ids, $isImage) {
            foreach ($list as $b) {
                foreach ((array) ($b['settings'] ?? []) as $k => $v) {
                    if (is_int($v) && $isImage($defs ? ($defs[$b['type'] ?? '']['fields'][$k] ?? ['type' => '']) : null, (string) $k)) {
                        $ids[] = $v;
                    }
                }
            }
        };
        foreach (self::allSections($config) as $s) {
            $def = $schema['sections'][$s['type'] ?? ''] ?? null;
            $blocks([$s], $schema ? [$s['type'] ?? '' => $def ?? ['fields' => []]] : null);
            $blocks((array) ($s['blocks'] ?? []), $schema ? ($def['blocks'] ?? []) : null);
        }
        foreach ((array) ($config['regions'] ?? []) as $name => $region) {
            $blocks((array) ($region['blocks'] ?? []), $schema ? ($schema['regions'][$name]['blocks'] ?? []) : null);
        }

        return array_values(array_unique($ids));
    }

    /** Every block of every section and region: [[section id or region name, block], …]. */
    public static function allBlocks(array $config): array
    {
        $out = [];
        foreach (self::allSections($config) as $s) {
            foreach ((array) ($s['blocks'] ?? []) as $b) {
                $out[] = [$s['id'] ?? null, $b];
            }
        }
        foreach ((array) ($config['regions'] ?? []) as $name => $region) {
            foreach ((array) ($region['blocks'] ?? []) as $b) {
                $out[] = [$name, $b];
            }
        }

        return $out;
    }

    /** Every block in a config: home, page templates and landing pages. */
    public static function allSections(array $config): array
    {
        $all = $config['sections'] ?? [];
        foreach ((array) ($config['templates'] ?? []) as $list) {
            $all = [...$all, ...(array) $list];
        }
        foreach ((array) ($config['pages'] ?? []) as $list) {
            $all = [...$all, ...(array) $list];
        }

        return $all;
    }
}
