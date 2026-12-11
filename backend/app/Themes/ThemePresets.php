<?php

namespace App\Themes;

use App\Models\Store;
use Illuminate\Support\Facades\DB;

/**
 * Industry templates (config/theme_presets.php): ready-made designs on top of the four layouts.
 * A preset becomes a normal theme config (settings + home page), cleaned against its layout's schema,
 * so it previews, installs and edits exactly like any library theme.
 */
class ThemePresets
{
    /** Built configs of this request, by preset key (the catalogue builds every preset for its wireframe). */
    private array $built = [];

    public function __construct(private ThemeService $themes) {}

    public static function exists(string $key): bool
    {
        $p = config("theme_presets.presets.$key");

        return is_array($p) && config('themes.'.($p['theme'] ?? ''));
    }

    /** The layout a preset is built on (aurora, fresh, bold, luxe, maison). */
    public static function theme(string $key): string
    {
        return (string) config("theme_presets.presets.$key.theme");
    }

    /** Complete theme config for a preset: the layout's defaults + the preset's settings and home page, sanitised. */
    public function config(string $key): array
    {
        return $this->built[$key] ??= $this->build($key);
    }

    private function build(string $key): array
    {
        $p = config("theme_presets.presets.$key") ?? throw new \InvalidArgumentException("Unknown preset [$key]");
        $theme = $p['theme'];
        $config = $this->themes->defaults($theme);

        foreach ($p['settings'] ?? [] as $group => $fields) {
            foreach ($fields as $field => $value) {
                if (array_key_exists($group, $config['settings']) && array_key_exists($field, $config['settings'][$group])) {
                    $config['settings'][$group][$field] = $value;
                }
            }
        }

        $schema = $this->themes->schema($theme);
        $sections = [];
        // A block: [type, values] plus optional style — 'scheme' => 's2', 'pad' => 'l', 'width' => 'full'
        foreach ($p['sections'] ?? [] as $i => $block) {
            [$type, $values] = $block;
            if (! isset($schema['sections'][$type])) {
                continue;
            }
            $s = $this->themes->newSection($theme, $type, $type.'-'.($i + 1));
            // Presets may give numbered item fields (slide1_heading, q2…) or "blocks": without "blocks" the section
            // is built from its numbered fields by sanitize() (missing ones = the layout's defaults)
            $s['settings'] = array_replace($s['settings'], array_diff_key($values, ['blocks' => true]));
            if (is_array($values['blocks'] ?? null)) {
                $s['blocks'] = $values['blocks'];
            } else {
                unset($s['blocks']);
            }
            $sections[] = $this->themes->withStyle($s, $block);
        }
        $config['sections'] = $sections ?: $config['sections'];

        $config = $this->themes->sanitize($theme, $config, checkMedia: false);
        if (($p['stock'] ?? true) === false) {
            return $config;
        }

        // Pictures from the platform's library in the empty image fields (ThemeStock: negative ids until installed)
        $industry = is_string($p['stock'] ?? null) ? $p['stock'] : $p['industry'];
        $peers = array_keys(array_filter(config('theme_presets.presets'), fn ($x) => $x['industry'] === $p['industry']));

        return ThemeStock::fill($schema, $config, $industry, (int) array_search($key, $peers, true));
    }

    /** Every preset for the picker, with the bits a card shows. */
    public function catalog(): array
    {
        return collect(config('theme_presets.presets'))
            ->filter(fn ($p, $key) => self::exists($key))
            ->map(function ($p, $key) {
                $s = $p['settings'] ?? [];
                $c = $s['colors'] ?? [];
                $hero = collect($p['sections'] ?? [])->first(fn ($x) => in_array($x[0], ['hero', 'slideshow', 'editorial_hero', 'editorial_slideshow'], true));
                $slide = $hero ? ($hero[1]['blocks'][0]['settings'] ?? []) : [];

                return [
                    'key' => $key,
                    'name' => $p['name'],
                    'industry' => $p['industry'],
                    'description' => $p['description'],
                    'theme' => $p['theme'],
                    'layout' => config("themes.{$p['theme']}.name"),
                    'colors' => [
                        'primary' => $c['primary'] ?? null, 'background' => $c['background'] ?? null,
                        'text' => $c['text'] ?? null, 'accent' => $c['accent'] ?? null,
                    ],
                    'heading_font' => $s['typography']['heading_font'] ?? null,
                    'body_font' => $s['typography']['body_font'] ?? null,
                    'style' => $s['style'] ?? [],
                    'headline' => $hero ? ($hero[1]['heading'] ?? $slide['heading'] ?? $hero[1]['slide1_heading'] ?? '') : '',
                    'eyebrow' => $hero ? ($hero[1]['eyebrow'] ?? $slide['eyebrow'] ?? '') : '',
                    'button' => $hero ? ($hero[1]['button_label'] ?? $slide['button'] ?? $slide['button_label'] ?? $hero[1]['slide1_button'] ?? '') : '',
                    'announcement' => $s['header']['announcement_text'] ?? '',
                    'blocks' => array_map(fn ($x) => $x[0], $p['sections'] ?? []),
                    // The layout's one-click looks (Maison: Champagne / Noir / Sterling), for switching later
                    'theme_styles' => self::themeStyles($p['theme']),
                    // Drawn preview of the design for the template library (ThemeWireframe)
                    'wireframe' => ThemeWireframe::fromConfig($p['theme'], $this->config($key)),
                    // A real screenshot of the design, once made (tools/stock-screens.mjs); the card shows the wireframe without
                    'screenshot' => ThemeStock::screenshot($key),
                    'screenshot_mobile' => ThemeStock::screenshot($key, '-mobile'),
                ];
            })->values()->all();
    }

    /**
     * A layout's styles (config/themes.php "styles", shaped like the style kits): key, name, description
     * and the colours a card shows. Empty for layouts without any.
     *
     * @return list<array{key:string,name:string,description:string,colors:array<string,?string>}>
     */
    public static function themeStyles(string $theme): array
    {
        return collect(config("themes.$theme.styles") ?? [])->map(fn ($st, $key) => [
            'key' => $key,
            'name' => $st['name'],
            'description' => $st['description'],
            'colors' => [
                'primary' => $st['settings']['colors.primary'] ?? null, 'background' => $st['settings']['colors.background'] ?? null,
                'text' => $st['settings']['colors.text'] ?? null, 'accent' => $st['settings']['colors.accent'] ?? null,
            ],
        ])->values()->all();
    }

    /**
     * Presets that suit this store's catalogue, best first: each preset's keywords are matched against
     * product titles, types and tags and collection titles. Empty when nothing matches.
     *
     * @return list<string>
     */
    public function recommend(Store $store, int $limit = 4): array
    {
        $text = mb_strtolower(implode(' ', array_merge(
            DB::table('products')->where('store_id', $store->id)->where('status', 'active')->latest('id')->limit(300)
                ->get(['title', 'product_type', 'tags'])
                ->map(fn ($r) => $r->title.' '.$r->product_type.' '.(is_string($r->tags) ? $r->tags : ''))->all(),
            DB::table('collections')->where('store_id', $store->id)->limit(100)->pluck('title')->all(),
        )));
        if ($text === '') {
            return [];
        }

        $scores = [];
        foreach (config('theme_presets.presets') as $key => $p) {
            $score = 0;
            foreach ($p['keywords'] ?? [] as $word) {
                $word = mb_strtolower($word);
                // Latin words match whole words ("tea" not in "teardrop", plural allowed); Chinese matches anywhere
                $hits = preg_match('/^[\x20-\x7e]+$/', $word)
                    ? preg_match_all('/(?<![a-z0-9])'.preg_quote($word, '/').'(?:s|es)?(?![a-z0-9])/u', $text)
                    : substr_count($text, $word);
                $score += min(20, (int) $hits);
            }
            if ($score > 0 && self::exists($key)) {
                $scores[$key] = $score;
            }
        }
        arsort($scores);

        return array_slice(array_keys($scores), 0, $limit);
    }
}
