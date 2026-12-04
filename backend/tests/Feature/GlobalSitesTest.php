<?php

namespace Tests\Feature;

use App\Markets\GlobalSites;
use App\Markets\RegionalWholesale;
use App\Markets\SetupGlobalSites;
use App\Markets\TranslateMarketProducts;
use App\Models\Lead;
use App\Models\Market;
use App\Models\MarketProductExclusion;
use App\Models\OutreachEnrollment;
use App\Models\OutreachSequence;
use App\Models\ProductMarketFit;
use App\Models\Store;
use App\Models\StoreThemeMarket;
use App\Outreach\Sequencer;
use App\Tenancy\CurrentStore;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** One-click global sites, shoppers sent to their country's site, Thai/Indonesian storefronts, wholesale per region. */
class GlobalSitesTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://shop-a.lumee.localhost';

    private array $a;

    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();
        config(['lumee.storefront_scheme' => 'http', 'lumee.storefront_port' => null]);
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
        $this->productId = $this->as()->postJson('/api/admin/products', ['title' => 'Pearl Drop Earrings', 'price' => 40, 'inventory' => 5, 'status' => 'active'])->json('data.id');
        Http::fake(['open.er-api.com/*' => Http::response(['result' => 'success', 'rates' => [
            'USD' => 1, 'CAD' => 1.36, 'EUR' => 0.9, 'GBP' => 0.78, 'SGD' => 1.34, 'MYR' => 4.6, 'THB' => 35, 'IDR' => 15800, 'PHP' => 56, 'AED' => 3.67, 'SAR' => 3.75, 'MXN' => 20, 'BRL' => 5,
        ]])]);
        $this->artisan('lumee:exchange-rates')->assertSuccessful();
    }

    private function as(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json']);
    }

    private function front(): static
    {
        $this->flushHeaders();
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        $this->app['auth']->forgetGuards();
        $this->withoutMiddleware(ValidateCsrfToken::class);

        return $this;
    }

    private function store(): Store
    {
        return Store::find($this->a['store_id']);
    }

    /** Run the setup job now (the queue is sync in tests, but we call it directly to pass options). */
    private function runSetup(array $regions, array $options = []): void
    {
        (new SetupGlobalSites($this->a['store_id'], $regions, ['design' => true, 'publish' => true, 'translate' => false, 'wholesale' => true, ...$options]))
            ->handle(app(CurrentStore::class), app(GlobalSites::class));
    }

    public function test_one_click_makes_country_sites_with_their_language_currency_preset_and_design(): void
    {
        Queue::fake();   // lead searches started by the setup
        $this->as()->getJson('/api/admin/markets/global')->assertOk()->assertJsonPath('auto_switch', 'suggest')->assertJsonCount(5, 'regions');

        // Mexico already has a site: it is kept as it is
        $this->as()->postJson('/api/admin/markets', ['name' => 'Mexico', 'handle' => 'mx', 'countries' => ['MX'], 'currency' => 'MXN', 'default_locale' => 'es',
            'locales' => [], 'price_adjustment' => 10, 'rounding' => '0.99', 'exchange_rate' => null, 'enabled' => true])->assertCreated();

        $this->runSetup(['me', 'sea', 'latam'], ['auto_switch' => true]);

        $markets = Market::withoutGlobalScope('store')->where('store_id', $this->a['store_id'])->get()->keyBy('handle');
        $this->assertEqualsCanonicalizing(['mx', 'sg', 'my', 'th', 'id', 'vn', 'ph', 'ae', 'sa', 'br'], $markets->keys()->all());
        $this->assertSame(10.0, (float) $markets['mx']->price_adjustment);   // untouched

        $ae = $markets['ae'];
        $this->assertSame('AED', $ae->currency);
        $this->assertSame(['ar', 'en'], $ae->languages());
        $this->assertContains('KW', $ae->countries);
        $this->assertTrue($ae->enabled);
        $this->assertSame('me', $ae->settings['preset']);
        $this->assertTrue($ae->settings['cod']['enabled']);   // Gulf: cash on delivery on
        $this->assertSame('SAR', $markets['sa']->currency);
        $this->assertSame(['th', 'en'], $markets['th']->languages());
        $this->assertSame('1000', $markets['id']->rounding);
        // Vietnam: dong, Vietnamese first, prices rounded to the thousand
        $this->assertSame('VND', $markets['vn']->currency);
        $this->assertSame(['vi', 'en'], $markets['vn']->languages());
        $this->assertSame('1000', $markets['vn']->rounding);

        // Each new site has its own published design in the region's style, with the preset texts in its language
        $design = StoreThemeMarket::withoutGlobalScope('store')->where('market_id', $ae->id)->first();
        $this->assertNotNull($design->published_at);
        $this->assertStringContainsString('الدفع عند الاستلام', json_encode($design->published, JSON_UNESCAPED_UNICODE));

        // Wholesale: a sequence per site that adds that region's good leads
        $seq = OutreachSequence::withoutGlobalScope('store')->where('name', '批发开发 · '.$ae->name)->first();
        $this->assertSame(['AE', 'QA', 'KW', 'BH', 'OM'], $seq->auto['countries']);

        $status = $this->as()->getJson('/api/admin/markets/global')->assertOk()->assertJsonPath('status.status', 'done')->assertJsonPath('auto_switch', 'redirect');
        $this->assertSame(9, $status->json('status.made'));   // incl. Vietnam
        $this->assertTrue(collect($status->json('regions'))->firstWhere('key', 'me')['sites'][0]['exists']);

        // Running it again changes nothing
        $this->runSetup(['me']);
        $this->assertSame(10, Market::withoutGlobalScope('store')->where('store_id', $this->a['store_id'])->count());
    }

    public function test_products_that_dont_suit_a_country_are_kept_off_its_site(): void
    {
        Queue::fake();
        $this->runSetup(['eu'], ['design' => false, 'wholesale' => false]);
        $eu = Market::withoutGlobalScope('store')->where('handle', 'eu')->first();
        $fit = ProductMarketFit::withoutGlobalScope('store')->where('market_id', $eu->id)->where('product_id', $this->productId)->first();
        $this->assertNotNull($fit);   // every product is scored for the new sites
        $excluded = MarketProductExclusion::withoutGlobalScope('store')->where('market_id', $eu->id)->where('product_id', $this->productId)->exists();
        $this->assertSame($fit->score !== null && $fit->score < \App\Markets\MarketFit::DEFAULT_MIN, $excluded);   // off the site exactly when it doesn't fit

        // Turned off: everything stays on sale
        $this->runSetup(['sea'], ['design' => false, 'wholesale' => false, 'hide_unfit' => false]);
        $sg = Market::withoutGlobalScope('store')->where('handle', 'sg')->first();
        $this->assertFalse(MarketProductExclusion::withoutGlobalScope('store')->where('market_id', $sg->id)->exists());
    }

    public function test_shoppers_are_sent_to_their_country_site_when_turned_on(): void
    {
        Queue::fake();
        $this->runSetup(['me', 'us'], ['design' => false, 'wholesale' => false, 'auto_switch' => false]);

        // Suggest mode (default here): no redirect, the suggestion shows
        $this->front()->withHeader('CF-IPCountry', 'AE')->get(self::HOST.'/')->assertOk()->assertSee('mk-suggest', false);

        $this->as()->putJson('/api/admin/markets/auto-switch', ['mode' => 'redirect'])->assertOk()->assertJsonPath('auto_switch', 'redirect');

        // A shopper in the UAE opening a product page lands on the Arabic UAE site, and it's remembered
        $r = $this->front()->withHeaders(['CF-IPCountry' => 'AE', 'Accept-Language' => 'ar-AE,ar;q=0.9'])->get(self::HOST.'/products/pearl-drop-earrings?utm_source=ig');
        $r->assertRedirect(self::HOST.'/ar-ae/products/pearl-drop-earrings?utm_source=ig')->assertCookie('lumee_market_choice', 'ae', false);
        // An English browser gets the same site in English
        $this->front()->withHeaders(['CF-IPCountry' => 'KW', 'Accept-Language' => 'en-GB,en;q=0.9'])->get(self::HOST.'/')->assertRedirect(self::HOST.'/en-ae/');
        // The main site in French for a US shopper: the US site, in the browser's language it offers (en/es)
        $store = $this->store();
        $store->settings = [...($store->settings ?? []), 'languages' => ['fr']];
        $store->save();
        $this->front()->withHeaders(['CF-IPCountry' => 'US', 'Accept-Language' => 'es-US,es;q=0.9'])->get(self::HOST.'/fr/collections')->assertRedirect(self::HOST.'/es-us/collections');

        // Never: search engines, "stay here", moving around inside the shop, countries without a site, the country sites themselves
        $this->front()->withHeaders(['CF-IPCountry' => 'AE', 'User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)'])->get(self::HOST.'/')->assertOk();
        $this->front()->withHeader('CF-IPCountry', 'AE')->withUnencryptedCookie('lumee_market_choice', 'stay')->get(self::HOST.'/')->assertOk();
        $this->front()->withHeaders(['CF-IPCountry' => 'AE', 'Referer' => self::HOST.'/ar-ae/'])->get(self::HOST.'/')->assertOk();
        $this->front()->withHeader('CF-IPCountry', 'JP')->get(self::HOST.'/')->assertOk();
        $this->front()->withHeader('CF-IPCountry', 'AE')->get(self::HOST.'/ar-ae/')->assertOk();

        // A site picked before wins over the IP country
        $this->front()->withHeader('CF-IPCountry', 'AE')->withUnencryptedCookie('lumee_market_choice', 'us')->get(self::HOST.'/')->assertRedirect(self::HOST.'/en-us/');

        // The Arabic site is right to left; the picker remembers choices
        $this->front()->get(self::HOST.'/ar-ae/')->assertOk()->assertSee('dir="rtl"', false)->assertSee('data-choice="stay"', false)
            // The app manifest, its icons and the service worker live at the root only: never given the site's prefix
            ->assertSee('<link rel="manifest" href="/manifest.webmanifest">', false)->assertSee('href="/pwa-icon/180.png"', false)
            ->assertDontSee('/ar-ae/manifest.webmanifest', false);
    }

    public function test_thai_and_indonesian_storefronts(): void
    {
        Queue::fake();
        $this->runSetup(['sea'], ['design' => false, 'wholesale' => false]);
        $this->front()->get(self::HOST.'/th-th/')->assertOk()->assertSee('lang="th"', false)->assertSee('ตะกร้า');
        $this->front()->get(self::HOST.'/id-id/')->assertOk()->assertSee('lang="id"', false)->assertSee('Tas belanja');
        $this->front()->get(self::HOST.'/th-sg/')->assertNotFound();   // Singapore is English only
    }

    public function test_products_are_queued_for_translation_into_each_site_language(): void
    {
        Queue::fake();
        $this->runSetup(['me'], ['design' => false, 'wholesale' => false]);
        $todo = TranslateMarketProducts::todo($this->store(), 50);
        $this->assertEqualsCanonicalizing(['ar'], array_unique(array_column($todo, 1)));   // en is the store's own language
        $this->assertSame($this->productId, $todo[0][0]->id);
    }

    public function test_outreach_emails_link_the_buyers_country_site_and_wholesale_catalog(): void
    {
        Queue::fake();
        $this->runSetup(['me'], ['design' => false]);
        app(CurrentStore::class)->set($this->store());
        $ae = Market::where('handle', 'ae')->first();
        $seq = RegionalWholesale::sequence($ae);
        $lead = Lead::create(['source' => 'manual', 'source_id' => 'souq.example', 'name' => 'Gold Souq Boutique', 'country' => 'AE', 'website' => 'https://souq.example', 'score' => 80]);
        $e = OutreachEnrollment::create(['sequence_id' => $seq->id, 'lead_id' => $lead->id, 'email' => 'buyer@souq.example', 'name' => $lead->name, 'country' => 'AE',
            'step' => 0, 'status' => 'active', 'next_at' => now(), 'token' => str_repeat('a', 40)]);
        $vars = app(Sequencer::class)->variables($this->store(), $e);
        $this->assertStringContainsString('/wholesale/catalog/', $vars['{{catalog_link}}']);
        $this->assertSame(self::HOST.'/ar-ae/', $vars['{{site_link}}']);

        $overview = $this->as()->getJson('/api/admin/markets/global')->assertOk()->json('wholesale');
        $row = collect($overview)->firstWhere('market_id', $ae->id);
        $this->assertSame(1, $row['leads']);
        $this->assertSame(1, $row['top_leads']);
        $this->assertSame(1, $row['in_sequence']);
        app(CurrentStore::class)->set(null);
    }

    public function test_setup_validation_and_one_at_a_time(): void
    {
        Queue::fake();
        $this->as()->postJson('/api/admin/markets/global', ['regions' => []])->assertUnprocessable();
        $this->as()->postJson('/api/admin/markets/global', ['regions' => ['mars']])->assertUnprocessable();
        $this->as()->postJson('/api/admin/markets/global', ['regions' => ['us']])->assertStatus(202)->assertJsonPath('status.status', 'queued');
        Queue::assertPushed(SetupGlobalSites::class);
        $this->as()->postJson('/api/admin/markets/global', ['regions' => ['eu']])->assertUnprocessable();
        $this->as()->putJson('/api/admin/markets/auto-switch', ['mode' => 'always'])->assertUnprocessable();
    }
}
