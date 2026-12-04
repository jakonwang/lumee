<?php

namespace App\Themes;

use App\Models\Store;
use App\Support\Color;
use Illuminate\Support\Arr;

/** Everything a theme template needs: settings, sections, image URLs, derived CSS. */
class ThemeContext
{
    public function __construct(
        public readonly Store $store,
        public readonly array $config,
        private readonly array $media,
        public readonly bool $preview,
        public readonly string $theme = 'aurora',
        /** Values that came from the current market's own design (already in its language). @var array<string, true> */
        private readonly array $localized = [],
        /** Alt text and focal points of the images: id => [alt, focal x, focal y, mobile focal x|null, mobile focal y|null] (0–100). */
        private readonly array $mediaMeta = [],
    ) {}

    /**
     * Blade view name for a template, looked up in this theme first, then its parent
     * theme(s) (schema "extends"). Lets a theme override only what it changes.
     */
    public function view(string $template): string
    {
        $theme = $this->theme;
        $seen = [];
        while ($theme && ! isset($seen[$theme])) {
            $seen[$theme] = true;
            if (\Illuminate\Support\Facades\View::exists("themes.$theme.$template")) {
                return "themes.$theme.$template";
            }
            $theme = config("themes.$theme.extends");
        }

        return "themes.{$this->theme}.$template";   // let Blade report the missing view
    }

    public function setting(string $path, mixed $default = null): mixed
    {
        $value = Arr::get($this->config['settings'], $path, $default);
        if (isset($this->localized["settings.$path"])) {
            return $value;   // the market's own text, already in its language
        }

        // Text settings (announcement, footer tagline, perks…) in the shopper's language when translated
        return is_string($value) && $value !== ''
            ? app(\App\I18n\Localization::class)->pick('theme', $this->store->id, "settings.{$path}", $value)
            : $value;
    }

    /** Home page blocks. @return array<int, array{id:string,type:string,enabled:bool,settings:array}> */
    public function sections(): array
    {
        // A market's own home page is written in its language
        return $this->prepare($this->config['sections'], isset($this->localized['sections.*']));
    }

    /**
     * Blocks of the product / collection / cart page. $variant = the product's / collection's alternate template
     * ("gift" → templates["product.gift"]); one the theme doesn't have falls back to the base template. In the
     * editor preview "?_template=" picks it instead: "default" = the base template, a suffix = that variant.
     */
    public function templateSections(string $template, ?string $variant = null): array
    {
        if ($this->preview) {
            $q = request()->query('_template');
            if ($q === 'default') {
                $variant = null;
            } elseif (is_string($q) && preg_match(ThemeService::VARIANT_SUFFIX, $q)) {
                $variant = $q;
            }
        }
        $templates = (array) ($this->config['templates'] ?? []);
        $key = $variant !== null && $variant !== '' ? "$template.$variant" : null;
        $list = ($key !== null && ThemeService::variantKey($key) !== null && is_array($templates[$key] ?? null) ? $templates[$key] : null)
            ?? $templates[$template]
            ?? rescue(fn () => app(ThemeService::class)->templateDefaults($this->theme)[$template] ?? [], [], false);   // saved before this template existed

        return $this->prepare((array) $list, false);
    }

    /**
     * Marks an element whose whole text is a plain text field for editing in the editor preview:
     * ' data-lumee-edit="field"' (and ' data-lumee-multiline' for a textarea), printed inside the opening tag.
     * '' for shoppers, so the storefront's HTML doesn't change.
     */
    public function editable(string $field, bool $multiline = false): string
    {
        if (! $this->preview || ! preg_match('/^[a-z0-9_]{1,40}$/', $field)) {
            return '';
        }

        return ' data-lumee-edit="'.$field.'"'.($multiline ? ' data-lumee-multiline' : '');
    }

    /** Blocks of a campaign landing page (null = the theme has none for it yet). */
    public function pageSections(int $pageId): ?array
    {
        $pages = (array) ($this->config['pages'] ?? []);

        return isset($pages[(string) $pageId]) ? $this->prepare((array) $pages[(string) $pageId], false) : null;
    }

    /**
     * Shown sections with their shown blocks, texts in the shopper's language. Block texts are translated as
     * "sections.{section}.blocks.{block}.{field}"; a block made from numbered fields also finds the translation
     * saved for its old field ("sections.{section}.slide2_heading"). Translated rich text is cleaned again.
     */
    private function prepare(array $list, bool $ownLanguage): array
    {
        // In the editor preview, hidden sections are still skipped — what you see is what gets published
        $l10n = app(\App\I18n\Localization::class);
        $sections = array_values(array_filter($list, fn ($s) => $s['enabled']));
        // Fields a market overrides are already in its language
        $translate = $l10n->translating() && ! $ownLanguage;

        return array_map(function ($s) use ($l10n, $translate) {
            $s['blocks'] = array_values(array_filter((array) ($s['blocks'] ?? []), fn ($b) => (bool) ($b['enabled'] ?? true)));
            if (! $translate) {
                return $s;
            }
            $def = $this->sectionDef((string) $s['type']);
            foreach ($s['settings'] as $key => $value) {
                $type = $def['fields'][$key]['type'] ?? null;
                if (is_string($value) && $value !== '' && $key !== 'custom_css' && $type !== 'css' && ! isset($this->localized["sections.{$s['id']}.$key"])) {
                    $s['settings'][$key] = self::cleanTranslated($type, $l10n->pick('theme', $this->store->id, "sections.{$s['id']}.{$key}", $value), $value);
                }
            }
            if (isset($this->localized["sections.{$s['id']}.blocks"])) {
                return $s;   // the market wrote these blocks itself
            }
            foreach ($s['blocks'] as $i => $b) {
                $fields = $def['blocks'][$b['type']]['fields'] ?? [];
                foreach ((array) $b['settings'] as $key => $value) {
                    $type = $fields[$key]['type'] ?? null;
                    if (! is_string($value) || $value === '' || ! in_array($type, self::TEXT_TYPES, true)) {
                        continue;
                    }
                    $legacy = SectionBlocks::legacyKey($def, (string) $b['id'], (string) $key);
                    if ($legacy !== null && isset($this->localized["sections.{$s['id']}.$legacy"])) {
                        continue;
                    }
                    $t = $l10n->get('theme', $this->store->id, "sections.{$s['id']}.blocks.{$b['id']}.$key")
                        ?? ($legacy !== null ? $l10n->get('theme', $this->store->id, "sections.{$s['id']}.$legacy") : null);
                    if ($t !== null) {
                        $s['blocks'][$i]['settings'][$key] = self::cleanTranslated($type, $t, $value);
                    }
                }
            }

            return $s;
        }, $sections);
    }

    /** Field types whose text is translated. */
    private const TEXT_TYPES = ['text', 'textarea', 'richtext', 'html'];

    /** A translation of rich text / HTML is cleaned like the original. */
    private static function cleanTranslated(?string $type, mixed $value, mixed $original): mixed
    {
        if (! is_string($value) || $value === $original) {
            return $value;
        }

        return match ($type) {
            'richtext' => \App\Support\SafeHtml::richText($value),
            'html' => \App\Support\SafeHtml::customHtml($value),
            default => $value,
        };
    }

    /** The theme's definition of a section type (config, without the fields every section gets). */
    private function sectionDef(string $type): array
    {
        return (array) config("themes.{$this->theme}.sections.$type", []);
    }

    /**
     * Shown blocks of the header or footer region, texts in the shopper's language
     * ("regions.{name}.blocks.{block}.{field}"; not when the market wrote them itself).
     */
    public function region(string $name): array
    {
        $blocks = array_values(array_filter((array) ($this->config['regions'][$name]['blocks'] ?? []), fn ($b) => (bool) ($b['enabled'] ?? true)));
        $l10n = app(\App\I18n\Localization::class);
        if (! $l10n->translating() || isset($this->localized["regions.$name"])) {
            return $blocks;
        }
        $defs = (array) config("themes.{$this->theme}.regions.$name.blocks", []);
        foreach ($blocks as $i => $b) {
            foreach ((array) $b['settings'] as $key => $value) {
                $type = $defs[$b['type']]['fields'][$key]['type'] ?? null;
                if (is_string($value) && $value !== '' && in_array($type, self::TEXT_TYPES, true)) {
                    $t = $l10n->get('theme', $this->store->id, "regions.$name.blocks.{$b['id']}.$key");
                    if ($t !== null) {
                        $blocks[$i]['settings'][$key] = self::cleanTranslated($type, $t, $value);
                    }
                }
            }
        }

        return $blocks;
    }

    /** The image's alt text (Media library), else $fallback. */
    public function imageAlt(?int $id, string $fallback = ''): string
    {
        $alt = $id ? trim((string) ($this->mediaMeta[$id][0] ?? '')) : '';

        return $alt !== '' ? $alt : $fallback;
    }

    /** "x% y%" of the image's focal point (phones: its own when set), null when centred or unknown. */
    public function imagePosition(?int $id, bool $mobile = false): ?string
    {
        $m = $id ? ($this->mediaMeta[$id] ?? null) : null;
        if (! $m) {
            return null;
        }
        $x = self::pct($m[1] ?? 50);
        $y = self::pct($m[2] ?? 50);
        if ($mobile && ($m[3] ?? null) !== null && ($m[4] ?? null) !== null) {
            [$x, $y] = [self::pct($m[3]), self::pct($m[4])];
        }

        return $x === 50 && $y === 50 ? null : "$x% $y%";
    }

    /**
     * Declarations for an <img> style attribute: the focal point, and on phones its own one
     * ("--focal-m", applied by the layout's CSS). '' when there's nothing to set. Only numbers 0–100.
     */
    public function focalStyle(?int $id): string
    {
        $m = $id ? ($this->mediaMeta[$id] ?? null) : null;
        if (! $m) {
            return '';
        }
        $out = [];
        $desktop = $this->imagePosition($id);
        if ($desktop !== null) {
            $out[] = "object-position:$desktop";
        }
        if (($m[3] ?? null) !== null && ($m[4] ?? null) !== null) {
            $mobile = self::pct($m[3]).'% '.self::pct($m[4]).'%';
            if ($mobile !== ($desktop ?? '50% 50%')) {
                $out[] = "--focal-m:$mobile";
            }
        }

        return implode(';', $out);
    }

    private static function pct(mixed $v): int
    {
        return max(0, min(100, (int) $v));
    }

    /** The theme-wide custom CSS (settings.custom.css), cleaned: safe to print inside <style>. */
    public function customCss(): string
    {
        $css = $this->raw('custom.css');

        return is_string($css) && trim($css) !== '' ? CustomCss::normalize($css) : '';
    }

    /** A section's own CSS, limited to that section ([data-section-id="…"]); safe inside <style>. '' when none. */
    public function sectionCss(array $section): string
    {
        $css = $section['settings']['custom_css'] ?? '';
        $id = (string) ($section['id'] ?? '');
        if (! is_string($css) || trim($css) === '' || ! preg_match('/^[a-z0-9_-]{1,40}$/', $id)) {
            return '';
        }

        return CustomCss::scope($css, '[data-section-id="'.$id.'"]');
    }

    public function image(?int $id): ?string
    {
        return $id ? ($this->media[$id] ?? null) : null;
    }

    /** Image shown for products/collections without a photo (per theme, see config/themes.php). */
    public function placeholderUrl(): string
    {
        return config("themes.{$this->theme}.placeholder", '/brand/placeholder.svg');
    }

    public function logoUrl(): ?string
    {
        return $this->image($this->setting('header.logo'));
    }

    /** @return string[] */
    public function perks(): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", (string) $this->setting('product.perks')))));
    }

    /** CSS custom properties derived from the merchant's colors and fonts (all values validated). */
    public function cssVariables(): string
    {
        $p = $this->setting('colors.primary');
        $bg = $this->setting('colors.background');
        $text = $this->setting('colors.text');
        $accent = $this->setting('colors.accent');
        $white = '#FFFFFF';
        $black = '#000000';

        $vars = [
            '--rose-gold-700' => Color::mix($p, $black, 0.22),
            '--rose-gold-600' => Color::mix($p, $black, 0.1),
            '--rose-gold-500' => $p,
            '--rose-gold-300' => Color::mix($p, $white, 0.5),
            '--rose-gold-100' => Color::mix($p, $white, 0.8),
            '--rose-gold-50' => Color::mix($p, $white, 0.9),
            '--ivory' => $bg,
            '--surface-muted' => Color::mix($bg, $p, 0.07),
            '--border' => Color::mix($bg, $p, 0.2),
            '--ink' => $text,
            '--ink-muted' => Color::readable(Color::mix($text, $bg, 0.42), $bg, 4.6),   // secondary text, still readable
            '--gem-blush' => $accent,
            '--gradient-metal' => 'linear-gradient(180deg, '.Color::mix($p, $white, 0.15).' 0%, '.Color::mix($p, $black, 0.06).' 100%)',
            '--on-primary' => Color::luminance($p) > 0.45 ? $text : '#FFFFFF',
            '--on-accent' => Color::luminance($accent) > 0.45 ? Color::mix($accent, $black, 0.6) : '#FFFFFF',
            // Latin letters from the theme's fonts; other scripts (Arabic, Japanese…) from the script font
            '--font-display' => "'".$this->setting('typography.heading_font')."', ".(($sf = self::scriptFont()) ? "'$sf', " : '')."'Noto Serif SC', serif",
            '--font-body' => "'".$this->setting('typography.body_font')."', ".($sf ? "'$sf', " : '')."-apple-system, 'PingFang SC', 'Microsoft YaHei', sans-serif",
        ];
        // Type scale, page width and block spacing (design system). Every value comes from a fixed list.
        $t = fn (string $k) => (string) $this->raw("typography.$k");
        $vars['--heading-scale'] = ['90' => '.9', '115' => '1.15', '130' => '1.3'][$t('heading_scale')] ?? '1';
        if (in_array($t('heading_weight'), ['300', '400', '500', '600'], true)) {
            $vars['--heading-weight'] = $t('heading_weight');
        }
        $vars['--heading-case'] = $t('heading_case') === 'uppercase' ? 'uppercase' : 'none';
        $vars['--label-tracking'] = ['wide' => '.38em', 'wider' => '.48em'][$t('label_tracking')] ?? 'var(--tracking-wide)';
        if (in_array($t('body_size'), ['14', '15', '16'], true)) {
            $vars['--body-size'] = $t('body_size').'px';
        }
        $vars['--page-width'] = ['1440' => '1440px', 'full' => '100%'][(string) $this->raw('style.page_width')] ?? '1200px';
        $vars += self::SECTION_PADS;
        $vars = self::withNeutralNames($vars);

        return implode(' ', array_map(fn ($k, $v) => "$k: $v;", array_keys($vars), $vars));
    }

    /**
     * Neutral variable names (phase 3) next to the old jewellery-flavoured ones, with the same literal values
     * (not var() aliases: custom properties inherit computed values, so an alias would stop following a scheme).
     * New CSS uses the neutral names; existing CSS keeps the old ones.
     */
    public const NEUTRAL_VARS = [
        '--color-bg' => '--ivory', '--color-text' => '--ink', '--color-text-muted' => '--ink-muted',
        '--color-primary' => '--rose-gold-500', '--color-primary-dark' => '--rose-gold-700', '--color-primary-light' => '--rose-gold-100',
        '--color-accent' => '--gem-blush', '--color-surface-muted' => '--surface-muted', '--color-border' => '--border',
        '--color-on-primary' => '--on-primary', '--color-on-accent' => '--on-accent', '--font-heading' => '--font-display',
    ];

    /** $vars plus the neutral name of every old one it sets (same value). */
    private static function withNeutralNames(array $vars): array
    {
        foreach (self::NEUTRAL_VARS as $new => $old) {
            if (array_key_exists($old, $vars)) {
                $vars[$new] = $vars[$old];
            }
        }

        return $vars;
    }

    /** Block spacing steps (block settings "padding_top" / "padding_bottom"); smaller on phones (styleCss). */
    public const SECTION_PADS = ['--section-pad-s' => '32px', '--section-pad-m' => '56px', '--section-pad-l' => '88px', '--section-pad-xl' => '128px'];

    private const SECTION_PADS_MOBILE = ['--section-pad-s' => '24px', '--section-pad-m' => '40px', '--section-pad-l' => '56px', '--section-pad-xl' => '80px'];

    /** A setting as saved (never a translation): for colours and fixed-list values written into CSS. */
    private function raw(string $path): mixed
    {
        return Arr::get($this->config['settings'], $path);
    }

    /** Fonts for scripts the theme's (Latin) fonts don't cover, by language. */
    public const SCRIPT_FONTS = [
        'ar' => 'Noto Sans Arabic', 'he' => 'Noto Sans Hebrew', 'fa' => 'Noto Sans Arabic', 'ur' => 'Noto Nastaliq Urdu',
        'ja' => 'Noto Sans JP', 'ko' => 'Noto Sans KR', 'zh' => 'Noto Sans SC', 'th' => 'Noto Sans Thai', 'vi' => null,
    ];

    /** The script font for the shopper's language, if it needs one. */
    public static function scriptFont(): ?string
    {
        return self::SCRIPT_FONTS[strtolower(substr(app()->getLocale(), 0, 2))] ?? null;
    }

    /**
     * CSS for the "style" settings (corners, buttons, cards, image ratio, spacing), printed after the
     * theme's own styles so it wins. Every value comes from a select field, so it's from a fixed list.
     */
    public function styleCss(): string
    {
        $s = fn (string $k) => (string) $this->setting("style.$k");
        $css = [];
        if (($r = $s('radius')) !== '' && $r !== 'theme') {
            $css[] = ":root { --radius-card: {$r}px; }";
        }
        $css[] = match ($s('buttons')) {
            'square' => '.btn { border-radius: 0; }',
            'rounded' => '.btn { border-radius: 8px; }',
            'pill' => '.btn { border-radius: 999px; }',
            default => '',
        };
        $css[] = match ($s('cards')) {
            'plain' => '.card .img { border: 0; box-shadow: none; }',
            'bordered' => '.card { border: 1px solid var(--border); border-radius: var(--radius-card); padding: 10px; background: var(--surface); } .card .img { border: 0; }',
            'shadow' => '.card { border-radius: var(--radius-card); padding: 10px; background: var(--surface); box-shadow: 0 6px 22px rgba(0,0,0,.07); } .card .img { border: 0; }',
            default => '',
        };
        if (($ratio = $s('image_ratio')) !== '' && $ratio !== '4/5') {
            $css[] = '.card .img { aspect-ratio: '.str_replace('/', ' / ', $ratio).'; }';
        }
        $css[] = match ($s('density')) {
            'compact' => ':root { --section-space: 36px; } .section { padding-block: 36px; } @media (max-width: 720px) { .section { padding-block: 28px; } }',
            'airy' => ':root { --section-space: 104px; } .section { padding-block: 104px; } @media (max-width: 720px) { .section { padding-block: 64px; } }',
            default => '',
        };

        $css[] = $this->designCss();

        return implode("\n", array_filter($css));
    }

    /**
     * Design system: type scale, page width, button look and the per-block colour schemes, spacing and width
     * (classes on the block wrapper, partials/blocks.blade.php). With every setting at its default nothing
     * here changes how a page looks. Colours are validated hex values, everything else comes from a fixed list.
     */
    private function designCss(): string
    {
        $t = fn (string $k) => (string) $this->raw("typography.$k");
        $headings = ':is(.display, .section-head h2, .hero h1, .hero h2, .ss-copy h2, .coll-head h1, .pdp h1)';
        $css = [];

        // Type
        if ($t('heading_scale') !== '' && $t('heading_scale') !== '100') {
            $css[] = "$headings { zoom: var(--heading-scale); }";
        }
        if (in_array($t('heading_weight'), ['300', '400', '500', '600'], true)) {
            $css[] = "$headings { font-weight: var(--heading-weight); }";
        }
        if ($t('heading_case') === 'uppercase') {
            $css[] = "$headings { text-transform: var(--heading-case); letter-spacing: .06em; }";
        }
        if (in_array($t('label_tracking'), ['wide', 'wider'], true)) {
            $css[] = '.eyebrow { letter-spacing: var(--label-tracking); }';
        }
        if (in_array($t('body_size'), ['14', '15', '16'], true)) {
            $css[] = 'body { font-size: var(--body-size); }';
        }

        // Page width (1200 = the layout's own .wrap)
        if (in_array((string) $this->raw('style.page_width'), ['1440', 'full'], true)) {
            $css[] = '.wrap { max-width: var(--page-width); }';
            if ($this->raw('style.page_width') === 'full') {
                $css[] = '.wrap { padding-inline: clamp(16px, 3vw, 48px); }';
            }
        }

        // Buttons: outline, or a quiet underlined text link (solid = the theme's own)
        $onImage = '.hero.has-img .btn, .ss-slide.has-img .btn';   // buttons over a photo stay white
        $css[] = match ((string) $this->raw('style.button_variant')) {
            'outline' => '.btn { background: transparent; color: var(--ink); border: 1px solid currentColor; box-shadow: none; } .btn:hover { background: var(--ink); color: var(--ivory); filter: none; }'
                ." $onImage { background: transparent; color: #fff; border-color: #fff; } :is($onImage):hover { background: #fff; color: #111; }",
            'underline' => '.btn { background: none; color: var(--ink); border: 0; border-bottom: 1px solid currentColor; border-radius: 0; box-shadow: none; padding: 6px 0; min-height: 0; } .btn:hover { background: none; color: var(--ink); opacity: .7; filter: none; }'
                ." $onImage { background: none; color: #fff; } :is($onImage):hover { color: #fff; }",
            default => '',
        };

        // Colour schemes: a block with "scheme-sN" re-colours everything inside it through the theme's variables
        foreach (['s1', 's2', 's3', 's4'] as $n) {
            [$bg, $text, $button, $on] = array_map(fn ($k) => $this->raw("schemes.{$n}_$k"), ['background', 'text', 'button', 'button_text']);
            if (! Color::isHex($bg) || ! Color::isHex($text) || ! Color::isHex($button) || ! Color::isHex($on)) {
                continue;
            }
            $vars = [
                '--ivory' => $bg, '--surface' => $bg, '--ink' => $text,
                '--ink-muted' => Color::readable(Color::mix($text, $bg, 0.35), $bg, 4.6),
                '--surface-muted' => Color::mix($bg, $text, 0.06),
                '--border' => Color::mix($bg, $text, 0.18),
                '--hairline' => Color::mix($bg, $text, 0.14),
                '--rose-gold-500' => $button, '--rose-gold-600' => Color::mix($button, $text, 0.1),
                '--rose-gold-700' => Color::readable($button, $bg, 4.5),   // text in the button colour (links, labels)
                '--rose-gold-300' => Color::mix($button, $bg, 0.5), '--rose-gold-100' => Color::mix($button, $bg, 0.8), '--rose-gold-50' => Color::mix($button, $bg, 0.9),
                '--gradient-metal' => $button, '--on-primary' => $on,
            ];
            $vars = self::withNeutralNames($vars) + ['--color-surface' => $bg];
            $css[] = ".blk.scheme-$n { ".implode(' ', array_map(fn ($k, $v) => "$k: $v;", array_keys($vars), $vars)).' }';
        }
        $css[] = '.blk[class*="scheme-"] > [data-section-id] { background: var(--ivory); color: var(--ink); }';

        // Block spacing and width
        foreach (['0' => '0', 's' => 'var(--section-pad-s)', 'm' => 'var(--section-pad-m)', 'l' => 'var(--section-pad-l)', 'xl' => 'var(--section-pad-xl)'] as $k => $v) {
            $css[] = ".blk.pt-$k > [data-section-id] { padding-top: $v; } .blk.pb-$k > [data-section-id] { padding-bottom: $v; }";
        }
        $css[] = '@media (max-width: 720px) { :root { '.implode(' ', array_map(fn ($k, $v) => "$k: $v;", array_keys(self::SECTION_PADS_MOBILE), self::SECTION_PADS_MOBILE)).' } }';
        $css[] = '.blk.w-full > [data-section-id] .wrap, .blk.w-full > .wrap[data-section-id] { max-width: none; }';

        return implode("\n", array_filter($css));
    }

    public function fontsUrl(): string
    {
        // Google Fonts rejects the whole request if a family lacks a requested weight
        $weights = ['Marcellus' => '400', 'Bebas Neue' => '400', 'Anton' => '400', 'DM Serif Display' => '400', 'Libre Baskerville' => '400;700', 'Lato' => '400;700', 'Noto Nastaliq Urdu' => '400;700',
            'Italiana' => '400', 'Gilda Display' => '400', 'Tenor Sans' => '400'];
        // Families that also have a light (300) weight, asked for when headings are set to light
        $light = ['Cormorant Garamond', 'Fraunces', 'Jost', 'Inter', 'Montserrat', 'Manrope', 'Karla', 'Nunito Sans', 'DM Sans', 'Figtree', 'Hanken Grotesk', 'Lato', 'Noto Sans SC', 'Noto Serif SC'];
        $heading = $this->setting('typography.heading_font');
        $families = array_values(array_unique(array_filter([$heading, $this->setting('typography.body_font'), self::scriptFont()])));
        $q = implode('&', array_map(
            function ($f) use ($weights, $light, $heading) {
                $w = $weights[$f] ?? '400;500;600;700';
                if ($f === $heading && $this->raw('typography.heading_weight') === '300' && in_array($f, $light, true)) {
                    $w = '300;'.$w;
                }

                return 'family='.str_replace(' ', '+', $f).':wght@'.$w;
            },
            $families,
        ));

        return "https://fonts.googleapis.com/css2?$q&display=swap";
    }
}
