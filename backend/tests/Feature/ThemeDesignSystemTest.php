<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\StoreTheme;
use App\Themes\ThemeContext;
use App\Themes\ThemePresets;
use App\Themes\ThemeService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Design system: colour schemes, block style, type scale, page width, the Maison theme and its presets. */
class ThemeDesignSystemTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://shop-a.lumee.localhost';

    private const MAISON_PRESETS = ['maison_gold_edit', 'maison_sterling', 'maison_gifting', 'maison_pearl'];

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        config(['lumee.storefront_scheme' => 'http', 'lumee.storefront_port' => null]);
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
        $this->as()->postJson('/api/admin/products', ['title' => 'Sterling Huggie Hoops', 'price' => 45, 'inventory' => 9, 'status' => 'active'])->assertCreated();
    }

    private function as(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json']);
    }

    private function front(): static
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->withoutMiddleware(ValidateCsrfToken::class);

        return $this;
    }

    private function context(string $theme, array $settings): ThemeContext
    {
        $config = app(ThemeService::class)->sanitize($theme, ['settings' => $settings], checkMedia: false);

        return new ThemeContext(Store::findOrFail($this->a['store_id']), $config, [], false, $theme);
    }

    /** Publish a raw config straight into the live theme row (as an older store saved it). */
    private function publishRaw(array $config): void
    {
        $this->as()->getJson('/api/admin/theme')->assertOk();   // creates the live row
        $store = Store::findOrFail($this->a['store_id']);
        $row = app(ThemeService::class)->liveRow($store);
        $row->forceFill(['published' => $config, 'draft' => $config, 'published_at' => now()])->save();
    }

    public function test_every_block_of_every_theme_has_block_style_fields_that_only_take_listed_values(): void
    {
        $themes = app(ThemeService::class);
        $this->assertContains('maison', array_keys(config('themes')));
        foreach (array_keys(config('themes')) as $theme) {
            $schema = $themes->schema($theme);
            foreach ($schema['sections'] as $type => $def) {
                foreach (['color_scheme', 'padding_top', 'padding_bottom', 'width'] as $f) {
                    $this->assertArrayHasKey($f, $def['fields'], "$theme: $type.$f");
                }
                if ($type !== 'video') {   // the video keeps its own width field
                    $this->assertSame('style', $def['fields']['width']['group'], "$theme: $type");
                }
            }
            $this->assertSame('scheme', $schema['sections']['hero']['fields']['color_scheme']['ui']);
            foreach (['s1', 's2', 's3', 's4'] as $n) {
                $this->assertArrayHasKey("{$n}_background", $schema['settings']['schemes']['fields'], $theme);
            }
        }

        $raw = ['sections' => [['id' => 'rt-1', 'type' => 'rich_text', 'settings' => [
            'color_scheme' => 's9', 'padding_top' => "'; }body{", 'padding_bottom' => 'xl', 'width' => 'huge',
        ]]], 'settings' => ['style' => ['page_width' => '9999', 'button_variant' => '</style>'], 'schemes' => ['s3_background' => 'red;}body{']]];
        $clean = $themes->sanitize('maison', $raw, checkMedia: false);
        $s = $clean['sections'][0]['settings'];
        $this->assertSame(['default', 'theme', 'xl', 'contained'], [$s['color_scheme'], $s['padding_top'], $s['padding_bottom'], $s['width']]);
        $this->assertSame('1440', $clean['settings']['style']['page_width']);   // Maison's default
        $this->assertSame('solid', $clean['settings']['style']['button_variant']);
        $this->assertSame('#1B1A17', $clean['settings']['schemes']['s3_background']);
    }

    public function test_style_css_carries_the_schemes_type_and_page_width(): void
    {
        $ctx = $this->context('aurora', [
            'schemes' => ['s3_background' => '#101820', 's3_text' => '#F2EEE8', 's3_button' => '#D8BF8F', 's3_button_text' => '#101820'],
            'style' => ['page_width' => '1440', 'button_variant' => 'outline'],
            'typography' => ['heading_scale' => '115', 'heading_weight' => '300', 'heading_case' => 'uppercase', 'label_tracking' => 'wider', 'body_size' => '16'],
        ]);
        $css = $ctx->styleCss();
        $vars = $ctx->cssVariables();

        $this->assertMatchesRegularExpression('/\.blk\.scheme-s3 \{[^}]*--ivory: #101820;[^}]*--ink: #F2EEE8;[^}]*--rose-gold-500: #D8BF8F;[^}]*--on-primary: #101820;/', $css);
        $this->assertStringContainsString('.blk[class*="scheme-"] > [data-section-id] { background: var(--ivory); color: var(--ink); }', $css);
        $this->assertStringContainsString('.blk.pt-l > [data-section-id] { padding-top: var(--section-pad-l); }', $css);
        $this->assertStringContainsString('.blk.w-full > [data-section-id] .wrap', $css);
        $this->assertStringContainsString('.wrap { max-width: var(--page-width); }', $css);
        $this->assertStringContainsString('.btn { background: transparent;', $css);
        $this->assertStringContainsString('--page-width: 1440px;', $vars);
        $this->assertStringContainsString('--heading-scale: 1.15;', $vars);
        $this->assertStringContainsString('--heading-weight: 300;', $vars);
        $this->assertStringContainsString('--heading-case: uppercase;', $vars);
        $this->assertStringContainsString('--label-tracking: .48em;', $vars);
        $this->assertStringContainsString('--body-size: 16px;', $vars);
        $this->assertStringContainsString('--section-pad-m: 56px;', $vars);

        // Defaults: today's look — 1200 px pages, the theme's own buttons, headings and labels
        $plain = $this->context('aurora', []);
        $this->assertStringContainsString('--page-width: 1200px;', $plain->cssVariables());
        $this->assertStringNotContainsString('--heading-weight', $plain->cssVariables());
        $css = $plain->styleCss();
        foreach (['.wrap { max-width', 'zoom:', 'text-transform: var(--heading-case)', '.eyebrow { letter-spacing', 'body { font-size', '.btn { background'] as $absent) {
            $this->assertStringNotContainsString($absent, $css);
        }
    }

    public function test_fonts_url_asks_only_for_weights_a_family_has(): void
    {
        $url = $this->context('maison', ['typography' => ['heading_font' => 'Italiana', 'body_font' => 'Figtree']])->fontsUrl();
        $this->assertStringContainsString('family=Italiana:wght@400&', $url);
        $this->assertStringContainsString('family=Figtree:wght@400;500;600;700', $url);
        $this->assertStringContainsString('family=Tenor+Sans:wght@400&', $this->context('maison', ['typography' => ['heading_font' => 'Tenor Sans']])->fontsUrl());
        $this->assertStringContainsString('family=Bodoni+Moda:wght@400;500;600;700', $this->context('maison', [])->fontsUrl());
        // Light headings load the light weight when the family has one
        $this->assertStringContainsString('family=Cormorant+Garamond:wght@300;400', $this->context('aurora', ['typography' => ['heading_weight' => '300']])->fontsUrl());
    }

    public function test_maison_presets_build_configs_with_colour_scheme_bands(): void
    {
        $presets = app(ThemePresets::class);
        foreach (self::MAISON_PRESETS as $key) {
            $this->assertTrue(ThemePresets::exists($key), $key);
            $this->assertSame('maison', ThemePresets::theme($key));
            $config = $presets->config($key);
            $p = config("theme_presets.presets.$key");
            $this->assertMatchesRegularExpression('/^#[0-9A-F]{6}$/', $config['settings']['schemes']['s3_background'], $key);
            $this->assertSame($p['settings']['schemes']['s2_background'], $config['settings']['schemes']['s2_background'], $key);

            $schemes = 0;
            foreach ($p['sections'] as $block) {
                $s = collect($config['sections'])->firstWhere('type', $block[0]);
                if (! $s) {
                    continue;   // a block this build doesn't have
                }
                $this->assertSame($block['scheme'] ?? 'default', $s['settings']['color_scheme'], "$key: {$block[0]}");
                $this->assertSame($block['pad'] ?? 'theme', $s['settings']['padding_top'], "$key: {$block[0]}");
                $schemes += isset($block['scheme']) ? 1 : 0;
            }
            $this->assertGreaterThanOrEqual(2, $schemes, "$key alternates colour bands");
            $text = json_encode($p['sections']).json_encode($p['settings']);
            $this->assertStringNotContainsStringIgnoringCase('vermeil', $text, $key);
            $this->assertDoesNotMatchRegularExpression('/\p{sc=Han}/u', $text, $key);
        }

        // The preset list offers Maison's styles for later switching
        $gold = collect($presets->catalog())->firstWhere('key', 'maison_gold_edit');
        $this->assertSame(['champagne', 'noir', 'sterling'], array_column($gold['theme_styles'], 'key'));
    }

    public function test_maison_defaults_and_presets_render_without_chinese(): void
    {
        $defaults = app(ThemeService::class)->defaults('maison');
        // Phase 3: a new Maison store starts with its own editorial slideshow (was the shared hero)
        $this->assertSame('editorial_slideshow', $defaults['sections'][0]['type']);
        $bands = array_column(array_column($defaults['sections'], 'settings'), 'color_scheme');
        $this->assertContains('s3', $bands);   // the ink materials band, when the block exists
        $this->assertSame('1440', $defaults['settings']['style']['page_width']);

        $res = $this->as()->getJson('/api/admin/themes/presets')->assertOk();
        foreach (self::MAISON_PRESETS as $key) {
            $p = collect($res['data'])->firstWhere('key', $key);
            $this->assertNotNull($p, $key);
            $html = $this->front()->get(self::HOST.substr($p['preview_url'], strpos($p['preview_url'], '/?')))->assertOk()->getContent();
            $this->assertDoesNotMatchRegularExpression('/\p{sc=Han}/u', $html, $key);
            $this->assertStringContainsString('Sterling Huggie Hoops', $html, $key);
            $this->assertStringContainsString('scheme-s', $html, $key);
            $this->assertStringContainsString('--page-width: 1440px', $html, $key);
        }
    }

    public function test_block_style_becomes_wrapper_classes(): void
    {
        $d = $this->as()->getJson('/api/admin/theme')->assertOk()->json();
        $block = fn (string $id, array $settings) => ['id' => $id, 'type' => 'rich_text', 'enabled' => true, 'settings' => ['heading' => 'Band '.$id, ...$settings]];
        $c = $d['config'];
        $c['sections'] = [
            $block('rt-a', ['color_scheme' => 's3', 'padding_top' => 'l', 'padding_bottom' => '0', 'width' => 'full']),
            $block('rt-b', []),
        ];
        $this->as()->putJson('/api/admin/theme', [...$c, 'id' => $d['id']])->assertOk();
        $this->as()->postJson('/api/admin/theme/publish', ['id' => $d['id']])->assertOk();

        $html = $this->front()->get(self::HOST.'/')->assertOk()->getContent();
        $this->assertStringContainsString('<div class="blk vis-all scheme-s3 pt-l pb-0 w-full">', $html);
        $this->assertStringContainsString('<div class="blk vis-all">', $html);
    }

    public function test_an_older_saved_design_renders_as_before(): void
    {
        // Saved before colour schemes, block style, type scale and page width existed
        $this->publishRaw([
            'settings' => [
                'colors' => ['primary' => '#B08A78', 'background' => '#FDFBF9', 'text' => '#3E3330', 'accent' => '#F2B5BC'],
                'typography' => ['heading_font' => 'Cormorant Garamond', 'body_font' => 'Inter'],
                'style' => ['radius' => 'theme', 'buttons' => 'theme', 'cards' => 'theme', 'image_ratio' => '4/5', 'density' => 'regular'],
            ],
            'sections' => [
                ['id' => 'rt-old', 'type' => 'rich_text', 'enabled' => true, 'settings' => ['heading' => 'Our story', 'text' => 'Old words', 'align' => 'center', 'visibility' => 'all']],
                ['id' => 'ft-old', 'type' => 'features', 'enabled' => true, 'settings' => ['item1_title' => 'Free Shipping']],
            ],
        ]);
        StoreTheme::withoutGlobalScopes()->where('store_id', $this->a['store_id'])->update(['theme' => 'aurora']);
        Store::whereKey($this->a['store_id'])->update(['theme' => 'aurora']);

        $html = $this->front()->get(self::HOST.'/')->assertOk()->getContent();
        $this->assertStringContainsString('Our story', $html);
        $this->assertSame(2, substr_count($html, '<div class="blk vis-all">'));
        $this->assertStringNotContainsString('scheme-s', preg_replace('/<style[^>]*>.*?<\/style>/s', '', $html));
        $this->assertStringContainsString('--page-width: 1200px', $html);
        $this->assertStringNotContainsString('.wrap { max-width: var(--page-width); }', $html);
    }
}
