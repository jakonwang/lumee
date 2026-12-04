<?php

namespace Tests\Feature;

use App\I18n\Localization;
use App\Models\Market;
use App\Models\Store;
use App\Models\StoreMedia;
use App\Models\StoreThemeMarket;
use App\Models\Translation;
use App\Themes\ThemeContext;
use App\Themes\ThemeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Section blocks (phase 2): configs saved with numbered fields become blocks on read, blocks and regions are sanitized. */
class ThemeSectionBlocksTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        config(['lumee.default_theme' => 'aurora']);
        $this->a = $this->register('a@example.com', 'Shop A');
    }

    private function register(string $email, string $store): array
    {
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => $email, 'password' => 'secret-pass', 'store_name' => $store])->assertCreated();

        return ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
    }

    private function as(?array $m = null): static
    {
        $m ??= $this->a;
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$m['token'], 'X-Store-Id' => (string) $m['store_id'], 'Accept' => 'application/json']);
    }

    private function themes(): ThemeService
    {
        return app(ThemeService::class);
    }

    /** sanitize() of a home page with these raw sections (no media / product checks). */
    private function home(array $sections, string $theme = 'aurora'): array
    {
        return $this->themes()->sanitize($theme, ['settings' => [], 'sections' => $sections], checkMedia: false)['sections'];
    }

    private static function items(array $section, string ...$keys): array
    {
        return array_map(fn ($b) => [$b['id'], ...array_map(fn ($k) => $b['settings'][$k], $keys)], $section['blocks']);
    }

    public function test_numbered_fields_become_the_blocks_that_rendered_before(): void
    {
        [$slides, $features, $faq, $quotes, $stats, $press, $points, $gifts, $promo, $promo2, $materials] = $this->home([
            ['id' => 'ss', 'type' => 'slideshow', 'settings' => ['slide1_heading' => '', 'slide2_heading' => 'Two', 'slide2_link' => '/collections/all', 'slide3_image' => 7]],
            ['id' => 'ft', 'type' => 'features', 'settings' => ['item1_title' => 'Fast', 'item2_title' => '', 'item2_text' => '']],
            ['id' => 'fq', 'type' => 'faq', 'settings' => ['q1' => 'One?', 'a1' => 'Yes', 'q2' => '', 'q4' => 'Four?', 'a4' => 'Sure']],
            ['id' => 'ts', 'type' => 'testimonials', 'settings' => ['quote2' => '', 'author3' => 'Me']],
            ['id' => 'st', 'type' => 'stats_band', 'settings' => ['stat2_value' => '', 'stat4_label' => 'Days']],
            ['id' => 'pr', 'type' => 'press_logos', 'settings' => ['name2' => 'Vogue', 'link2' => 'https://vogue.test', 'logo5' => 9]],
            ['id' => 'hs', 'type' => 'hotspots', 'settings' => ['point2_product' => 42, 'point2_x' => 10]],
            ['id' => 'gg', 'type' => 'gift_guide', 'settings' => ['tile3_label' => '']],
            ['id' => 'pg', 'type' => 'promo_grid', 'settings' => ['cell2_heading' => '']],
            ['id' => 'pg2', 'type' => 'promo_grid', 'settings' => ['layout' => '2_equal']],
            ['id' => 'mt', 'type' => 'materials', 'settings' => ['card1_title' => 'Silver', 'card4_title' => '']],
        ]);

        // Slide 1 has no heading and no image → it didn't show; slide 3 has only an image
        $this->assertSame([['slide-2', 'Two', null], ['slide-3', '', 7]], self::items($slides, 'heading', 'image'));
        // Features always show their three columns (empty ones keep their slot)
        $this->assertSame([['feature-1', 'Fast'], ['feature-2', ''], ['feature-3', 'Gift Ready']], self::items($features, 'title'));
        // FAQ: only questions with text, numbered as before; missing ones keep the old defaults (q3, q5 empty)
        $this->assertSame([['question-1', 'One?', 'Yes'], ['question-4', 'Four?', 'Sure']], self::items($faq, 'question', 'answer'));
        $this->assertSame([['quote-1', 'Emma, London', '5'], ['quote-3', 'Me', '5']], self::items($quotes, 'author', 'rating'));
        $this->assertSame([['stat-1', '120+'], ['stat-2', ''], ['stat-3', '4.9'], ['stat-4', '30']], self::items($stats, 'value'));
        $this->assertSame('Days', $stats['blocks'][3]['settings']['label']);
        $this->assertSame([['logo-2', 'Vogue', null], ['logo-5', '', 9]], self::items($press, 'name', 'logo'));
        $this->assertSame([['point-2', 42, 10, 60]], self::items($points, 'product', 'x', 'y'));
        $this->assertSame(['tile-1', 'tile-2', 'tile-4'], array_column($gifts['blocks'], 'id'));
        $this->assertSame(['cell-1', 'cell-3'], array_column($promo['blocks'], 'id'));
        $this->assertSame([['cell-1', 'The Gold Edit'], ['cell-2', 'Everyday Essentials']], self::items($promo2, 'heading'));   // two cells in 2_equal
        $this->assertSame([['material-1', 'Silver'], ['material-2', '18K Gold Plated'], ['material-3', 'Hypoallergenic']], self::items($materials, 'title'));

        // The numbered fields are gone from the section settings
        foreach ([$slides, $features, $faq, $quotes, $stats, $press, $points, $gifts, $promo, $materials] as $s) {
            $this->assertEmpty(array_filter(array_keys($s['settings']), fn ($k) => preg_match('/\d/', $k) && ! in_array($k, ['padding_top', 'padding_bottom'], true)), $s['type']);
            $this->assertTrue(collect($s['blocks'])->every(fn ($b) => $b['enabled'] === true));
        }
    }

    public function test_new_sections_get_the_old_default_items_and_each_theme_its_own(): void
    {
        $count = fn (string $type, string $theme = 'aurora') => count($this->themes()->newSection($theme, $type)['blocks']);
        $this->assertSame([1, 3, 2, 3, 4, 0, 3, 4, 3, 4], array_map($count, ['slideshow', 'features', 'faq', 'testimonials', 'stats_band', 'press_logos', 'hotspots', 'gift_guide', 'promo_grid', 'materials']));
        $this->assertSame([], $this->themes()->newSection('aurora', 'hero')['blocks']);
        $this->assertSame('New Season', $this->themes()->newSection('aurora', 'slideshow')['blocks'][0]['settings']['heading']);

        // Fresh's own third feature: for new sections and for a Fresh config saved before blocks
        $this->assertSame('Secure Checkout', $this->themes()->newSection('fresh', 'features')['blocks'][2]['settings']['title']);
        $this->assertSame('Secure Checkout', $this->home([['id' => 'f', 'type' => 'features', 'settings' => []]], 'fresh')[0]['blocks'][2]['settings']['title']);
        $this->assertSame('Gift Ready', $this->home([['id' => 'f', 'type' => 'features', 'settings' => []]], 'aurora')[0]['blocks'][2]['settings']['title']);

        // Product info: the standard parts; a page saved with "show perks" off has the perks part hidden
        $product = $this->themes()->sanitize('aurora', ['settings' => [], 'sections' => [],
            'templates' => ['product' => [['id' => 'mp', 'type' => 'main_product', 'settings' => ['show_perks' => false]]]]], checkMedia: false)['templates']['product'][0];
        $this->assertSame(['title-1' => true, 'price-1' => true, 'variant_picker-1' => true, 'buy_buttons-1' => true, 'perks-1' => false], array_column($product['blocks'], 'enabled', 'id'));
        $this->assertArrayNotHasKey('show_perks', $product['settings']);
        $this->assertSame('thumbs_below', $product['settings']['gallery_layout']);

        // Every section has blocks and the advanced CSS field; old configs get empty regions
        $d = $this->themes()->defaults('maison');
        $this->assertSame(['header' => ['blocks' => []], 'footer' => ['blocks' => []]], $d['regions']);
        foreach ($this->themes()::allSections($d) as $s) {
            $this->assertIsArray($s['blocks']);
            $this->assertSame('', $s['settings']['custom_css']);
        }
        $this->assertSame(['drawer', 'overlay', true], [$d['settings']['cart']['type'], $d['settings']['header']['search_style'], $d['settings']['cards']['quick_add']]);
        $aurora = $this->themes()->defaults('aurora');
        $this->assertSame(['page', 'page', false, ''], [$aurora['settings']['cart']['type'], $aurora['settings']['header']['search_style'], $aurora['settings']['cards']['quick_add'], $aurora['settings']['custom']['css']]);
    }

    public function test_sanitize_is_idempotent(): void
    {
        foreach (['aurora', 'fresh', 'maison'] as $theme) {
            $raw = $this->themes()->defaults($theme);
            $raw['sections'][] = ['id' => 'fq', 'type' => 'faq', 'settings' => ['q3' => 'Three?']];
            $raw['sections'][] = ['id' => 'ss', 'type' => 'slideshow', 'settings' => ['slide2_heading' => 'B'], 'blocks' => 'nope'];
            $raw['sections'][] = ['id' => 'ch', 'type' => 'custom_html', 'settings' => ['html' => '<p onclick="x">Hi<script>x</script></p>', 'custom_css' => '.a{color:red} </style>']];
            $raw['regions'] = ['footer' => ['blocks' => [['type' => 'text', 'settings' => ['heading' => 'About', 'text' => "Line\nTwo"]]]]];
            $once = $this->themes()->sanitize($theme, $raw, checkMedia: false);
            $twice = $this->themes()->sanitize($theme, $once, checkMedia: false);
            $this->assertSame(json_encode($once), json_encode($twice), $theme);
        }
        $this->assertSame('<p>Hi</p>', $once['sections'][count($once['sections']) - 1]['settings']['html']);
        $this->assertSame('<p>Line<br>Two</p>', $once['regions']['footer']['blocks'][0]['settings']['text']);
    }

    public function test_limits_max_required_and_ids(): void
    {
        $mp = $this->themes()->sanitize('aurora', ['settings' => [], 'sections' => [], 'templates' => ['product' => [['id' => 'mp', 'type' => 'main_product', 'blocks' => [
            ['id' => 'price-1', 'type' => 'price', 'enabled' => true, 'settings' => []],
            ['id' => 'title-1', 'type' => 'title', 'enabled' => false, 'settings' => ['show_rating' => false]],
            ['id' => 'title-2', 'type' => 'title', 'settings' => []],                   // only one title
            ['id' => 'x', 'type' => 'buy_buttons', 'enabled' => false, 'settings' => []],   // required: always shown
            ['id' => 'BAD ID!', 'type' => 'custom_text', 'settings' => ['text' => '<p>Gift <a href="javascript:x">box</a></p>', 'style' => 'fancy']],
            ['id' => 'acc', 'type' => 'accordion', 'settings' => ['heading' => 'Care', 'content' => '<h3>Wipe</h3>']],
            ['id' => 'acc', 'type' => 'accordion', 'settings' => []],                     // duplicate id
            ['id' => 'w', 'type' => 'wormhole', 'settings' => []],                       // unknown type
            'junk',
        ]]]]], checkMedia: false)['templates']['product'][0]['blocks'];

        $types = array_column($mp, 'type');
        $this->assertSame(['price', 'title', 'variant_picker', 'buy_buttons', 'custom_text', 'accordion', 'accordion'], $types);   // variant picker put back at its place
        $this->assertSame(['price-1', 'title-1', 'variant_picker-1', 'x'], array_slice(array_column($mp, 'id'), 0, 4));
        $this->assertFalse($mp[1]['enabled']);
        $this->assertTrue($mp[2]['enabled']);
        $this->assertTrue($mp[3]['enabled']);
        $this->assertFalse($mp[1]['settings']['show_rating']);
        $this->assertMatchesRegularExpression('/^custom_text-[a-z0-9]{6}$/', $mp[4]['id']);
        $this->assertSame('<p>Gift <a>box</a></p>', $mp[4]['settings']['text']);
        $this->assertSame('plain', $mp[4]['settings']['style']);
        $this->assertSame('acc', $mp[5]['id']);
        $this->assertNotSame('acc', $mp[6]['id']);
        $this->assertSame(['Size & fit', 'custom', '', false], array_values($mp[6]['settings']));

        // max_blocks: the rest is cut
        $faq = $this->home([['id' => 'f', 'type' => 'faq', 'blocks' => array_map(fn ($n) => ['id' => "q$n", 'type' => 'question', 'settings' => ['question' => "Q$n"]], range(1, 25))]])[0];
        $this->assertCount(20, $faq['blocks']);
        $this->assertSame('Q20', $faq['blocks'][19]['settings']['question']);
        // A section type without blocks has an empty list, whatever is sent
        $this->assertSame([], $this->home([['id' => 'h', 'type' => 'hero', 'blocks' => [['type' => 'slide']]]])[0]['blocks']);
    }

    public function test_sections_never_take_the_region_ids(): void
    {
        $home = $this->home([['id' => 'header', 'type' => 'hero'], ['id' => 'footer', 'type' => 'faq'], ['id' => 'hero-1', 'type' => 'hero']]);
        $ids = array_column($home, 'id');
        $this->assertNotContains('header', $ids);
        $this->assertNotContains('footer', $ids);
        $this->assertSame('hero-1', $ids[2]);
        $this->assertCount(3, array_unique($ids));
    }

    public function test_regions_are_sanitized(): void
    {
        $c = $this->themes()->sanitize('aurora', ['settings' => [], 'sections' => [], 'regions' => [
            'header' => ['blocks' => [
                ['id' => 'mm-1', 'type' => 'mega_menu', 'settings' => ['menu_title' => 'Shop', 'image_link' => 'javascript:alert(1)', 'promo_link' => '/collections/all', 'image' => 5]],
                ['id' => 'x', 'type' => 'text', 'settings' => []],   // a footer block type
            ]],
            'footer' => ['blocks' => array_map(fn ($n) => ['id' => "t$n", 'type' => 'text', 'settings' => ['heading' => "H$n", 'text' => '<p>x</p><script>bad()</script>']], range(1, 6))],
            'sidebar' => ['blocks' => [['type' => 'text']]],
        ]], checkMedia: false);

        $this->assertSame(['header', 'footer'], array_keys($c['regions']));
        $this->assertCount(1, $c['regions']['header']['blocks']);
        $mm = $c['regions']['header']['blocks'][0]['settings'];
        $this->assertSame(['Shop', '', '/collections/all', 5], [$mm['menu_title'], $mm['image_link'], $mm['promo_link'], $mm['image']]);
        $this->assertCount(4, $c['regions']['footer']['blocks']);   // max 4 columns
        $this->assertSame('<p>x</p>', $c['regions']['footer']['blocks'][0]['settings']['text']);
    }

    public function test_editor_api_schema_regions_and_store_checked_ids(): void
    {
        $d = $this->as()->getJson('/api/admin/theme')->assertOk()->json();
        $this->assertArrayNotHasKey('legacy_blocks', $d['schema']['sections']['slideshow']);
        $this->assertSame(8, $d['schema']['sections']['slideshow']['max_blocks']);
        $this->assertSame('slide', $d['schema']['sections']['slideshow']['default_blocks'][0]['type']);
        $this->assertSame('css', $d['schema']['sections']['hero']['fields']['custom_css']['type']);
        $this->assertSame('advanced', $d['schema']['sections']['hero']['fields']['custom_css']['group']);
        $this->assertSame(['header', 'footer'], array_keys($d['schema']['regions']));
        $this->assertSame(['header' => ['blocks' => []], 'footer' => ['blocks' => []]], $d['config']['regions']);
        $this->assertNotEmpty(collect($d['config']['sections'])->firstWhere('type', 'features')['blocks']);

        // Hotspot products and block / region images must be this store's
        $mine = $this->as()->postJson('/api/admin/products', ['title' => 'Ring', 'price' => 40, 'inventory' => 5, 'status' => 'active'])->assertCreated()->json('data.id');
        $b = $this->register('b@example.com', 'Shop B');
        $theirs = $this->as($b)->postJson('/api/admin/products', ['title' => 'Other', 'price' => 40, 'inventory' => 5, 'status' => 'active'])->assertCreated()->json('data.id');
        $myImage = StoreMedia::withoutGlobalScope('store')->forceCreate(['store_id' => $this->a['store_id'], 'disk' => 'public', 'path' => 'a.png'])->id;
        $theirImage = StoreMedia::withoutGlobalScope('store')->forceCreate(['store_id' => $b['store_id'], 'disk' => 'public', 'path' => 'b.png'])->id;

        $c = $d['config'];
        $c['sections'] = [
            ['id' => 'hs', 'type' => 'hotspots', 'settings' => ['image' => $myImage], 'blocks' => [
                ['id' => 'p1', 'type' => 'point', 'settings' => ['product' => $mine, 'x' => 20, 'y' => 30]],
                ['id' => 'p2', 'type' => 'point', 'settings' => ['product' => $theirs]],
            ]],
            ['id' => 'ss', 'type' => 'slideshow', 'blocks' => [['id' => 's1', 'type' => 'slide', 'settings' => ['image' => $myImage, 'mobile_image' => $theirImage, 'heading' => 'Hi']]]],
            ['id' => 'old', 'type' => 'hotspots', 'settings' => ['point1_product' => $mine, 'point2_product' => $theirs]],
        ];
        $c['regions'] = ['footer' => ['blocks' => [['id' => 'img', 'type' => 'image', 'settings' => ['image' => $myImage, 'caption' => 'Studio']]]]];
        $r = $this->as()->putJson('/api/admin/theme', [...$c, 'id' => $d['id']])->assertOk()->json();

        $this->assertSame([$mine, null], array_map(fn ($b) => $b['settings']['product'], $r['config']['sections'][0]['blocks']));
        $this->assertSame([$myImage, null], [$r['config']['sections'][1]['blocks'][0]['settings']['image'], $r['config']['sections'][1]['blocks'][0]['settings']['mobile_image']]);
        $this->assertSame([['point-1', $mine]], array_map(fn ($b) => [$b['id'], $b['settings']['product']], $r['config']['sections'][2]['blocks']));
        $this->assertSame($myImage, $r['config']['regions']['footer']['blocks'][0]['settings']['image']);
        $this->assertSame([$myImage], array_column($r['media'], 'id'));   // block and region images are listed for the editor

        // Saving without regions keeps the draft's
        $c2 = $r['config'];
        unset($c2['regions']);
        $r2 = $this->as()->putJson('/api/admin/theme', [...$c2, 'id' => $d['id']])->assertOk()->json();
        $this->assertSame('Studio', $r2['config']['regions']['footer']['blocks'][0]['settings']['caption']);

        $ids = $this->themes()->collectImageIds($r2['config'], 'aurora');
        $this->assertSame([$myImage], $ids);
    }

    public function test_context_shows_enabled_blocks_and_translates_them_with_the_old_keys_as_fallback(): void
    {
        $store = Store::find($this->a['store_id']);
        $config = $this->themes()->sanitize('aurora', ['settings' => [], 'sections' => [
            ['id' => 'fq', 'type' => 'faq', 'settings' => ['q1' => 'Shipping?', 'a1' => 'Yes', 'q2' => 'Returns?', 'q3' => 'Hidden?']],
        ], 'regions' => ['footer' => ['blocks' => [['id' => 'about', 'type' => 'text', 'settings' => ['heading' => 'About', 'text' => '<p>We</p>']]]]]], checkMedia: false);
        $config['sections'][0]['blocks'][2]['enabled'] = false;
        $config['sections'][0]['blocks'][] = ['id' => 'question-x', 'type' => 'question', 'enabled' => true, 'settings' => ['question' => 'New?', 'answer' => '']];

        foreach ([['sections.fq.q1', 'Envío?'], ['sections.fq.blocks.question-2.question', 'Devoluciones?'], ['sections.fq.blocks.question-x.question', 'Nuevo?'],
            ['regions.footer.blocks.about.text', 'Somos <script>x</script>']] as [$field, $value]) {
            Translation::withoutGlobalScope('store')->forceCreate(['store_id' => $store->id, 'type' => 'theme', 'resource_id' => $store->id, 'locale' => 'es', 'field' => $field, 'value' => $value]);
        }
        $ctx = new ThemeContext($store, $config, [], false, 'aurora');
        $this->assertSame(['question-1', 'question-2', 'question-x'], array_column($ctx->sections()[0]['blocks'], 'id'));   // hidden item left out
        $this->assertSame('Shipping?', $ctx->sections()[0]['blocks'][0]['settings']['question']);   // not translating

        app(Localization::class)->begin($store, 'es');
        $faq = $ctx->sections()[0];
        $this->assertSame(['Envío?', 'Devoluciones?', 'Nuevo?'], array_map(fn ($b) => $b['settings']['question'], $faq['blocks']));
        $this->assertSame('Yes', $faq['blocks'][0]['settings']['answer']);
        $this->assertSame('Somos', $ctx->region('footer')[0]['settings']['text']);   // translated rich text is cleaned again
        $this->assertSame([], $ctx->region('header'));
    }

    public function test_context_media_focal_points_and_section_css(): void
    {
        $store = Store::find($this->a['store_id']);
        $config = $this->themes()->defaults('aurora');
        $config['settings']['custom']['css'] = '.x { color: red } .broken {';
        $ctx = new ThemeContext($store, $config, [5 => '/a.png', 6 => '/b.png', 7 => '/c.png'], false, 'aurora', [],
            [5 => ['Gold ring', 30, 70, 20, 40], 6 => ['', 50, 50, null, null], 7 => ['', 50, 50, 10, 90]]);

        $this->assertSame('Gold ring', $ctx->imageAlt(5, 'fallback'));
        $this->assertSame('fallback', $ctx->imageAlt(6, 'fallback'));
        $this->assertSame('30% 70%', $ctx->imagePosition(5));
        $this->assertSame('20% 40%', $ctx->imagePosition(5, true));
        $this->assertNull($ctx->imagePosition(6));
        $this->assertNull($ctx->imagePosition(6, true));
        $this->assertSame('object-position:30% 70%;--focal-m:20% 40%', $ctx->focalStyle(5));
        $this->assertSame('', $ctx->focalStyle(6));
        $this->assertSame('--focal-m:10% 90%', $ctx->focalStyle(7));
        $this->assertSame('', $ctx->focalStyle(null));
        $this->assertSame('.x { color: red }', $ctx->customCss());
        $this->assertSame('[data-section-id="faq-1"] h2 { color: red }', $ctx->sectionCss(['id' => 'faq-1', 'settings' => ['custom_css' => 'h2 { color: red }']]));
        $this->assertSame('', $ctx->sectionCss(['id' => 'faq-1', 'settings' => ['custom_css' => '']]));
        $this->assertSame('', $ctx->sectionCss(['id' => 'bad"id', 'settings' => ['custom_css' => 'h2 { color: red }']]));
    }

    public function test_market_block_overrides_round_trip(): void
    {
        Http::fake(['open.er-api.com/*' => Http::response(['result' => 'success', 'rates' => ['USD' => 1, 'MXN' => 20]])]);
        $this->artisan('lumee:exchange-rates')->assertSuccessful();
        $mx = $this->as()->postJson('/api/admin/markets', ['name' => 'Mexico', 'handle' => 'mx', 'countries' => ['MX'], 'currency' => 'MXN',
            'default_locale' => 'es', 'locales' => [], 'price_adjustment' => 0, 'rounding' => 'none', 'enabled' => true])->assertCreated()->json('data.id');
        $main = $this->as()->getJson('/api/admin/theme')->json();
        $c = $main['config'];
        $c['sections'][] = ['id' => 'fq', 'type' => 'faq', 'settings' => ['heading' => 'FAQ', 'q1' => 'Shipping?', 'a1' => 'Yes']];
        $this->as()->putJson('/api/admin/theme', [...$c, 'id' => $main['id']])->assertOk();

        $d = $this->as()->getJson("/api/admin/theme?market=$mx")->assertOk()->json();
        $mc = $d['config'];
        $i = collect($mc['sections'])->search(fn ($s) => $s['id'] === 'fq');
        $mc['sections'][$i]['blocks'][0]['settings']['question'] = '¿Envío?';
        $mc['regions']['footer']['blocks'] = [['id' => 'about', 'type' => 'text', 'settings' => ['heading' => 'Nosotros', 'text' => '']]];
        $this->as()->putJson('/api/admin/theme', [...$mc, 'id' => $d['id'], 'market' => $mx])->assertOk();

        $layer = StoreThemeMarket::withoutGlobalScope('store')->sole()->draft;
        $this->assertSame(['fq'], array_keys($layer['section_overrides']));
        $this->assertSame(['blocks'], array_keys($layer['section_overrides']['fq']));
        $this->assertSame('¿Envío?', $layer['section_overrides']['fq']['blocks'][0]['settings']['question']);
        $this->assertSame('Nosotros', $layer['regions']['footer'][0]['settings']['heading']);

        $again = $this->as()->getJson("/api/admin/theme?market=$mx")->assertOk()->json();
        $this->assertSame('¿Envío?', collect($again['config']['sections'])->firstWhere('id', 'fq')['blocks'][0]['settings']['question']);
        $this->assertSame('Nosotros', $again['config']['regions']['footer']['blocks'][0]['settings']['heading']);
        $overrides = $this->as()->getJson('/api/admin/theme')->json('market_overrides');
        $this->assertSame(['Mexico'], $overrides['sections.fq.blocks']);
        $this->assertSame(['Mexico'], $overrides['regions.footer']);
        // The main site keeps its own
        $this->assertSame('Shipping?', collect($this->as()->getJson('/api/admin/theme')->json('config.sections'))->firstWhere('id', 'fq')['blocks'][0]['settings']['question']);

        // A layer saved before blocks (numbered field override) still lands on its item
        $m = app(\App\Themes\MarketThemes::class);
        $base = $m->base(\App\Models\StoreTheme::find($main['id']), true);
        $applied = $m->apply($base, ['settings' => [], 'section_overrides' => ['fq' => ['q1' => 'Old override']], 'sections' => null]);
        $this->assertSame('Old override', collect($applied['sections'])->firstWhere('id', 'fq')['blocks'][0]['settings']['question']);
        $this->assertTrue(Market::find($mx)->exists);
    }
}
