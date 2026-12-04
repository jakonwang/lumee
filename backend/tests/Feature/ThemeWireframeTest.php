<?php

namespace Tests\Feature;

use App\Themes\ThemePresets;
use App\Themes\ThemeService;
use App\Themes\ThemeWireframe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Template library wireframes (phase 3, K6): the shape, fallbacks and where they are served. */
class ThemeWireframeTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
    }

    private function as(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json']);
    }

    private function assertShape(array $w, string $where): void
    {
        $this->assertSame(['page_width', 'radius', 'colors', 'schemes', 'heading_font', 'heading_case', 'header', 'sections'], array_keys($w), $where);
        $this->assertContains($w['page_width'], ['1200', '1440', 'full'], $where);
        $this->assertIsInt($w['radius']);
        $this->assertTrue($w['radius'] >= 0 && $w['radius'] <= 20, $where);
        $this->assertSame(['background', 'text', 'primary', 'accent'], array_keys($w['colors']), $where);
        foreach ($w['colors'] as $c) {
            $this->assertMatchesRegularExpression('/^#[0-9A-F]{6}$/', $c, $where);
        }
        $this->assertSame(['s1', 's2', 's3', 's4'], array_keys($w['schemes']), $where);
        foreach ($w['schemes'] as $s) {
            $this->assertSame(['background', 'text', 'button'], array_keys($s), $where);
        }
        $this->assertContains($w['heading_case'], ['none', 'uppercase'], $where);
        $this->assertSame(['layout', 'announcement'], array_keys($w['header']), $where);
        $this->assertIsBool($w['header']['announcement']);
        $this->assertLessThanOrEqual(ThemeWireframe::MAX_SECTIONS, count($w['sections']));
        foreach ($w['sections'] as $s) {
            $this->assertSame(['type', 'scheme', 'variant', 'blocks', 'width'], array_keys($s), $where);
            $this->assertContains($s['scheme'], ['default', 's1', 's2', 's3', 's4']);
            $this->assertContains($s['width'], ['contained', 'full']);
            $this->assertIsInt($s['blocks']);
        }
    }

    public function test_wireframe_of_a_config(): void
    {
        $themes = app(ThemeService::class);
        $w = ThemeWireframe::fromConfig('maison', $themes->defaults('maison'));
        $this->assertShape($w, 'maison');
        $this->assertSame('1440', $w['page_width']);
        $this->assertSame(0, $w['radius']);
        $this->assertSame('Bodoni Moda', $w['heading_font']);
        $this->assertSame(['type' => 'editorial_slideshow', 'scheme' => 'default', 'variant' => null, 'blocks' => 3, 'width' => 'contained'], $w['sections'][0]);
        $this->assertSame(['offset_collage', 'staggered', 3], [$w['sections'][1]['type'], $w['sections'][1]['variant'], $w['sections'][1]['blocks']]);
        $this->assertSame('s2', collect($w['sections'])->firstWhere('type', 'image_band')['scheme']);
        $this->assertSame('#1B1A17', $w['schemes']['s3']['background']);
        $this->assertTrue($w['header']['announcement']);

        // Aurora "theme" radius, hidden sections left out, blocks counted when shown, at most 14
        $c = $themes->defaults('aurora');
        $c['settings']['header']['announcement_text'] = '';
        $c['settings']['typography']['heading_case'] = 'uppercase';
        $c['sections'] = array_fill(0, 20, ['id' => 'x', 'type' => 'faq', 'enabled' => true, 'settings' => ['width' => 'full'],
            'blocks' => [['id' => 'q1', 'type' => 'question', 'enabled' => true, 'settings' => []], ['id' => 'q2', 'type' => 'question', 'enabled' => false, 'settings' => []]]]);
        $c['sections'][0]['enabled'] = false;
        $w = ThemeWireframe::fromConfig('aurora', $c);
        $this->assertSame(12, $w['radius']);
        $this->assertSame('uppercase', $w['heading_case']);
        $this->assertFalse($w['header']['announcement']);
        $this->assertCount(14, $w['sections']);
        $this->assertSame(['faq', 'default', null, 1, 'full'], array_values($w['sections'][0]));

        // Missing values: the theme's defaults
        $w = ThemeWireframe::fromConfig('bold', []);
        $this->assertShape($w, 'empty');
        $this->assertSame(6, $w['radius']);
        $this->assertSame('#E4202C', $w['colors']['accent']);
        $this->assertSame([], $w['sections']);
    }

    public function test_presets_and_library_items_carry_a_wireframe(): void
    {
        $data = $this->as()->getJson('/api/admin/themes/presets')->assertOk()->json('data');
        foreach ($data as $p) {
            $this->assertShape($p['wireframe'], $p['key']);
        }
        $gold = collect($data)->firstWhere('key', 'maison_gold_edit');
        $this->assertSame(['editorial_slideshow', 'offset_collage', 'featured_products', 'image_band'], array_slice(array_column($gold['wireframe']['sections'], 'type'), 0, 4));
        $this->assertSame('Gold that glows every day', $gold['headline']);
        $this->assertSame('Shop the edit', $gold['button']);
        $sterling = collect($data)->firstWhere('key', 'maison_sterling');
        $this->assertSame(['Less, but better', 'Sterling silver', 'Shop silver'], [$sterling['headline'], $sterling['eyebrow'], $sterling['button']]);
        $this->assertSame(ThemeWireframe::fromConfig('maison', app(ThemePresets::class)->config('maison_pearl')), collect($data)->firstWhere('key', 'maison_pearl')['wireframe']);

        $this->as()->postJson('/api/admin/themes', ['preset' => 'maison_gifting'])->assertCreated();
        $items = $this->as()->getJson('/api/admin/themes')->assertOk()->json('data');
        $this->assertCount(2, $items);
        foreach ($items as $item) {
            $this->assertArrayHasKey('wireframe', $item);
            $this->assertShape($item['wireframe'], $item['name']);
        }
        $gifting = collect($items)->firstWhere('theme', 'maison');
        $this->assertSame(['editorial_hero', 'overlap'], [$gifting['wireframe']['sections'][0]['type'], $gifting['wireframe']['sections'][0]['variant']]);
    }
}
