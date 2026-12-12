<?php

namespace Tests\Feature;

use App\Models\Menu;
use App\Models\Page;
use App\Models\StoreTheme;
use App\Themes\ThemePresets;
use App\Themes\ThemeService;
use App\Themes\ThemeSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Templates as complete shops: site settings, product / collection / cart pages, standard pages and menus. */
class ThemeSiteTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://shop-a.lumee.localhost';

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lumee.media_disk'));
        $res = $this->postJson('/api/admin/auth/register', [
            'name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A',
        ])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
    }

    private function as(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id']]);
    }

    private function shopper(): static
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this;
    }

    public function test_every_preset_is_a_complete_site(): void
    {
        $this->assertArrayHasKey('default', config('theme_presets.site'));
        foreach (config('theme_presets.site') as $industry => $site) {
            $this->assertDoesNotMatchRegularExpression('/\p{Han}/u', json_encode($site, JSON_UNESCAPED_UNICODE), $industry);   // shown to shoppers
        }

        foreach (config('theme_presets.presets') as $key => $p) {
            $config = app(ThemePresets::class)->config($key);
            // One sign-up form at the bottom of the home page: the home block when there is one, else the footer's
            $signup = ! in_array('newsletter', array_column($p['sections'], 0), true);
            foreach (['footer.layout' => 'columns', 'footer.show_newsletter' => $signup, 'cart.type' => 'drawer', 'header.search_style' => 'overlay'] as $path => $value) {
                [$g, $f] = explode('.', $path);
                $this->assertSame($p['settings'][$g][$f] ?? $value, $config['settings'][$g][$f], "$key: $path");
            }

            $product = array_column($config['templates']['product'], 'type');
            $this->assertSame('main_product', $product[0], $key);
            $this->assertLessThan(array_search('product_specs', $product, true), array_search('features', $product, true), $key);
            $this->assertLessThan(array_search('frequently_bought', $product, true), array_search('faq', $product, true), $key);
            $this->assertSame('features', last(array_column($config['templates']['collection'], 'type')), $key);
            $this->assertSame('features', last(array_column($config['templates']['cart'], 'type')), $key);

            // The industry's own copy, and ids that are unique across the whole config
            $site = config('theme_presets.site.'.ThemePresets::stockIndustry($key));   // a scene preset uses the copy of the industry it borrows
            $this->assertNotNull($site, $key);
            $faq = collect($config['templates']['product'])->firstWhere('type', 'faq');
            $this->assertSame($site['faq']['q1'], $faq['blocks'][0]['settings']['question'], $key);
            $this->assertCount(3, $faq['blocks'], $key);
            $promise = collect($config['templates']['cart'])->firstWhere('type', 'features');
            $this->assertSame($site['promise']['item3_title'], $promise['blocks'][2]['settings']['title'], $key);
            $ids = array_column(ThemeService::allSections($config), 'id');
            $this->assertSame(count($ids), count(array_unique($ids)), $key);

            // Stable: cleaning it again changes nothing
            $this->assertEquals($config['templates'], app(ThemeService::class)->sanitize($p['theme'], $config, checkMedia: false)['templates'], $key);
        }
    }

    public function test_using_a_template_with_site_makes_pages_and_menus(): void
    {
        $this->as()->postJson('/api/admin/themes', ['preset' => 'fine_gold', 'samples' => true, 'site' => true, 'primary' => '#0a5c3f'])->assertCreated();

        $row = StoreTheme::withoutGlobalScopes()->latest('id')->first();
        $this->assertSame('#0A5C3F', $row->draft['settings']['colors']['primary']);

        $pages = Page::withoutGlobalScopes()->where('store_id', $this->a['store_id'])->get()->keyBy('handle');
        $this->assertEqualsCanonicalizing(ThemeSite::PAGES, $pages->keys()->all());
        $this->assertTrue($pages->every(fn ($p) => (bool) $p->published));
        $this->assertStringContainsString('Shop A', $pages['about-us']->body);
        $this->assertStringNotContainsString('{store}', $pages->pluck('body')->implode(' '));

        $menus = Menu::withoutGlobalScopes()->where('store_id', $this->a['store_id'])->get()->keyBy('handle');
        $main = $menus['main']->items;
        $this->assertSame(['Home', 'Shop', 'About', 'Contact'], array_column($main, 'title'));
        $this->assertSame(['Earrings', 'Necklaces', 'Rings', 'Bracelets', 'Shop All'], array_column($main[1]['children'], 'title'));   // the sample collections
        $footer = $menus['footer']->items;
        $this->assertSame(['Shop', 'Help', 'Company'], array_column($footer, 'title'));
        $this->assertSame(['FAQ', 'Shipping', 'Returns', 'Contact Us'], array_column($footer[1]['children'], 'title'));

        // The storefront: pages open, and the header links them
        $home = $this->shopper()->get(self::HOST.'/')->assertOk();
        $home->assertSee('/pages/about-us', false)->assertSee('/pages/contact-us', false);
        $this->shopper()->get(self::HOST.'/pages/contact-us')->assertOk()->assertSee('love to hear from you');
        $this->shopper()->get(self::HOST.'/pages/faq')->assertOk();

        // With the template's design, the footer is in columns with the help links
        $token = app(ThemeService::class)->previewToken(\App\Models\Store::findOrFail($this->a['store_id']), 'r'.$row->id);
        $this->shopper()->get(self::HOST.'/?_preview='.$token)->assertOk()->assertSee('footer-columns', false)->assertSee('/pages/shipping-policy', false);
        // … and the product page carries the industry's promise and questions
        $handle = \App\Models\Product::withoutGlobalScopes()->value('handle');
        $this->shopper()->get(self::HOST.'/products/'.$handle.'?_preview='.$token)->assertOk()->assertSee('Will it tarnish?')->assertSee('1-Year Warranty');
    }

    public function test_site_setup_never_overwrites(): void
    {
        $this->as()->postJson('/api/admin/pages', ['title' => 'Our FAQ', 'handle' => 'faq', 'body' => 'Mine', 'published' => true])->assertCreated();
        $main = collect($this->as()->getJson('/api/admin/menus')->assertOk()['data'])->firstWhere('handle', 'main');
        $this->as()->putJson('/api/admin/menus/main', ['items' => [...$main['items'], ['title' => 'Sale', 'type' => 'url', 'url' => '/collections/sale']]])->assertOk();

        $this->as()->postJson('/api/admin/themes', ['preset' => 'fine_gold', 'site' => true])->assertCreated();

        $this->assertSame('Mine', Page::withoutGlobalScopes()->where('handle', 'faq')->sole()->body);
        $this->assertSame(count(ThemeSite::PAGES), Page::withoutGlobalScopes()->count());
        $menus = Menu::withoutGlobalScopes()->get()->keyBy('handle');
        $this->assertSame('Sale', last($menus['main']->items)['title']);          // edited: kept
        $this->assertSame(['Shop', 'Help', 'Company'], array_column($menus['footer']->items, 'title'));   // still the starting one: set

        // A second template: nothing new
        $this->as()->postJson('/api/admin/themes', ['preset' => 'silver_minimal', 'site' => true])->assertCreated();
        $this->assertSame(count(ThemeSite::PAGES), Page::withoutGlobalScopes()->count());

        // Without "site" nothing is made, and a bad colour is refused
        $this->as()->postJson('/api/admin/themes', ['preset' => 'fine_gold', 'primary' => 'red'])->assertStatus(422);
    }
}
