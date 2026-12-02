<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Store;
use App\Shipping\DeliveryEstimate;
use App\Tenancy\CurrentStore;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Per-country delivery promise on the product page (按国家显示送达时间): transit days + cutoff per shipping rate, market processing override. */
class DeliveryEstimateTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://shop-a.lumee.localhost';

    private array $a;

    private Store $store;

    private const DEFAULTS = ['processing' => 1, 'transit_min' => 5, 'transit_max' => 10];

    protected function setUp(): void
    {
        parent::setUp();
        config(['lumee.storefront_scheme' => 'http', 'lumee.storefront_port' => null]);
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
        $this->store = Store::find($this->a['store_id']);
        $this->store->forceFill(['timezone' => 'UTC'])->save();

        // Europe: standard 2–4 business days, same-day dispatch before 14:00, free over 100; express without transit days
        $this->as()->putJson('/api/admin/settings/shipping', ['zones' => [
            ['name' => 'Europe', 'countries' => ['DE', 'FR'], 'rates' => [
                ['name' => 'Express', 'price' => 25, 'condition' => 'none'],
                ['name' => 'Standard', 'price' => 8, 'condition' => 'none', 'transit_min_days' => 2, 'transit_max_days' => 4, 'cutoff_hour' => 14],
                ['name' => 'Free', 'price' => 0, 'condition' => 'subtotal', 'min' => 100, 'transit_min_days' => 3, 'transit_max_days' => 6],
            ]],
            ['name' => 'Japan', 'countries' => ['JP'], 'rates' => [['name' => 'Air', 'price' => 15, 'condition' => 'none']]],
        ]])->assertOk()
            ->assertJsonPath('zones.0.rates.1.transit_min_days', 2)->assertJsonPath('zones.0.rates.1.cutoff_hour', 14);
        app(CurrentStore::class)->set($this->store->fresh());
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function as(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json']);
    }

    private function d(CarbonImmutable $d): string
    {
        return $d->toDateString();
    }

    public function test_country_window_uses_the_zones_standard_rate_and_cutoff(): void
    {
        CarbonImmutable::setTestNow('2026-12-02 10:00:00');   // Wednesday, before the 14:00 cutoff
        $e = DeliveryEstimate::forCountry($this->store, 'de', null, self::DEFAULTS);
        $this->assertSame('DE', $e['country']);
        $this->assertSame('rate', $e['source']);
        $this->assertSame('Standard', $e['rate']);   // cheapest timed rate any bag can use (not the free-over-100 one)
        $this->assertSame('2026-12-02 14:00', $e['cutoff']->format('Y-m-d H:i'));
        // processing 1 → dispatch Thu 3rd; 2–4 business days → Mon 7th – Wed 9th
        $this->assertSame(['2026-12-07', '2026-12-09'], [$this->d($e['from']), $this->d($e['to'])]);
        $this->assertSame(10000, $e['free_over']);
        $this->assertSame('🇩🇪', $e['flag']);

        // After the cutoff the clock starts the next business day, and there's no countdown
        CarbonImmutable::setTestNow('2026-12-02 15:30:00');
        $late = DeliveryEstimate::forCountry($this->store, 'DE', null, self::DEFAULTS);
        $this->assertNull($late['cutoff']);
        $this->assertSame(['2026-12-08', '2026-12-10'], [$this->d($late['from']), $this->d($late['to'])]);

        // Weekend: no same-day dispatch either
        CarbonImmutable::setTestNow('2026-12-05 09:00:00');   // Saturday
        $this->assertNull(DeliveryEstimate::forCountry($this->store, 'FR', null, self::DEFAULTS)['cutoff']);
    }

    public function test_falls_back_to_the_blocks_own_days(): void
    {
        CarbonImmutable::setTestNow('2026-12-02 10:00:00');
        // A zone without transit days, a country in no zone, and no country at all
        foreach (['JP', 'BR', null] as $country) {
            $e = DeliveryEstimate::forCountry($this->store, $country, null, self::DEFAULTS);
            $this->assertSame('default', $e['source'], (string) $country);
            $this->assertNull($e['cutoff']);
            // processing 1 → Thu 3rd; 5–10 business days → Thu 10th – Thu 17th (the old behaviour)
            $this->assertSame(['2026-12-10', '2026-12-17'], [$this->d($e['from']), $this->d($e['to'])]);
        }
        app()->setLocale('en');   // the shopper's language
        $this->assertSame('Brazil', DeliveryEstimate::forCountry($this->store, 'BR', null, self::DEFAULTS)['country_name']);
    }

    public function test_market_processing_days_override(): void
    {
        $market = $this->as()->postJson('/api/admin/markets', ['name' => 'Germany', 'handle' => 'de', 'countries' => ['DE'], 'currency' => 'EUR',
            'default_locale' => 'de', 'locales' => [], 'price_adjustment' => 0, 'rounding' => 'none', 'exchange_rate' => 0.92, 'enabled' => true])->assertCreated()->json('data.id');
        $this->as()->putJson("/api/admin/markets/{$market}/localization", ['duties' => ['mode' => 'none'], 'delivery' => ['processing_days' => 0]])
            ->assertOk()->assertJsonPath('data.settings.delivery.processing_days', 0);

        CarbonImmutable::setTestNow('2026-12-02 10:00:00');
        app(CurrentStore::class)->set($this->store->fresh());
        $e = DeliveryEstimate::forCountry($this->store, 'DE', null, self::DEFAULTS);
        $this->assertSame(0, $e['processing']);
        // dispatched today (Wed 2nd); 2–4 business days → Fri 4th – Tue 8th
        $this->assertSame(['2026-12-04', '2026-12-08'], [$this->d($e['from']), $this->d($e['to'])]);
        // France has no market: the block's processing day stays
        $this->assertSame(1, DeliveryEstimate::forCountry($this->store, 'FR', null, self::DEFAULTS)['processing']);

        // Clearing the override goes back to the block's setting
        $this->as()->putJson("/api/admin/markets/{$market}/localization", ['duties' => ['mode' => 'none'], 'delivery' => ['processing_days' => null]])->assertOk();
        app(CurrentStore::class)->set($this->store->fresh());
        $this->assertSame(1, DeliveryEstimate::forCountry($this->store, 'DE', null, self::DEFAULTS)['processing']);
    }

    public function test_product_page_shows_the_shoppers_country_and_cutoff_countdown(): void
    {
        CarbonImmutable::setTestNow('2026-12-02 10:00:00');
        $id = $this->as()->postJson('/api/admin/products', ['title' => 'Ring', 'price' => 30, 'inventory' => 3, 'status' => 'active'])->assertCreated()->json('data.id');
        $handle = Product::withoutGlobalScopes()->find($id)->handle;
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        $this->withHeaders(['CF-IPCountry' => 'DE'])->get(self::HOST."/products/{$handle}")->assertOk()
            ->assertSee('Delivery to Germany')->assertSee('data-cutoff="2026-12-02T14:00:00+00:00"', false)
            ->assertSee('Free shipping over');
        $this->withHeaders(['CF-IPCountry' => 'JP'])->get(self::HOST."/products/{$handle}")->assertOk()
            ->assertSee('Delivery to Japan')->assertDontSee('data-cutoff="', false);
    }
}
