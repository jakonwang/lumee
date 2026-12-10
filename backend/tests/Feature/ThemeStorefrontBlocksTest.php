<?php

namespace Tests\Feature;

use App\Models\ProductImage;
use App\Models\Store;
use App\Models\StoreMedia;
use App\Models\StoreTheme;
use App\Themes\ThemeService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Phase 2 storefront: sections built from blocks, header / footer regions, custom CSS, new sections.
 * Golden snapshots (tests/fixtures/theme-legacy) prove that designs saved before blocks existed render as before.
 */
class ThemeStorefrontBlocksTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://shop-a.lumee.localhost';

    private const GOLDEN = __DIR__.'/../fixtures/theme-legacy';

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        config(['lumee.storefront_scheme' => 'http', 'lumee.storefront_port' => null]);
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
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

    private function product(array $attrs): int
    {
        return $this->as()->postJson('/api/admin/products', ['price' => 50, 'inventory' => 20, 'status' => 'active', ...$attrs])->assertCreated()->json('data.id');
    }

    private function media(string $name, array $attrs = []): int
    {
        return StoreMedia::withoutGlobalScope('store')->forceCreate([
            'store_id' => $this->a['store_id'], 'disk' => 'public', 'path' => "stores/{$this->a['store_id']}/theme/$name.jpg", 'width' => 1600, 'height' => 1000, 'size' => 1000, ...$attrs,
        ])->id;
    }

    /** A two-option necklace with two pictures (fixed file names so the HTML is stable), a description and a sold-out option. */
    private function necklace(): int
    {
        Storage::fake('public');
        $imgs = [];
        foreach (['gold', 'silver'] as $name) {
            $imgs[] = $this->as()->post('/api/admin/uploads/images', ['file' => UploadedFile::fake()->image("$name.jpg", 800, 1000)])->assertCreated()->json('data.id');
        }
        $v = fn ($mat, $len, $price, $stock, $img) => ['options' => ['Material' => $mat, 'Length' => $len], 'price' => $price, 'inventory' => $stock, 'image_id' => $img];
        $id = $this->as()->postJson('/api/admin/products', [
            'title' => 'Butterfly Necklace', 'status' => 'active', 'description' => '<p>Hand-finished <strong>butterfly</strong> pendant.</p>',
            'images' => array_map(fn ($i) => ['id' => $i], $imgs),
            'options' => [['name' => 'Material', 'values' => ['Gold', 'Silver']], ['name' => 'Length', 'values' => ['16in', '18in']]],
            'variants' => [$v('Gold', '16in', 129, 5, $imgs[0]), $v('Gold', '18in', 139, 0, $imgs[0]), $v('Silver', '16in', 99, 3, $imgs[1]), $v('Silver', '18in', 109, 2, $imgs[1])],
        ])->assertCreated()->json('data.id');
        foreach ($imgs as $i => $imgId) {
            ProductImage::withoutGlobalScopes()->whereKey($imgId)->first()->update(['path' => "stores/{$this->a['store_id']}/products/necklace-$i.jpg"]);
        }

        return $id;
    }

    /** Publish a raw config straight into the live theme row, as a store saved it before blocks existed. */
    private function publishRaw(array $config, string $theme = 'aurora'): void
    {
        $this->as()->getJson('/api/admin/theme')->assertOk();
        $store = Store::findOrFail($this->a['store_id']);
        $row = app(ThemeService::class)->liveRow($store);
        $row->forceFill(['published' => $config, 'draft' => $config, 'published_at' => now(), 'theme' => $theme])->save();
        StoreTheme::withoutGlobalScopes()->where('store_id', $this->a['store_id'])->update(['theme' => $theme]);
        Store::whereKey($this->a['store_id'])->update(['theme' => $theme]);
    }

    private function editor(): array
    {
        return $this->as()->getJson('/api/admin/theme')->assertOk()->json();
    }

    private function saveAndPublish(array $d, array $config): array
    {
        $r = $this->as()->putJson('/api/admin/theme', [...$config, 'id' => $d['id']])->assertOk()->json();
        $this->as()->postJson('/api/admin/theme/publish', ['id' => $d['id']])->assertOk();

        return $r;
    }

    private function home(): string
    {
        return $this->front()->get(self::HOST.'/')->assertOk()->getContent();
    }

    // ── Golden snapshots ────────────────────────────────────────────────────────────────────────

    /** The legacy (numbered-field) home page used for the golden snapshots. */
    private function legacyHome(): array
    {
        $slide = $this->media('slide-1');
        $scene = $this->media('scene');
        $tile = $this->media('tile-1');
        $cell = $this->media('cell-1');
        $card = $this->media('card-1');
        $ring = $this->product(['title' => 'Rose Ring']);
        $this->necklace();
        $sec = fn (string $id, string $type, array $settings) => ['id' => $id, 'type' => $type, 'enabled' => true, 'settings' => $settings];

        return [
            'settings' => ['colors' => ['primary' => '#B08A78']],
            'sections' => [
                $sec('ss', 'slideshow', [
                    'slide1_image' => $slide, 'slide1_heading' => 'Summer drop', 'slide1_text' => 'Light pieces', 'slide1_button' => 'Shop now', 'slide1_link' => '/collections/all',
                    'slide2_heading' => 'Second slide', 'slide2_text' => '', 'slide2_button' => 'Go', 'slide2_link' => '',
                    'slide3_heading' => '', 'autoplay' => true, 'interval' => 6,
                ]),
                $sec('ft', 'features', ['heading' => 'Why us', 'item1_title' => 'Free shipping', 'item1_text' => 'On every order',
                    'item2_title' => '', 'item2_text' => '', 'item3_title' => 'Gift wrap', 'item3_text' => 'Always free']),
                $sec('fq', 'faq', ['heading' => 'Questions', 'q1' => 'Is it real silver?', 'a1' => 'Yes, 925.', 'q2' => 'Do you ship abroad?', 'a2' => '',
                    'q3' => '', 'a3' => 'Orphan', 'q4' => 'Can I return it?', 'a4' => 'Within 30 days.', 'q5' => '']),
                $sec('tm', 'testimonials', ['heading' => 'Loved by many', 'quote1' => 'Beautiful ring', 'author1' => 'Ana', 'quote2' => 'Fast delivery', 'author2' => '', 'quote3' => '']),
                $sec('st', 'stats_band', ['heading' => 'In numbers', 'auto' => false, 'stat1_value' => '40+', 'stat1_label' => 'Countries',
                    'stat2_value' => '12k', 'stat2_label' => 'Customers', 'stat3_value' => '', 'stat3_label' => 'Empty', 'stat4_value' => '4.9', 'stat4_label' => 'Rating']),
                $sec('pl', 'press_logos', ['heading' => 'As seen in', 'quote' => 'A brand to watch', 'quote_source' => 'Vogue',
                    'name1' => 'Vogue', 'link1' => 'https://vogue.example.com', 'name2' => 'Elle', 'name3' => '', 'name4' => '', 'name5' => '', 'name6' => '']),
                $sec('hs', 'hotspots', ['heading' => 'Shop the look', 'image' => $scene, 'point1_product' => $ring, 'point1_x' => 70, 'point1_y' => 80,
                    'point2_product' => null, 'point3_product' => null]),
                $sec('gg', 'gift_guide', ['tile1_image' => $tile, 'tile1_label' => 'Under $50', 'tile1_sub' => 'Small joys', 'tile1_link' => '/collections/all',
                    'tile2_label' => 'For her', 'tile2_sub' => '', 'tile2_link' => '', 'tile3_label' => 'Birthdays', 'tile4_label' => '']),
                $sec('pg2', 'promo_grid', ['layout' => '2_equal', 'cell1_image' => $cell, 'cell1_heading' => 'Gold edit', 'cell1_button' => 'Shop', 'cell1_link' => '/collections/all',
                    'cell2_heading' => 'Silver', 'cell2_position' => 'center', 'cell3_heading' => 'Never shown']),
                $sec('pg3', 'promo_grid', ['layout' => '3_equal', 'cell1_heading' => 'One', 'cell2_heading' => '', 'cell3_heading' => 'Three', 'cell3_eyebrow' => 'New']),
                $sec('mt', 'materials', ['card1_image' => $card, 'card1_title' => '925 silver', 'card1_text' => 'Solid', 'card2_title' => 'Gold plated', 'card2_swatch' => '#C0A060',
                    'card2_link' => '/pages/care', 'card3_title' => '', 'card4_title' => 'Hypoallergenic']),
            ],
            'templates' => [
                'product' => [$sec('main', 'main_product', ['show_perks' => true])],
            ],
        ];
    }

    /** Normalized outer HTML of the element carrying data-section-id="$id" (whitespace collapsed, volatile bits removed). */
    private function sectionHtml(string $html, string $id): ?string
    {
        $doc = new \DOMDocument;
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        $node = (new \DOMXPath($doc))->query('//*[@data-section-id="'.$id.'"]')->item(0);

        return $node ? self::normalize($doc->saveHTML($node)) : null;
    }

    public static function normalize(string $html): string
    {
        $html = preg_replace('/<!--.*?-->/s', '', $html);
        $html = preg_replace('/\s(data-block-id|data-init)(="[^"]*")?/', '', $html);
        $html = preg_replace('/name="_token" value="[^"]*"/', 'name="_token" value=""', $html);
        // libxml2 before 2.14 writes an attribute holding " in single quotes; 2.14+ writes "…&quot;…". Compare in the newer form.
        $html = preg_replace_callback("/=\'([^\'<>]*)\'/", fn ($m) => '="'.str_replace('"', '&quot;', $m[1]).'"', $html);
        $html = preg_replace('/\s+/', ' ', $html);
        $html = preg_replace('/>\s+</', '><', $html);

        return trim($html);
    }

    private function legacyRender(): array
    {
        $this->publishRaw($this->legacyHome());
        $home = $this->home();
        $out = [];
        foreach (['ss', 'ft', 'fq', 'tm', 'st', 'pl', 'hs', 'gg', 'pg2', 'pg3', 'mt'] as $id) {
            $out[$id] = $this->sectionHtml($home, $id);
        }
        $out['product-perks-on'] = $this->sectionHtml($this->front()->get(self::HOST.'/products/rose-ring')->assertOk()->getContent(), 'main');
        $out['product-options'] = $this->sectionHtml($this->front()->get(self::HOST.'/products/butterfly-necklace')->assertOk()->getContent(), 'main');

        $row = app(ThemeService::class)->liveRow(Store::findOrFail($this->a['store_id']));
        $c = $row->published;
        $c['templates']['product'][0]['settings']['show_perks'] = false;
        $row->forceFill(['published' => $c, 'draft' => $c])->save();
        $out['product-perks-off'] = $this->sectionHtml($this->front()->get(self::HOST.'/products/rose-ring')->assertOk()->getContent(), 'main');
        $out['product-options-perks-off'] = $this->sectionHtml($this->front()->get(self::HOST.'/products/butterfly-necklace')->assertOk()->getContent(), 'main');

        return $out;
    }

    public function test_legacy_configs_render_exactly_as_the_golden_snapshots(): void
    {
        $rendered = $this->legacyRender();
        foreach ($rendered as $name => $html) {
            $file = self::GOLDEN."/$name.html";
            if (getenv('LUMEE_WRITE_GOLDEN')) {
                @mkdir(self::GOLDEN, 0777, true);
                file_put_contents($file, $html ?? '');

                continue;
            }
            $this->assertFileExists($file);
            $this->assertSame(self::normalize((string) file_get_contents($file)), (string) $html, "Section $name changed");
        }
    }

    // ── Blocks, regions, new sections ───────────────────────────────────────────────────────────

    /** A section with its field defaults; $blocks = [[type, settings, id], …] (null = the type's default blocks). */
    private function section(array $d, string $type, array $settings = [], string $id = '', ?array $blocks = null): array
    {
        $def = $d['schema']['sections'][$type];
        $values = array_map(fn ($f) => $f['default'] ?? null, array_filter($def['fields'], fn ($f) => ! in_array($f['type'], ['header', 'paragraph'], true)));
        $out = ['id' => $id ?: $type.'-t', 'type' => $type, 'enabled' => true, 'settings' => [...$values, ...$settings]];
        if ($blocks !== null) {
            $out['blocks'] = array_map(fn ($b) => ['id' => $b[2], 'type' => $b[0], 'enabled' => $b[3] ?? true, 'settings' => $b[1]], $blocks);
        }

        return $out;
    }

    private function assertNoHan(string $html, string $where = ''): void
    {
        $this->assertDoesNotMatchRegularExpression('/\p{sc=Han}/u', $html, "Chinese in $where");
    }

    public function test_blocks_render_in_order_hidden_ones_are_left_out_and_carry_their_ids(): void
    {
        $d = $this->editor();
        $c = $d['config'];
        $c['sections'] = [
            $this->section($d, 'faq', ['heading' => 'Questions'], 'fq', [
                ['question', ['question' => 'Second question', 'answer' => 'B'], 'question-b'],
                ['question', ['question' => 'Hidden question', 'answer' => 'H'], 'question-h', false],
                ['question', ['question' => 'First question', 'answer' => 'A'], 'question-a'],
            ]),
            $this->section($d, 'features', ['heading' => 'Why us'], 'ft', [
                ['feature', ['title' => 'One', 'text' => 'x'], 'feature-1'], ['feature', ['title' => 'Two', 'text' => 'y'], 'feature-2'],
                ['feature', ['title' => 'Three', 'text' => 'z'], 'feature-3'], ['feature', ['title' => 'Four', 'text' => 'w'], 'feature-4'],
            ]),
            $this->section($d, 'stats_band', ['auto' => false], 'st', [['stat', ['value' => '99%', 'label' => 'Happy'], 'stat-x']]),
        ];
        $r = $this->saveAndPublish($d, $c);
        $this->assertSame(['question-b', 'question-h', 'question-a'], array_column($r['config']['sections'][0]['blocks'], 'id'));

        $html = $this->home();
        $this->assertLessThan(strpos($html, 'First question'), strpos($html, 'Second question'));
        $this->assertStringNotContainsString('Hidden question', $html);
        $this->assertStringContainsString('data-block-id="question-b"', $html);
        $this->assertStringContainsString('data-block-id="feature-4"', $html);   // more than the old three
        $this->assertStringContainsString('<div class="stat" data-block-id="stat-x"><dt>Happy</dt><dd class="display">99%</dd></div>', $html);
        foreach (['fq', 'ft', 'st'] as $id) {
            $this->assertStringContainsString('data-section-id="'.$id.'"', $html);
        }
        // Outside the editor: no preview markers
        $this->assertStringNotContainsString('<!--lumee:section:', $html);
        $this->assertStringNotContainsString('data-blk=', $html);
        $this->assertNoHan($html, 'home');
    }

    public function test_product_info_blocks_custom_text_accordion_and_gallery_layouts(): void
    {
        $this->necklace();
        $d = $this->editor();
        $c = $d['config'];
        $c['templates']['product'] = [$this->section($d, 'main_product', ['gallery_layout' => 'thumbs_left'], 'main', [
            ['title', ['show_eyebrow' => false, 'show_rating' => true], 'title-1'],
            ['description', [], 'description-1'],
            ['price', [], 'price-1'],
            ['buy_buttons', [], 'buy_buttons-1'],
            ['custom_text', ['text' => '<p>Made in <strong>Lisbon</strong></p><script>alert(1)</script>', 'style' => 'boxed'], 'custom_text-1'],
            ['variant_picker', [], 'variant_picker-1'],
            ['accordion', ['heading' => 'Details', 'source' => 'description', 'open' => true], 'accordion-1'],
            ['accordion', ['heading' => 'Care', 'source' => 'custom', 'content' => '<p>Keep it dry.</p>'], 'accordion-2'],
            ['perks', [], 'perks-1', false],
        ])];
        $this->saveAndPublish($d, $c);

        $html = $this->front()->get(self::HOST.'/products/butterfly-necklace')->assertOk()->getContent();
        $this->assertStringContainsString('class="wrap pdp gl-thumbs_left"', $html);
        $this->assertStringNotContainsString('<div class="eyebrow"', $html);   // eyebrow off
        $this->assertStringContainsString('<div class="pdp-text boxed" data-block-id="custom_text-1"><p>Made in <strong>Lisbon</strong></p></div>', $html);
        $this->assertStringNotContainsString('alert(1)', $html);
        $this->assertMatchesRegularExpression('~<details class="pdp-acc" data-block-id="accordion-1"\s+open\s*>\s*<summary>Details~', $html);
        $this->assertMatchesRegularExpression('~accordion-1.*?<div class="pdp-acc-body"><p>Hand-finished <strong>butterfly</strong> pendant.</p></div>~s', $html);
        $this->assertStringContainsString('<p>Keep it dry.</p>', $html);
        $this->assertStringContainsString('<div class="desc in-place" data-block-id="description-1">', $html);
        $this->assertStringNotContainsString('class="perks"', $html);   // hidden
        // Description, then price, then the buy form, then the picker (apart from the buttons, its fields join the form)
        $this->assertLessThan(strpos($html, 'id="price"'), strpos($html, 'desc in-place'));
        $this->assertLessThan(strpos($html, 'data-option="Material"'), strpos($html, 'id="buy"'));
        $this->assertStringContainsString('<input form="buy" type="radio" name="opt_0"', $html);
        $this->assertStringContainsString('<select form="buy" name="variant_id" class="field variant-select"', $html);
        $this->assertSame(1, substr_count($html, 'id="buy"'));

        // Stacked gallery
        $c['templates']['product'][0]['settings']['gallery_layout'] = 'stacked';
        $this->saveAndPublish($d, $c);
        $html = $this->front()->get(self::HOST.'/products/butterfly-necklace')->assertOk()->getContent();
        $this->assertStringContainsString('class="wrap pdp gl-stacked"', $html);
        $this->assertSame(2, substr_count($html, 'data-lb-key="'));
        $this->assertNoHan($html, 'product');
    }

    public function test_complete_the_look_lists_other_products_with_quick_add(): void
    {
        $this->product(['title' => 'Pearl Studs', 'price' => 30]);
        $this->product(['title' => 'Rose Ring']);
        $d = $this->editor();
        $c = $d['config'];
        $c['settings']['cards']['quick_add'] = true;
        $c['templates']['product'] = [$this->section($d, 'main_product', [], 'main', [
            ['title', [], 'title-1'], ['price', [], 'price-1'], ['variant_picker', [], 'variant_picker-1'], ['buy_buttons', [], 'buy_buttons-1'],
            ['complementary', ['heading' => 'Complete the look', 'limit' => 2], 'complementary-1'],
        ])];
        $this->saveAndPublish($d, $c);
        $html = $this->front()->get(self::HOST.'/products/rose-ring')->assertOk()->getContent();
        $this->assertStringContainsString('<div class="pdp-cmp" data-block-id="complementary-1">', $html);
        $this->assertStringContainsString('Pearl Studs', $html);
        $this->assertMatchesRegularExpression('~class="qa-btn qa-compact" data-qa-variant="\d+"~', $html);
    }

    public function test_featured_product_and_custom_html_sections(): void
    {
        $d = $this->editor();
        $c = $d['config'];
        $c['sections'] = [
            $this->section($d, 'featured_product', ['eyebrow' => 'Spotlight', 'layout' => 'image_right', 'button_label' => 'Add it'], 'fp'),
            $this->section($d, 'custom_html', ['html' => '<div class="promo"><h3>Hello</h3><img src="https://cdn.example.com/a.jpg" alt="A" onerror="alert(1)"><script>alert(2)</script><iframe src="https://evil.example.com/x"></iframe></div>'], 'ch'),
            $this->section($d, 'custom_html', ['html' => ''], 'ch-empty'),
        ];
        $this->saveAndPublish($d, $c);

        // No product yet: the featured product block shows nothing
        $html = $this->home();
        $this->assertStringNotContainsString('data-section-id="fp"', $html);
        $this->assertStringContainsString('<div class="wrap custom-html" data-section-id="ch"><div class="promo"><h3>Hello</h3><img src="https://cdn.example.com/a.jpg" alt="A">', $html);
        $this->assertStringNotContainsString('alert(', $html);
        $this->assertStringNotContainsString('evil.example.com', $html);
        $this->assertStringNotContainsString('data-section-id="ch-empty"', $html);

        // The newest product is featured until one is chosen
        $this->product(['title' => 'Rose Ring', 'description' => '<p>Solid rose gold.</p>']);
        $pick = $this->product(['title' => 'Gold Hoops']);
        $html = $this->home();
        $this->assertStringContainsString('data-section-id="fp"', $html);
        $this->assertStringContainsString('class="wrap fpd reverse"', $html);
        $this->assertStringContainsString('Spotlight', $html);
        $this->assertStringContainsString('>Add it</button>', $html);

        $c['sections'][0]['settings']['featured_product'] = $pick;
        $c['sections'][0]['settings']['show_description'] = false;
        $this->saveAndPublish($d, $c);
        $html = $this->home();
        $this->assertMatchesRegularExpression('~class="display fpd-title"><a href="/products/gold-hoops">Gold Hoops</a>~', $html);
        $this->assertStringContainsString('<form method="post" action="/cart/add" class="fpd-form">', $html);
        $this->assertNoHan($html, 'home');
    }

    public function test_testimonials_from_real_reviews_with_fallback_and_new_layouts(): void
    {
        $ring = $this->product(['title' => 'Rose Ring']);
        $d = $this->editor();
        $c = $d['config'];
        $c['sections'] = [$this->section($d, 'testimonials', ['heading' => 'Loved', 'source' => 'reviews', 'min_rating' => '5', 'limit' => 6, 'layout' => 'photo_cards'], 'tm', [
            ['quote', ['quote' => 'Manual quote', 'author' => 'Mia', 'rating' => '4'], 'quote-1'],
        ])];
        $this->saveAndPublish($d, $c);

        // No reviews yet: the quote blocks
        $html = $this->home();
        $this->assertStringContainsString('Manual quote', $html);
        $this->assertStringContainsString('class="section testimonials-section tm-photo_cards"', $html);
        $this->assertStringContainsString('★★★★☆', $html);

        \App\Models\ProductReview::withoutGlobalScope('store')->forceCreate(['store_id' => $this->a['store_id'], 'product_id' => $ring, 'author' => 'Ana Lopez', 'rating' => 5,
            'body' => 'Wear it every day', 'status' => 'published', 'images' => [['url' => 'https://img.example.com/r1.jpg']]]);
        \App\Models\ProductReview::withoutGlobalScope('store')->forceCreate(['store_id' => $this->a['store_id'], 'product_id' => $ring, 'author' => 'Bo', 'rating' => 3,
            'body' => 'Just fine', 'status' => 'published']);
        \App\Models\ProductReview::withoutGlobalScope('store')->forceCreate(['store_id' => $this->a['store_id'], 'product_id' => $ring, 'author' => 'Cy', 'rating' => 5,
            'body' => 'Not yet approved', 'status' => 'pending']);
        $html = $this->home();
        $this->assertStringContainsString('Wear it every day', $html);
        $this->assertStringContainsString('Ana L.', $html);
        $this->assertStringContainsString('https://img.example.com/r1.jpg', $html);
        $this->assertStringContainsString('href="/products/rose-ring">Rose Ring</a>', $html);
        $this->assertStringNotContainsString('Just fine', $html);
        $this->assertStringNotContainsString('Not yet approved', $html);
        $this->assertStringNotContainsString('Manual quote', $html);

        // Quote carousel
        $c['sections'][0]['settings']['layout'] = 'quote_carousel';
        $this->saveAndPublish($d, $c);
        $html = $this->home();
        $this->assertStringContainsString('class="tm-carousel"', $html);
        $this->assertStringContainsString('aria-label="5 out of 5 stars"', $html);
        $this->assertNoHan($html, 'home');
    }

    public function test_mega_menu_for_a_matching_menu_title_and_footer_region_columns(): void
    {
        $this->as()->putJson('/api/admin/menus/main', ['items' => [
            ['id' => 'm1', 'title' => 'Shop', 'type' => 'url', 'url' => '/collections/all', 'children' => [
                ['id' => 'm1a', 'title' => 'Rings', 'type' => 'url', 'url' => '/collections/rings', 'children' => []],
                ['id' => 'm1b', 'title' => 'Earrings', 'type' => 'url', 'url' => '/collections/earrings', 'children' => []],
            ]],
            ['id' => 'm2', 'title' => 'About', 'type' => 'url', 'url' => '/pages/about', 'children' => [
                ['id' => 'm2a', 'title' => 'Our story', 'type' => 'url', 'url' => '/pages/story', 'children' => []],
            ]],
        ]])->assertOk();
        $tile = $this->media('mega', ['alt' => 'Gold hoops on a model', 'focal_x' => 30, 'focal_y' => 70]);
        $d = $this->editor();
        $c = $d['config'];
        $c['settings']['footer']['layout'] = 'columns';
        $c['regions'] = [
            'header' => ['blocks' => [['id' => 'mega_menu-1', 'type' => 'mega_menu', 'enabled' => true, 'settings' => [
                'menu_title' => ' shop ', 'image' => $tile, 'image_link' => '/collections/new', 'image_caption' => 'New in',
                'promo_heading' => 'Gift wrapping', 'promo_text' => 'Free on every order', 'promo_button' => 'Learn more', 'promo_link' => '/pages/gifts',
            ]]]],
            'footer' => ['blocks' => [
                ['id' => 'text-1', 'type' => 'text', 'enabled' => true, 'settings' => ['heading' => 'Visit us', 'text' => '<p>12 Rue <strong>Royale</strong></p><script>x()</script>']],
                ['id' => 'image-1', 'type' => 'image', 'enabled' => true, 'settings' => ['image' => $tile, 'link' => '/pages/atelier', 'caption' => 'The atelier']],
                ['id' => 'text-2', 'type' => 'text', 'enabled' => false, 'settings' => ['heading' => 'Hidden column', 'text' => '<p>no</p>']],
            ]],
        ];
        $this->saveAndPublish($d, $c);

        $html = $this->home();
        $this->assertStringContainsString('<div class="has-sub has-mega" data-block-id="mega_menu-1">', $html);
        $this->assertStringContainsString('aria-expanded="false" aria-controls="mega-mega_menu-1"', $html);
        $this->assertStringContainsString('Gift wrapping', $html);
        $this->assertStringContainsString('alt="Gold hoops on a model"', $html);
        $this->assertStringContainsString('style="object-position:30% 70%"', $html);
        $this->assertStringContainsString('<li class="dm-mega" data-block-id="mega_menu-1">', $html);   // phone accordion
        $this->assertStringContainsString('<div class="has-sub">', $html);   // "About" keeps the plain dropdown

        $this->assertStringContainsString('<details class="fcol fcol-extra" data-block-id="text-1" open>', $html);
        $this->assertStringContainsString('<p>12 Rue <strong>Royale</strong></p>', $html);
        $this->assertStringNotContainsString('x()', $html);
        $this->assertStringContainsString('The atelier', $html);
        $this->assertStringNotContainsString('Hidden column', $html);
        $this->assertStringContainsString('<header class="site" data-section-id="header">', $html);
        $this->assertStringContainsString('data-section-id="footer"', $html);
        $this->assertNoHan($html, 'home');

        // Centred footer: the region blocks sit in a row under the links
        $c['settings']['footer']['layout'] = 'centered';
        $this->saveAndPublish($d, $c);
        $this->assertStringContainsString('<div class="footer-extra"><div class="fx-col" data-block-id="text-1">', preg_replace('/>\s+</', '><', $this->home()));
    }

    public function test_one_section_header_or_footer_alone_for_the_editor_preview(): void
    {
        $d = $this->editor();
        $c = $d['config'];
        $c['sections'] = [
            $this->section($d, 'faq', ['heading' => 'Questions', 'custom_css' => 'h2 { color: red } </style><script>alert(1)</script>'], 'fq', [['question', ['question' => 'Real silver?', 'answer' => 'Yes'], 'question-1']]),
            $this->section($d, 'rich_text', ['heading' => 'Our story'], 'rt'),
        ];
        $c['settings']['custom'] = ['css' => 'body { letter-spacing: .01em } </style><script>alert(2)</script>'];
        $this->as()->putJson('/api/admin/theme', [...$c, 'id' => $d['id']])->assertOk();
        $url = $this->editor()['places'][0]['preview_url'];
        $path = parse_url($url, PHP_URL_PATH) ?: '/';
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $base = self::HOST.$path.'?_preview='.urlencode($q['_preview']);

        $full = $this->front()->get($base)->assertOk()->getContent();
        $this->assertStringContainsString('<!--lumee:section:fq-->', $full);
        $this->assertStringContainsString('<!--lumee:section:header-->', $full);
        $this->assertStringContainsString('data-blk="fq"', $full);
        $this->assertMatchesRegularExpression('~<style id="lumee-custom-css">[^<]*letter-spacing~', $full);
        $this->assertStringNotContainsString('alert(', $full);

        $one = $this->front()->get($base.'&_section=fq')->assertOk()->assertHeader('X-Lumee-Section', 'fq');
        $this->assertStringContainsString('no-store', (string) $one->headers->get('Cache-Control'));
        $html = $one->getContent();
        $this->assertStringContainsString('Real silver?', $html);
        $this->assertStringNotContainsString('Our story', $html);
        $this->assertStringNotContainsString('<header', $html);
        $this->assertMatchesRegularExpression('~<style data-section-css="fq">[^<]*\[data-section-id="fq"\] h2~', $html);

        $header = $this->front()->get($base.'&_section=header')->assertOk()->getContent();
        $this->assertStringContainsString('<header class="site" data-section-id="header">', $header);
        $this->assertStringNotContainsString('Real silver?', $header);
        $footer = $this->front()->get($base.'&_section=footer')->assertOk()->getContent();
        $this->assertStringContainsString('data-section-id="footer"', $footer);
        $this->assertStringNotContainsString('<header', $footer);
        $this->front()->get($base.'&_section=nope')->assertNotFound();

        // Without a valid preview token the parameter means nothing
        $this->front()->get(self::HOST.'/?_section=fq')->assertOk()->assertSee('<html', false);
    }

    public function test_theme_images_use_the_media_library_alt_and_focal_point(): void
    {
        $img = $this->media('hero', ['alt' => 'Model wearing hoops', 'focal_x' => 20, 'focal_y' => 35, 'focal_mobile_x' => 60, 'focal_mobile_y' => 40]);
        $plain = $this->media('plain');
        $d = $this->editor();
        $c = $d['config'];
        $c['sections'] = [
            $this->section($d, 'slideshow', [], 'ss', [['slide', ['image' => $img, 'heading' => 'Drop'], 'slide-1'], ['slide', ['image' => $plain, 'heading' => 'Two'], 'slide-2']]),
            $this->section($d, 'image_text', ['image' => $img], 'it'),
        ];
        $this->saveAndPublish($d, $c);
        $html = $this->home();
        $this->assertSame(2, preg_match_all('~alt="Model wearing hoops"\s+style="object-position:20% 35%;--focal-m:60% 40%"~', $html));
        $this->assertMatchesRegularExpression('~plain\.jpg[^>]*alt=""~', $html);   // decorative, no alt set
        $this->assertStringContainsString('[style*="--focal-m"] { object-position: var(--focal-m) !important; }', $html);
        $this->assertSame(0, preg_match('~<img(?![^>]*\balt=)[^>]*>~', $html), 'every picture has an alt attribute');
    }
}
