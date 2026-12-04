<?php

namespace App\Themes;

use App\Support\Color;

/**
 * A theme's look as data, for the template library's drawn previews (admin ThemeWireframe.vue): page width,
 * corners, colours, colour schemes, heading font and case, header layout and the home page's sections.
 * A pure function of the theme and a (sanitized) config; anything missing falls back to the theme's defaults.
 *
 * @phpstan-type Wireframe array{page_width: string, radius: int, colors: array<string,string>, schemes: array<string, array<string,string>>,
 *   heading_font: string, heading_case: string, header: array{layout: string, announcement: bool},
 *   sections: list<array{type: string, scheme: string, variant: ?string, blocks: int, width: string}>}
 */
final class ThemeWireframe
{
    /** Home sections listed. */
    public const MAX_SECTIONS = 14;

    /** Corner radius (px) of themes whose "radius" setting is "theme". */
    private const THEME_RADIUS = ['luxe' => 0, 'maison' => 0, 'aurora' => 12, 'fresh' => 10, 'bold' => 6];

    public static function fromConfig(string $theme, array $config): array
    {
        $schema = (array) config("themes.$theme", []);
        $get = function (string $group, string $field) use ($schema, $config): mixed {
            $v = $config['settings'][$group][$field] ?? null;

            return $v ?? ($schema['settings'][$group]['fields'][$field]['default'] ?? null);
        };
        $hex = function (mixed $v, string $fallback): string {
            return is_string($v) && Color::isHex($v) ? strtoupper($v) : $fallback;
        };

        $colors = [
            'background' => $hex($get('colors', 'background'), '#FFFFFF'),
            'text' => $hex($get('colors', 'text'), '#111111'),
            'primary' => $hex($get('colors', 'primary'), '#111111'),
            'accent' => $hex($get('colors', 'accent'), '#CCCCCC'),
        ];
        $schemes = [];
        foreach (['s1', 's2', 's3', 's4'] as $n) {
            $bg = $get('schemes', "{$n}_background");
            $text = $get('schemes', "{$n}_text");
            $button = $get('schemes', "{$n}_button");
            $schemes[$n] = Color::isHex($bg) && Color::isHex($text) && Color::isHex($button)
                ? ['background' => strtoupper($bg), 'text' => strtoupper($text), 'button' => strtoupper($button)]
                : ['background' => $colors['background'], 'text' => $colors['text'], 'button' => $colors['primary']];
        }

        $width = (string) $get('style', 'page_width');
        $radius = (string) $get('style', 'radius');
        $layout = (string) ($get('header', 'layout') ?? 'theme');

        $sections = [];
        foreach ((array) ($config['sections'] ?? []) as $s) {
            if (! is_array($s) || ! ($s['enabled'] ?? true) || ! is_string($s['type'] ?? null)) {
                continue;
            }
            $st = (array) ($s['settings'] ?? []);
            $variant = $st['layout'] ?? $st['style'] ?? null;
            $scheme = (string) ($st['color_scheme'] ?? 'default');
            $sections[] = [
                'type' => $s['type'],
                'scheme' => in_array($scheme, ['s1', 's2', 's3', 's4'], true) ? $scheme : 'default',
                'variant' => is_scalar($variant) && (string) $variant !== '' ? (string) $variant : null,
                'blocks' => count(array_filter((array) ($s['blocks'] ?? []), fn ($b) => is_array($b) && ($b['enabled'] ?? true))),
                'width' => ($st['width'] ?? null) === 'full' ? 'full' : 'contained',
            ];
            if (count($sections) >= self::MAX_SECTIONS) {
                break;
            }
        }

        return [
            'page_width' => in_array($width, ['1440', 'full'], true) ? $width : '1200',
            'radius' => ctype_digit($radius) ? max(0, min(20, (int) $radius)) : (self::THEME_RADIUS[$theme] ?? 12),
            'colors' => $colors,
            'schemes' => $schemes,
            'heading_font' => (string) ($get('typography', 'heading_font') ?? ''),
            'heading_case' => $get('typography', 'heading_case') === 'uppercase' ? 'uppercase' : 'none',
            'header' => [
                'layout' => $layout !== '' ? $layout : 'theme',
                'announcement' => (bool) ($get('header', 'announcement_enabled') ?? true) && trim((string) $get('header', 'announcement_text')) !== '',
            ],
            'sections' => $sections,
        ];
    }
}
