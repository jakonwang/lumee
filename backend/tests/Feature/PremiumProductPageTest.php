<?php

namespace Tests\Feature;

use App\Catalog\Swatches;
use App\Models\Product;
use App\Models\Store;
use App\Tenancy\CurrentStore;
use App\Themes\SectionData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** 高级商品页: full-screen viewer, swipe gallery, colour swatches (page + cards), sticky buy bar, brand-story blocks. */
class PremiumProductPageTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://shop-a.lumee.localhost';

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

    private function colourProduct(): int
    {
        Storage::fake(config('lumee.media_disk'));
        $img = fn ($n) => $this->as()->post('/api/admin/uploads/images', ['file' => UploadedFile::fake()->image("$n.jpg", 800, 1000)])->assertCreated()->json('data.id');
        [$gold, $silver, $extra] = [$img('gold'), $img('silver'), $img('extra')];

        return $this->as()->postJson('/api/admin/products', [
            'title' => 'Twist Ring', 'status' => 'active', 'images' => [['id' => $gold], ['id' => $silver], ['id' => $extra]],
            'options' => [['name' => 'Color', 'values' => ['Gold', 'Silver', 'Rose']], ['name' => 'Size', 'values' => ['6', '7']]],
            'variants' => [
                ['options' => ['Color' => 'Gold', 'Size' => '6'], 'price' => 59, 'inventory' => 3, 'image_id' => $gold],
                ['options' => ['Color' => 'Gold', 'Size' => '7'], 'price' => 59, 'inventory' => 3, 'image_id' => $gold],
                ['options' => ['Color' => 'Silver', 'Size' => '6'], 'price' => 49, 'inventory' => 0, 'image_id' => $silver],
                ['options' => ['Color' => 'Rose', 'Size' => '6'], 'price' => 54, 'inventory' => 2],
            ],
        ])->assertCreated()->json('data.id');
    }

    public function test_product_page_has_viewer_swipe_gallery_swatches_and_sticky_bar(): void
    {
        $id = $this->colourProduct();
        $handle = Product::withoutGlobalScopes()->find($id)->handle;
        $this->flushHeaders();
        $html = $this->get(self::HOST."/products/{$handle}")->assertOk()->getContent();

        $this->assertStringContainsString('<dialog class="lb" id="lb"', $html);
        $this->assertSame(3, substr_count($html, 'data-index="'));   // every still in the phone swipe gallery
        $this->assertStringContainsString('id="sticky-buy"', $html);
        $this->assertStringContainsString('data-open-lb', $html);
        // Gold and Silver have pictures → round swatches; Rose has none → a text pill
        $this->assertSame(2, substr_count($html, 'class="pill swatch"'));
        $this->assertMatchesRegularExpression('#<label class="pill">\s*<input type="radio" name="opt_0" value="Rose"#', $html);
        $this->assertStringContainsString('class="opt opt-swatch" data-option="Color"', $html);
        $this->assertStringNotContainsString('class="opt opt-swatch" data-option="Size"', $html);
    }

    public function test_cards_get_colour_dots_and_option_names_in_other_languages_count(): void
    {
        $id = $this->colourProduct();
        $plain = $this->as()->postJson('/api/admin/products', ['title' => 'Plain', 'price' => 5, 'inventory' => 1, 'status' => 'active'])->json('data.id');
        app(CurrentStore::class)->set(Store::find($this->a['store_id']));
        $cards = Swatches::forCards(Product::whereIn('id', [$id, $plain])->get());
        $this->assertSame([$id], array_keys($cards));
        $this->assertSame(['Gold', 'Silver'], array_column($cards[$id], 'value'));

        foreach (['Colour', '颜色', 'Farbe', 'Couleur', 'Metal color', 'カラー'] as $name) {
            $this->assertTrue(Swatches::isColor($name), $name);
        }
        foreach (['Size', 'Material', 'Length'] as $name) {
            $this->assertFalse(Swatches::isColor($name), $name);
        }

        $this->flushHeaders();
        $this->get(self::HOST.'/collections/all')->assertOk()->assertSee('class="sw-dot"', false);
    }

    public function test_brand_story_blocks_render_and_stats_never_invent_numbers(): void
    {
        $id = $this->colourProduct();
        $this->as()->putJson("/api/admin/products/{$id}", ['certifications' => ['CE', 'ISO9001']])->assertOk();
        app(CurrentStore::class)->set(Store::find($this->a['store_id']));
        $data = new SectionData();
        $this->assertSame(['CE', 'ISO 9001', 'SGS Tested'], $data->certifications('both', "SGS Tested\n\nCE"));
        $this->assertSame(['SGS Tested'], $data->certifications('manual', 'SGS Tested'));
        // A new store has no real figures worth showing
        $this->assertSame([null, null, null], array_column($data->storeStats(), 'value'));

        $schema = app(\App\Themes\ThemeService::class)->schema('aurora');
        foreach (['brand_story', 'stats_band', 'certifications_bar', 'press_logos'] as $type) {
            $this->assertContains('home', $schema['sections'][$type]['on'], $type);
            $new = app(\App\Themes\ThemeService::class)->newSection('aurora', $type, 'x');
            $settings = $new['settings'];
            if ($type === 'press_logos') {
                $this->assertSame('', trim(view('themes.aurora.sections.press_logos', ['section' => ['id' => 'x'], 's' => $settings,
                    'theme' => app(\App\Themes\ThemeService::class)->resolve(Store::find($this->a['store_id']))])->render()));   // nothing to show yet
                $new['blocks'] = [['id' => 'logo-1', 'type' => 'logo', 'enabled' => true, 'settings' => ['name' => 'Vogue']]];
            }
            $html = view('themes.aurora.sections.'.$type, [
                'section' => ['id' => 'x', 'type' => $type, 'blocks' => $new['blocks']], 's' => $settings,
                'theme' => app(\App\Themes\ThemeService::class)->resolve(Store::find($this->a['store_id'])),
            ])->render();
            $this->assertStringContainsString('data-section-id="x"', $html, $type);
        }
    }

    public function test_sections_with_nothing_chosen_show_no_placeholder_or_admin_hint_to_shoppers(): void
    {
        app(CurrentStore::class)->set(Store::find($this->a['store_id']));
        $themes = app(\App\Themes\ThemeService::class);
        $theme = $themes->resolve(Store::find($this->a['store_id']));
        $this->assertFalse($theme->preview);
        foreach (['brand_story', 'image_text', 'collection_list'] as $type) {
            $s = $themes->newSection('aurora', $type, 'x')['settings'];
            $s['heading'] = 'Made to catch the light';
            $s['image'] = null;
            $html = view('themes.aurora.sections.'.$type, ['section' => ['id' => 'x', 'type' => $type], 's' => $s, 'theme' => $theme])->render();
            $this->assertStringNotContainsString('placeholder', $html, $type);
            $this->assertStringNotContainsString('in the admin', $html, $type);
        }
    }
}
