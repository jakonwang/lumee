<?php

namespace Tests\Feature;

use App\Models\InventoryLevel;
use App\Models\Location;
use App\Models\OperatorRun;
use App\Models\Order;
use App\Models\OrderNotification;
use App\Models\ProductVariant;
use App\Models\ShippingRate;
use App\Models\Store;
use App\Operator\Tools;
use App\Shipping\Pickup;
use App\Tenancy\CurrentStore;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** 门店地图 / 到店自提 / 门店发货: pickup rates by country and shop stock, the pickup lifecycle, /stores, in-store availability. */
class StoreLocatorPickupTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://shop-a.lumee.localhost';

    private array $a;

    private int $variantId;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['lumee.payments.test_gateway' => true, 'services.stripe.secret' => null, 'lumee.storefront_scheme' => 'http', 'lumee.storefront_port' => null]);
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'Mia', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
        $productId = $this->as()->postJson('/api/admin/products', ['title' => 'Rose Ring', 'price' => 40, 'inventory' => 10, 'status' => 'active', 'sku' => 'RING-07'])
            ->assertCreated()->json('data.id');
        $this->variantId = ProductVariant::withoutGlobalScope('store')->where('product_id', $productId)->value('id');
    }

    private function as(): static
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json']);
    }

    private function front(?string $cart = null): static
    {
        $this->flushHeaders();
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        $this->app['auth']->forgetGuards();
        $this->withoutMiddleware(ValidateCsrfToken::class);

        return $cart ? $this->withUnencryptedCookie('lumee_cart', $cart) : $this;
    }

    private function shop(string $name, string $code, string $country, array $extra = []): array
    {
        return $this->as()->postJson('/api/admin/locations', [
            'name' => $name, 'code' => $code, 'type' => 'store', 'country' => $country, 'pickup_enabled' => true, 'pickup_lead_minutes' => 120, ...$extra,
        ])->assertCreated()->json('data');
    }

    private function stock(int $locationId, int $available): void
    {
        $this->as()->patchJson("/api/admin/inventory/{$this->variantId}/levels", ['levels' => [['location_id' => $locationId, 'available' => $available]]])->assertOk();
    }

    private function level(string $code): int
    {
        $loc = Location::withoutGlobalScope('store')->where('store_id', $this->a['store_id'])->where('code', $code)->firstOrFail();

        return (int) InventoryLevel::withoutGlobalScope('store')->where('location_id', $loc->id)->where('variant_id', $this->variantId)->value('available');
    }

    private function cart(int $qty = 1, string $prefix = ''): string
    {
        return $this->front()->post(self::HOST.$prefix.'/cart/add', ['variant_id' => $this->variantId, 'quantity' => $qty])->getCookie('lumee_cart', false)->getValue();
    }

    /** @return array<int, string> rate id => name */
    private function rates(string $cart, string $country): array
    {
        return collect($this->front($cart)->withCredentials()->getJson(self::HOST.'/checkout/shipping-rates?country='.$country)->assertOk()->json('rates'))
            ->pluck('name', 'id')->all();
    }

    private function checkout(string $cart, string $country, int $rateId): Order
    {
        $this->front($cart)->post(self::HOST.'/checkout', [
            'email' => 'buyer@example.com', 'first_name' => 'Ana', 'last_name' => 'B', 'address1' => '1 Rue X', 'city' => 'Paris', 'zip' => '75001', 'country' => $country,
            'shipping_rate_id' => $rateId, 'payment_gateway' => 'test',
        ])->assertRedirect();

        return Order::withoutGlobalScope('store')->latest('id')->firstOrFail();
    }

    private function euMarket(): int
    {
        Http::fake(['open.er-api.com/*' => Http::response(['result' => 'success', 'rates' => ['USD' => 1, 'EUR' => 0.9]])]);
        $this->artisan('lumee:exchange-rates')->assertSuccessful();

        return $this->as()->postJson('/api/admin/markets', [
            'name' => 'Germany', 'handle' => 'eu', 'countries' => ['DE'], 'currency' => 'EUR', 'default_locale' => 'de', 'locales' => ['en'],
            'price_adjustment' => 0, 'rounding' => 'none', 'exchange_rate' => null, 'enabled' => true,
        ])->assertCreated()->json('data.id');
    }

    public function test_pickup_is_offered_only_in_the_shops_country_and_when_the_shop_has_the_items(): void
    {
        $paris = $this->shop('Paris shop', 'PAR', 'FR');
        $rate = Pickup::rateId($paris['id']);
        $this->assertSame(-100000 - $paris['id'], $rate);

        $cart = $this->cart(2);
        $this->assertArrayNotHasKey($rate, $this->rates($cart, 'FR'));   // stock is all in the warehouse

        $this->stock($paris['id'], 1);
        $this->assertArrayNotHasKey($rate, $this->rates($cart, 'FR'));   // 1 of the 2 in the bag
        $this->stock($paris['id'], 3);
        $this->assertSame('Pick up at Paris shop', $this->rates($cart, 'FR')[$rate] ?? null);
        $this->assertArrayNotHasKey($rate, $this->rates($cart, 'DE'));   // another country

        // The description has the address and the ready estimate
        $desc = collect($this->front($cart)->withCredentials()->getJson(self::HOST.'/checkout/shipping-rates?country=FR')->json('rates'))->firstWhere('id', $rate)['description'];
        $this->assertStringContainsString('Ready in ~2 h', $desc);

        // "Pickup requires stock" off: offered without stock there
        $this->stock($paris['id'], 0);
        $this->as()->putJson("/api/admin/locations/{$paris['id']}", [...$paris, 'pickup_requires_stock' => false])->assertOk()->assertJsonPath('data.pickup_requires_stock', false);
        $this->assertArrayHasKey($rate, $this->rates($cart, 'FR'));
    }

    public function test_rate_ids_stay_the_same_when_shops_are_reordered(): void
    {
        $paris = $this->shop('Paris shop', 'PAR', 'FR');
        $lyon = $this->shop('Lyon shop', 'LYO', 'FR');
        $this->stock($paris['id'], 5);
        $this->stock($lyon['id'], 5);
        $cart = $this->cart();
        $before = $this->rates($cart, 'FR');

        $ids = Location::withoutGlobalScope('store')->where('store_id', $this->a['store_id'])->orderBy('position')->pluck('id')->reverse()->values()->all();
        $this->as()->postJson('/api/admin/locations/reorder', ['ids' => $ids])->assertOk();
        $after = $this->rates($cart, 'FR');

        $this->assertSame('Pick up at Paris shop', $after[Pickup::rateId($paris['id'])]);
        $this->assertSame('Pick up at Lyon shop', $after[Pickup::rateId($lyon['id'])]);
        $this->assertEqualsCanonicalizing($before, $after);
        $this->assertNotSame(array_keys($before), array_keys($after));   // the order changed, the ids did not
    }

    public function test_a_pickup_checkout_is_fulfilled_from_that_shop(): void
    {
        $paris = $this->shop('Paris shop', 'PAR', 'FR', ['address' => ['address1' => '3 Rue Cler', 'city' => 'Paris', 'phone' => '+33 1 23 45 67 89']]);
        $this->stock($paris['id'], 4);

        $order = $this->checkout($this->cart(), 'FR', Pickup::rateId($paris['id']));
        $this->assertSame($paris['id'], $order->location_id);
        $this->assertSame('pickup', $order->shipping_method['type']);
        $this->assertSame($paris['id'], $order->shipping_method['pickup']['location_id']);
        $this->assertSame('preparing', $order->pickup_status);
        $this->assertSame([3, 10], [$this->level('PAR'), $this->level('MAIN')]);

        // The order page shows the shop, its phone and the pickup steps
        $this->front()->get(self::HOST."/orders/{$order->token}")->assertOk()
            ->assertSee('3 Rue Cler')->assertSee('+33 1 23 45 67 89')->assertSee('Ready for pickup');
    }

    public function test_pickup_ready_emails_the_customer_and_pickup_done_fulfils(): void
    {
        $paris = $this->shop('Paris shop', 'PAR', 'FR');
        $this->stock($paris['id'], 4);
        $order = $this->checkout($this->cart(), 'FR', Pickup::rateId($paris['id']));
        $sent = fn (Order $o) => OrderNotification::withoutGlobalScope('store')->where('order_id', $o->id)->whereIn('type', ['pickup_ready', 'shipping_confirmation'])->pluck('type')->all();

        $this->as()->postJson("/api/admin/orders/{$order->id}/pickup-done")->assertOk();   // straight to the counter also works…
        $this->as()->postJson("/api/admin/orders/{$order->id}/pickup-ready")->assertJsonValidationErrors('order');   // …but not ready afterwards
        $this->assertSame([], $sent($order));

        $order = $this->checkout($this->cart(), 'FR', Pickup::rateId($paris['id']));
        $this->as()->getJson('/api/admin/orders?pickup_status=ready')->assertOk()->assertJsonCount(0, 'data');
        $this->as()->postJson("/api/admin/orders/{$order->id}/pickup-ready")->assertOk()
            ->assertJsonPath('data.pickup_status', 'ready')->assertJsonPath('data.fulfillment_status', 'unfulfilled');
        $this->assertSame(['pickup_ready'], $sent($order));
        $this->assertSame([$order->id], array_column($this->as()->getJson('/api/admin/orders?pickup_status=ready')->json('data'), 'id'));   // pickup queue

        // The AI manager sees it waiting once a day has passed
        $store = Store::find($this->a['store_id']);
        app(CurrentStore::class)->set($store);
        $this->travel(25)->hours();
        $queue = (new Tools($store, new OperatorRun, []))->call('list_pickup_queue', []);
        $this->assertSame(1, $queue['stale_total']);
        $this->assertSame(['#'.$order->number, 'ready'], [$queue['shops'][0]['stale'][0]['order'], $queue['shops'][0]['stale'][0]['status']]);
        $this->travelBack();

        $this->as()->postJson("/api/admin/orders/{$order->id}/pickup-done")->assertOk()
            ->assertJsonPath('data.pickup_status', 'picked_up')->assertJsonPath('data.fulfillment_status', 'fulfilled')->assertJsonPath('data.picked_up_by', 'Mia');
        $this->assertSame(['pickup_ready'], $sent($order));   // no shipping email for a pickup
        $this->as()->postJson("/api/admin/orders/{$order->id}/pickup-done")->assertJsonValidationErrors('order');

        // Not a pickup order
        $shipped = $this->checkout($this->cart(), 'FR', ShippingRate::withoutGlobalScope('store')->where('store_id', $this->a['store_id'])->value('id'));
        $this->as()->postJson("/api/admin/orders/{$shipped->id}/pickup-ready")->assertJsonValidationErrors('order');
    }

    public function test_ship_from_store_moves_the_reservation(): void
    {
        $paris = $this->shop('Paris shop', 'PAR', 'FR', ['ships_online' => true, 'priority' => 50]);
        $this->stock($paris['id'], 1);
        $order = $this->checkout($this->cart(2), 'FR', ShippingRate::withoutGlobalScope('store')->where('store_id', $this->a['store_id'])->value('id'));
        $this->assertSame([8, 1], [$this->level('MAIN'), $this->level('PAR')]);

        $this->as()->patchJson("/api/admin/orders/{$order->id}/location", ['location_id' => $paris['id']])->assertJsonValidationErrors('location_id');   // only 1 there
        $this->as()->patchJson("/api/admin/orders/{$order->id}/location", ['location_id' => $paris['id'], 'force' => true])->assertOk()
            ->assertJsonPath('data.location.code', 'PAR');
        $this->assertSame([10, -1], [$this->level('MAIN'), $this->level('PAR')]);
        $this->assertSame(11 - 2, (int) ProductVariant::withoutGlobalScope('store')->whereKey($this->variantId)->value('inventory_quantity'));
    }

    public function test_the_store_locator_lists_this_sites_shops_with_structured_data(): void
    {
        $this->euMarket();
        $days = array_map(fn ($d) => ['day' => $d, 'open' => '10:00', 'close' => '19:00'], [1, 2, 3, 4, 5, 6]);
        $this->shop('Berlin shop', 'BER', 'DE', ['address' => ['address1' => 'Torstr. 1', 'city' => 'Berlin', 'phone' => '+49 30 123'], 'lat' => 52.53, 'lng' => 13.4,
            'hours' => ['days' => [...$days, ['day' => 0, 'closed' => true]], 'note' => ''], 'timezone' => 'Europe/Berlin']);
        $this->shop('Paris shop', 'PAR', 'FR', ['address' => ['address1' => '3 Rue Cler', 'city' => 'Paris']]);
        $this->shop('Hidden shop', 'HID', 'DE', ['show_on_locator' => false]);

        $html = $this->front()->get(self::HOST.'/de-eu/stores')->assertOk()
            ->assertSee('Berlin shop')->assertDontSee('Paris shop')->assertDontSee('Hidden shop')
            ->assertSee('application/ld+json', false)->assertSee('openingHoursSpecification', false)
            ->assertSee('https://www.google.com/maps/dir/?api=1&amp;destination=52.53%2C13.4', false)
            ->assertSee('openstreetmap.org/export/embed.html', false)->assertSee('tel:+4930123', false)
            ->getContent();
        $this->assertMatchesRegularExpression('/"@type":"Store"/', $html);

        // The main site lists the shops of countries no market covers
        $this->front()->get(self::HOST.'/stores')->assertOk()->assertSee('Paris shop')->assertDontSee('Berlin shop')->assertSee('Find a store');
        $this->front()->get(self::HOST.'/de-eu/stores/ber')->assertOk()->assertSee('Torstr. 1')->assertSee('"dayOfWeek":"https://schema.org/Monday"', false);
        $this->front()->get(self::HOST.'/de-eu/stores/par')->assertNotFound();
    }

    public function test_availability_shows_stock_buckets_without_exact_counts(): void
    {
        $paris = $this->shop('Paris shop', 'PAR', 'FR');
        $lyon = $this->shop('Lyon shop', 'LYO', 'FR');
        $this->stock($paris['id'], 2);
        $this->stock($lyon['id'], 7);
        $url = self::HOST.'/products/rose-ring/availability?variant='.$this->variantId;

        $rows = collect($this->front()->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('locations'))->keyBy('code');
        $this->assertSame(['in_stock', 'low'], [$rows['LYO']['status'], $rows['PAR']['status']]);
        $this->assertNull($rows['PAR']['quantity']);
        $this->assertSame(['LYO', 'PAR'], $rows->keys()->all());   // in stock first
        $this->stock($paris['id'], 0);
        $this->assertSame('out', collect($this->front()->getJson($url)->json('locations'))->firstWhere('code', 'PAR')['status']);

        // The merchant may show exact counts
        $this->as()->putJson('/api/admin/locations/locator', ['show_counts' => true])->assertOk()->assertJsonPath('locator.show_counts', true);
        $this->assertSame(7, collect($this->front()->getJson($url)->json('locations'))->firstWhere('code', 'LYO')['quantity']);
        $this->front()->getJson(self::HOST.'/products/rose-ring/availability?variant=999999')->assertNotFound();

        // The product page loads it
        $this->front()->get(self::HOST.'/products/rose-ring')->assertOk()->assertSee('store-availability', false);
    }

    public function test_the_sitemap_includes_store_pages(): void
    {
        $this->euMarket();
        $this->shop('Berlin shop', 'BER', 'DE');
        $this->shop('Paris shop', 'PAR', 'FR');

        $this->front()->get(self::HOST.'/sitemap.xml')->assertOk()
            ->assertSee(self::HOST.'/stores</loc>', false)
            ->assertSee(self::HOST.'/stores/par</loc>', false)
            ->assertSee(self::HOST.'/de-eu/stores/ber</loc>', false)
            ->assertSee(self::HOST.'/en-eu/stores/ber</loc>', false)
            ->assertDontSee(self::HOST.'/stores/ber</loc>', false)
            ->assertDontSee(self::HOST.'/de-eu/stores/par</loc>', false);
    }
}
