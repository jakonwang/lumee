<?php

namespace Tests\Feature;

use App\Themes\ShopifyThemeConverter;
use App\Themes\ThemeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Shopify color_schemes → our colour schemes s1…s4, and each section's scheme (phase 3). */
class ShopifySchemesImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_color_schemes_become_ours_and_sections_keep_theirs(): void
    {
        $settings = json_encode(['current' => ['color_schemes' => [
            'scheme-1' => ['settings' => ['background' => '#FFFFFF', 'text' => '#121212', 'button' => '#121212', 'button_label' => '#FFFFFF']],
            'scheme-2' => ['settings' => ['background' => '#f3f3f3', 'text' => '#121212', 'button' => '#C0392B', 'button_label' => '#fff']],
            'scheme-3' => ['settings' => ['background' => '#242833', 'text' => '#FFFFFF', 'button' => 'not a colour', 'button_label' => '#000000']],
        ]]]);
        $index = json_encode(['sections' => [
            'a' => ['type' => 'rich-text', 'settings' => ['heading' => 'One', 'color_scheme' => 'scheme-1']],
            'b' => ['type' => 'rich-text', 'settings' => ['heading' => 'Two', 'color_scheme' => 'scheme-2']],
            'c' => ['type' => 'rich-text', 'settings' => ['heading' => 'Three', 'color_scheme' => 'scheme-3']],
            'd' => ['type' => 'rich-text', 'settings' => ['heading' => 'Four', 'color_scheme' => 'scheme-9']],
        ], 'order' => ['a', 'b', 'c', 'd']]);

        $result = app(ShopifyThemeConverter::class)->convert(['config/settings_data.json' => $settings, 'templates/index.json' => $index], 'aurora');
        foreach (['schemes.s1', 'schemes.s2', 'schemes.s3'] as $k) {
            $this->assertContains($k, $result['report']['settings']);
        }
        $this->assertNotContains('schemes.s4', $result['report']['settings']);

        $config = app(ThemeService::class)->sanitize('aurora', $result['config'], checkMedia: false);
        $s = $config['settings']['schemes'];
        $this->assertSame(['#FFFFFF', '#121212', '#121212', '#FFFFFF'], [$s['s1_background'], $s['s1_text'], $s['s1_button'], $s['s1_button_text']]);
        $this->assertSame(['#F3F3F3', '#C0392B', '#FFFFFF'], [$s['s2_background'], $s['s2_button'], $s['s2_button_text']]);
        $this->assertSame(['#242833', '#FFFFFF', '#000000'], [$s['s3_background'], $s['s3_text'], $s['s3_button_text']]);
        $default = config('themes.aurora.settings.schemes.fields');
        $this->assertSame($default['s3_button']['default'], $s['s3_button']);   // not a colour: the theme's own
        $this->assertSame($default['s4_background']['default'], $s['s4_background']);

        // The scheme that gave the page colours stays "default"; an unknown one too
        $this->assertSame(['default', 's2', 's3', 'default'], array_map(fn ($x) => $x['settings']['color_scheme'], $config['sections']));
        $this->assertSame('#FFFFFF', $config['settings']['colors']['background']);
    }

    public function test_themes_without_schemes_import_as_before(): void
    {
        $settings = json_encode(['current' => ['colors_accent_1' => '#AA3344']]);
        $index = json_encode(['sections' => ['a' => ['type' => 'rich-text', 'settings' => ['heading' => 'One']]], 'order' => ['a']]);
        $result = app(ShopifyThemeConverter::class)->convert(['config/settings_data.json' => $settings, 'templates/index.json' => $index], 'aurora');
        $this->assertArrayNotHasKey('schemes', $result['config']['settings']);
        $this->assertArrayNotHasKey('color_scheme', $result['config']['sections'][0]['settings']);
        $this->assertSame('#AA3344', $result['config']['settings']['colors']['primary']);
    }
}
