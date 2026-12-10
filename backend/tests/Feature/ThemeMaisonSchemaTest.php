<?php

namespace Tests\Feature;

use App\Themes\ThemeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Phase 3 schema: the editorial sections in every theme, "new_default", Maison's own home page and product layout. */
class ThemeMaisonSchemaTest extends TestCase
{
    use RefreshDatabase;

    private function themes(): ThemeService
    {
        return app(ThemeService::class);
    }

    public function test_every_theme_has_the_editorial_sections(): void
    {
        $en = json_decode(file_get_contents(base_path('lang/en.json')), true);
        foreach (array_keys(config('themes')) as $theme) {
            $schema = $this->themes()->schema($theme);
            $this->assertSame(['home', 'page'], $schema['sections']['editorial_hero']['on'], $theme);
            $this->assertSame(['home', 'page', 'collection'], $schema['sections']['image_band']['on'], $theme);
            $this->assertSame(1, $schema['sections']['editorial_slideshow']['max_per_page']);
            $this->assertSame([2, 6], [$schema['sections']['offset_collage']['min_blocks'], $schema['sections']['offset_collage']['max_blocks']]);
            $this->assertSame([0, 12], [$schema['sections']['image_band']['min_blocks'], $schema['sections']['image_band']['max_blocks']]);
            $this->assertSame([1, 8], [$schema['sections']['editorial_slideshow']['min_blocks'], $schema['sections']['editorial_slideshow']['max_blocks']]);
            $this->assertSame('standard', $schema['sections']['main_product']['fields']['page_layout']['default']);
            foreach (['editorial_hero', 'offset_collage', 'image_band', 'editorial_slideshow'] as $type) {
                $def = $schema['sections'][$type];
                $labels = [$def['label']];
                foreach ([$def['fields'], ...array_column($def['blocks'] ?? [], 'fields')] as $fields) {
                    foreach ($fields as $f) {
                        $labels[] = $f['label'];
                        foreach ($f['options'] ?? [] as $o) {
                            $labels[] = $o;
                        }
                    }
                }
                foreach ($def['blocks'] ?? [] as $b) {
                    $labels[] = $b['label'];
                }
                foreach ($labels as $l) {
                    $this->assertTrue(! preg_match('/\p{sc=Han}/u', $l) || isset($en[$l]), "$theme $type: no English for $l");
                }
            }
        }
        $new = $this->themes()->newSection('aurora', 'editorial_slideshow');
        $this->assertSame(['The Gold Edit', 'Pearls, reimagined', 'Made for gifting'], array_column(array_column($new['blocks'], 'settings'), 'heading'));
        $this->assertSame(['full', true, 6, 'fade', 20, true], array_values(array_intersect_key($new['settings'], array_flip(['height', 'autoplay', 'interval', 'transition', 'overlay', 'show_counter']))));
        $this->assertSame(['tall', 'square', 'wide'], array_column(array_column($this->themes()->newSection('aurora', 'offset_collage')['blocks'], 'settings'), 'size'));
        $this->assertSame('image_right', $this->themes()->newSection('aurora', 'editorial_hero')['settings']['layout']);
    }

    public function test_new_default_only_for_new_sections(): void
    {
        // Maison: new product pages are editorial, a saved one without the field keeps the standard page
        $this->assertSame('editorial', $this->themes()->schema('maison')['sections']['main_product']['fields']['page_layout']['new_default']);
        $d = $this->themes()->defaults('maison');
        $this->assertSame('editorial', $d['templates']['product'][0]['settings']['page_layout']);
        $this->assertSame('editorial', $this->themes()->newSection('maison', 'main_product')['settings']['page_layout']);
        $this->assertSame('editorial', $this->themes()->templateDefaults('maison')['product'][0]['settings']['page_layout']);

        $saved = $this->themes()->sanitize('maison', ['settings' => [], 'sections' => [],
            'templates' => ['product' => [['id' => 'mp', 'type' => 'main_product', 'settings' => ['gallery_layout' => 'stacked']]]]], checkMedia: false);
        $this->assertSame('standard', $saved['templates']['product'][0]['settings']['page_layout']);
        $old = $this->themes()->sanitize('maison', ['settings' => [], 'sections' => []], checkMedia: false);   // saved before templates
        $this->assertSame('standard', $old['templates']['product'][0]['settings']['page_layout']);
        $kept = $this->themes()->sanitize('maison', json_decode(json_encode($d), true), checkMedia: false);
        $this->assertSame('editorial', $kept['templates']['product'][0]['settings']['page_layout']);

        // Other themes: standard either way
        $this->assertSame('standard', $this->themes()->defaults('aurora')['templates']['product'][0]['settings']['page_layout']);
        $this->assertArrayNotHasKey('new_default', $this->themes()->schema('luxe')['sections']['main_product']['fields']['page_layout']);
    }

    public function test_maison_home_page_uses_its_own_sections(): void
    {
        $d = $this->themes()->defaults('maison');
        $this->assertSame(['editorial_slideshow', 'offset_collage', 'featured_products', 'image_band', 'materials', 'editorial_hero', 'testimonials', 'newsletter'],
            array_column($d['sections'], 'type'));
        $by = collect($d['sections'])->keyBy('type');
        $this->assertSame(['s2', 'l', 'l'], [$by['image_band']['settings']['color_scheme'], $by['image_band']['settings']['padding_top'], $by['image_band']['settings']['padding_bottom']]);
        $this->assertSame('s3', $by['materials']['settings']['color_scheme']);
        $this->assertSame('s2', $by['newsletter']['settings']['color_scheme']);
        $this->assertSame('image_right', $by['editorial_hero']['settings']['layout']);
        $this->assertCount(3, $by['editorial_slideshow']['blocks']);
        $this->assertCount(4, $by['image_band']['blocks']);

        // Other themes' home pages don't change; Luxe gains two looks
        $this->assertSame(['hero', 'featured_products', 'features'], array_column($this->themes()->defaults('aurora')['sections'], 'type'));
        $this->assertSame(['classic', 'onyx'], array_keys(config('themes.luxe.styles')));
        $luxe = $this->themes()->schema('luxe');
        foreach (config('themes.luxe.styles') as $style) {
            foreach ($style['settings'] as $path => $value) {
                [$g, $k] = explode('.', $path);
                $f = $luxe['settings'][$g]['fields'][$k];
                $this->assertTrue($f['type'] !== 'select' || array_key_exists($value, $f['options']), "$path = $value");
            }
        }
    }
}
