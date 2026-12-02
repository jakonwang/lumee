<?php

namespace Tests\Feature;

use App\Models\InventoryAdjustment;
use App\Models\InventoryLevel;
use App\Models\Location;
use App\Models\OperatorAction;
use App\Models\OperatorRun;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\ShippingRate;
use App\Models\StockTransfer;
use App\Models\Store;
use App\Operator\OperatorSettings;
use App\Operator\Tools;
use App\Tenancy\CurrentStore;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Locations (门店与仓库), stock per location, market → warehouse routing, transfers, the open API and the AI manager. */
class LocationsInventoryTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://shop-a.lumee.localhost';

    private array $a;

    private int $productId;

    private int $variantId;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['lumee.payments.test_gateway' => true, 'services.stripe.secret' => null, 'lumee.storefront_scheme' => 'http', 'lumee.storefront_port' => null]);
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
        $this->productId = $this->as()->postJson('/api/admin/products', ['title' => 'Rose Ring', 'price' => 40, 'inventory' => 10, 'status' => 'active', 'sku' => 'RING-07'])
            ->assertCreated()->json('data.id');
        $this->variantId = ProductVariant::withoutGlobalScope('store')->where('product_id', $this->productId)->value('id');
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

    private function level(string $code): int
    {
        $loc = Location::withoutGlobalScope('store')->where('store_id', $this->a['store_id'])->where('code', $code)->firstOrFail();

        return (int) InventoryLevel::withoutGlobalScope('store')->where('location_id', $loc->id)->where('variant_id', $this->variantId)->value('available');
    }

    private function total(): int
    {
        return (int) ProductVariant::withoutGlobalScope('store')->whereKey($this->variantId)->value('inventory_quantity');
    }

    private function assertTotalIsSum(): void
    {
        $this->assertSame((int) InventoryLevel::withoutGlobalScope('store')->where('variant_id', $this->variantId)->sum('available'), $this->total());
    }

    private function mainId(): int
    {
        return Location::withoutGlobalScope('store')->where('store_id', $this->a['store_id'])->where('code', 'MAIN')->value('id');
    }

    /** EU market (Germany) with its own warehouse holding 4; the default warehouse keeps 10. */
    private function euSetup(): array
    {
        Http::fake(['open.er-api.com/*' => Http::response(['result' => 'success', 'rates' => ['USD' => 1, 'EUR' => 0.9]])]);
        $this->artisan('lumee:exchange-rates')->assertSuccessful();
        $market = $this->as()->postJson('/api/admin/markets', [
            'name' => 'Europe', 'handle' => 'eu', 'countries' => ['DE'], 'currency' => 'EUR', 'default_locale' => 'de', 'locales' => ['en'],
            'price_adjustment' => 0, 'rounding' => 'none', 'exchange_rate' => null, 'enabled' => true,
        ])->assertCreated()->json('data.id');
        $eu = $this->as()->postJson('/api/admin/locations', [
            'name' => 'EU warehouse', 'code' => 'eu', 'type' => 'warehouse', 'country' => 'DE', 'address' => ['city' => 'Berlin'],
            'ships_online' => true, 'market_ids' => [$market], 'priority' => 5,
        ])->assertCreated()->assertJsonPath('data.code', 'EU')->json('data');
        $this->as()->patchJson("/api/admin/inventory/{$this->variantId}/levels", ['levels' => [['location_id' => $eu['id'], 'available' => 4]]])
            ->assertOk()->assertJsonPath('inventory', 14);

        return [$market, $eu];
    }

    private function checkout(string $prefix, int $qty, string $country): Order
    {
        $cart = $this->front()->post(self::HOST.$prefix.'/cart/add', ['variant_id' => $this->variantId, 'quantity' => $qty])->getCookie('lumee_cart', false)->getValue();
        $this->front($cart)->post(self::HOST.$prefix.'/checkout', [
            'email' => 'buyer@example.com', 'first_name' => 'Ana', 'last_name' => 'B', 'address1' => 'Str. 1', 'city' => 'Berlin', 'zip' => '10115', 'country' => $country,
            'shipping_rate_id' => ShippingRate::withoutGlobalScope('store')->where('store_id', $this->a['store_id'])->value('id'), 'payment_gateway' => 'test',
        ])->assertRedirect();

        return Order::withoutGlobalScope('store')->latest('id')->firstOrFail();
    }

    public function test_migration_backfill_seeds_a_default_location_and_totals_are_the_sum_of_levels(): void
    {
        // New variants land at the default warehouse
        $this->assertSame(10, $this->level('MAIN'));
        $this->assertTotalIsSum();

        // A store from before locations: no locations or levels yet, pickup points in its settings
        DB::table('inventory_levels')->delete();
        DB::table('locations')->delete();
        $store = Store::find($this->a['store_id']);
        $store->settings = [...($store->settings ?? []), 'pickup' => ['enabled' => true, 'locations' => [
            ['name' => 'Soho studio', 'address' => '12 Greek St, London', 'hours' => 'Mon–Sat 10–6', 'instructions' => 'Ring the bell'],
        ]]];
        $store->save();
        (require database_path('migrations/2026_12_07_100000_locations_inventory.php'))->backfill();

        $main = Location::withoutGlobalScope('store')->where('store_id', $store->id)->where('code', 'MAIN')->firstOrFail();
        $this->assertTrue($main->ships_online);
        $this->assertSame(10, $this->level('MAIN'));
        $shop = Location::withoutGlobalScope('store')->where('store_id', $store->id)->where('type', 'store')->firstOrFail();
        $this->assertEquals(['Soho studio', true, false, 'Ring the bell'], [$shop->name, $shop->pickup_enabled, $shop->ships_online, $shop->pickup_instructions]);
        $this->assertSame('12 Greek St, London', $shop->addressLine());
        $this->assertSame('Mon–Sat 10–6', $shop->hoursFor('en'));
        $this->assertNotEmpty(Store::find($store->id)->settings['pickup']['locations']);   // kept for rollback

        // Stock at the shop adds to the total; editing the total in the product editor moves the default location
        $this->as()->patchJson("/api/admin/inventory/{$this->variantId}/levels", ['levels' => [['location_id' => $shop->id, 'available' => 3]]])->assertOk();
        $this->assertSame(13, $this->total());
        $this->as()->postJson("/api/admin/products/{$this->productId}/inventory", ['variant_id' => $this->variantId, 'adjustment' => -2])->assertOk();
        $this->assertSame([8, 3, 11], [$this->level('MAIN'), $this->level($shop->code), $this->total()]);
        $this->assertTotalIsSum();
        $levels = $this->as()->getJson("/api/admin/inventory/{$this->variantId}/levels")->assertOk()->json('data');
        $this->assertSame([8, 3], array_column($levels, 'available'));

        // Opening hours: grouped for shoppers, open/closed by the location's own clock
        $shop->forceFill(['timezone' => 'Europe/London', 'hours' => ['days' => [
            ...array_map(fn ($d) => ['day' => $d, 'open' => '10:00', 'close' => '19:00'], [1, 2, 3, 4, 5]),
            ['day' => 6, 'open' => '10:00', 'close' => '17:00'], ['day' => 0, 'closed' => true],
        ], 'note' => 'Closed on bank holidays']])->save();
        $this->assertSame('Mon–Fri 10:00–19:00 · Sat 10:00–17:00 · Closed on bank holidays', $shop->hoursFor('en'));
        $this->assertTrue($shop->isOpenAt(Carbon::parse('2026-12-07 11:00', 'Europe/London')));    // Monday
        $this->assertFalse($shop->isOpenAt(Carbon::parse('2026-12-06 11:00', 'Europe/London')));   // Sunday
    }

    public function test_a_de_market_order_takes_stock_from_the_eu_warehouse(): void
    {
        [$market, $eu] = $this->euSetup();
        $this->assertSame(['EU', 'MAIN'], array_column($this->as()->getJson('/api/admin/markets')->json('data.0.fulfils_from'), 'code'));

        $order = $this->checkout('/de-eu', 2, 'DE');
        $this->assertSame($market, $order->market_id);
        $this->assertSame($eu['id'], $order->location_id);
        $this->assertSame([2, 10, 12], [$this->level('EU'), $this->level('MAIN'), $this->total()]);
        $this->assertSame($eu['id'], InventoryAdjustment::withoutGlobalScope('store')->where('order_id', $order->id)->value('location_id'));

        // Main site: the default warehouse
        $order = $this->checkout('', 1, 'US');
        $this->assertSame($this->mainId(), $order->location_id);
        $this->assertSame([2, 9], [$this->level('EU'), $this->level('MAIN')]);

        // EU can't cover 3 → the warehouse serving every market that can
        $order = $this->checkout('/de-eu', 3, 'DE');
        $this->assertSame($this->mainId(), $order->location_id);
        $this->assertSame([2, 6], [$this->level('EU'), $this->level('MAIN')]);
        $this->assertTotalIsSum();
    }

    public function test_refund_and_cancel_restock_the_orders_location(): void
    {
        [, $eu] = $this->euSetup();
        $order = $this->checkout('/de-eu', 3, 'DE');
        $this->assertSame([1, 10], [$this->level('EU'), $this->level('MAIN')]);
        $item = $order->items()->withoutGlobalScope('store')->first();

        $this->as()->postJson("/api/admin/orders/{$order->id}/refunds", ['items' => [['id' => $item->id, 'quantity' => 1]], 'amount' => 0, 'restock' => true])->assertOk();
        $this->assertSame([2, 10], [$this->level('EU'), $this->level('MAIN')]);

        $this->as()->postJson("/api/admin/orders/{$order->id}/cancel", ['reason' => 'customer', 'restock' => true])->assertOk();
        $this->assertSame([4, 10, 14], [$this->level('EU'), $this->level('MAIN'), $this->total()]);
        $this->assertTotalIsSum();
    }

    public function test_transfers_move_stock_in_two_steps_and_can_be_received_partly(): void
    {
        $shop = $this->as()->postJson('/api/admin/locations', ['name' => 'Paris shop', 'code' => 'PAR', 'type' => 'store', 'country' => 'FR', 'pickup_enabled' => true])
            ->assertCreated()->json('data');
        $this->as()->postJson('/api/admin/transfers', ['from_location_id' => $shop['id'], 'to_location_id' => $shop['id'], 'items' => [['variant_id' => $this->variantId, 'quantity' => 1]]])
            ->assertJsonValidationErrors('to_location_id');

        $t = $this->as()->postJson('/api/admin/transfers', [
            'from_location_id' => $this->mainId(), 'to_location_id' => $shop['id'], 'items' => [['variant_id' => $this->variantId, 'quantity' => 6]], 'note' => 'Christmas window',
        ])->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.name', 'T1001')->json('data');
        $this->assertSame(10, $this->level('MAIN'));   // a draft moves nothing

        // Shipped: out of the warehouse, not yet in the shop (in transit, counted nowhere)
        $this->as()->postJson("/api/admin/transfers/{$t['id']}/ship")->assertOk()->assertJsonPath('data.status', 'in_transit');
        $this->assertSame([4, 0, 4], [$this->level('MAIN'), $this->level('PAR'), $this->total()]);
        $this->as()->postJson("/api/admin/transfers/{$t['id']}/ship")->assertJsonValidationErrors('status');

        // 4 arrive, then the last 2
        $this->as()->postJson("/api/admin/transfers/{$t['id']}/receive", ['items' => [['variant_id' => $this->variantId, 'quantity' => 4]]])
            ->assertOk()->assertJsonPath('data.status', 'in_transit')->assertJsonPath('data.received_units', 4);
        $this->assertSame([4, 4], [$this->level('MAIN'), $this->level('PAR')]);
        $this->as()->postJson("/api/admin/transfers/{$t['id']}/receive", ['items' => [['variant_id' => $this->variantId, 'quantity' => 9]]])
            ->assertOk()->assertJsonPath('data.status', 'received')->assertJsonPath('data.items.0.received', 6);
        $this->assertSame([4, 6, 10], [$this->level('MAIN'), $this->level('PAR'), $this->total()]);
        $this->assertSame(3, InventoryAdjustment::withoutGlobalScope('store')->where('reason', 'transfer')->count());

        // Cancelling a shipped transfer returns what never arrived
        $t2 = $this->as()->postJson('/api/admin/transfers', ['from_location_id' => $shop['id'], 'to_location_id' => $this->mainId(),
            'items' => [['variant_id' => $this->variantId, 'quantity' => 5]], 'ship' => true])->assertCreated()->assertJsonPath('data.status', 'in_transit')->json('data');
        $this->assertSame(1, $this->level('PAR'));
        $this->as()->postJson("/api/admin/transfers/{$t2['id']}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame([4, 6], [$this->level('MAIN'), $this->level('PAR')]);
        $this->assertTotalIsSum();

        // A location with stock (or the last one shipping online) can't be deleted
        $this->as()->deleteJson("/api/admin/locations/{$shop['id']}")->assertJsonValidationErrors('location');
        $this->as()->deleteJson('/api/admin/locations/'.$this->mainId())->assertJsonValidationErrors('location');
        $this->as()->getJson('/api/admin/locations')->assertOk()->assertJsonPath('data.0.units', 4)->assertJsonPath('data.1.units', 6);
    }

    public function test_the_open_api_adjusts_stock_by_location_code(): void
    {
        $this->as()->postJson('/api/admin/locations', ['name' => 'Shenzhen 3PL', 'code' => 'SZ', 'type' => 'warehouse', 'country' => 'CN', 'ships_online' => true])->assertCreated();
        $plain = $this->as()->postJson('/api/admin/developers/tokens', ['name' => 'ERP', 'scopes' => ['write_inventory']])->assertCreated()->json('token');
        $api = function () use ($plain) {
            $this->flushHeaders();
            $this->app['auth']->forgetGuards();

            return $this->withHeaders(['Authorization' => 'Bearer '.$plain, 'Accept' => 'application/json']);
        };

        $api()->postJson('/api/v1/inventory/adjust', ['sku' => 'RING-07', 'location_code' => 'sz', 'available' => 25])->assertOk()
            ->assertJsonPath('data.location_code', 'SZ')->assertJsonPath('data.location_available', 25)->assertJsonPath('data.available', 35);
        $api()->postJson('/api/v1/inventory/adjust', ['sku' => 'RING-07', 'location_code' => 'SZ', 'adjustment' => -5])->assertOk()->assertJsonPath('data.location_available', 20);
        $api()->postJson('/api/v1/inventory/adjust', ['sku' => 'RING-07', 'adjustment' => 1])->assertOk()->assertJsonPath('data.location_code', 'MAIN')->assertJsonPath('data.available', 31);
        $api()->postJson('/api/v1/inventory/adjust', ['sku' => 'RING-07', 'location_code' => 'NOPE', 'adjustment' => 1])->assertNotFound();
        $this->assertSame([11, 20, 31], [$this->level('MAIN'), $this->level('SZ'), $this->total()]);
        $this->assertSame(['MAIN', 'SZ'], array_column($api()->getJson('/api/v1/locations')->assertOk()->json('data'), 'code'));
        $this->assertSame('api', InventoryAdjustment::withoutGlobalScope('store')->latest('id')->value('reason'));
    }

    public function test_the_ai_manager_drafts_transfers_within_its_weekly_limit(): void
    {
        $shop = $this->as()->postJson('/api/admin/locations', ['name' => 'Paris shop', 'code' => 'PAR', 'type' => 'store', 'country' => 'FR', 'pickup_enabled' => true])
            ->assertCreated()->json('data');
        $this->as()->patchJson("/api/admin/inventory/{$this->variantId}/levels", ['levels' => [['location_id' => $shop['id'], 'available' => 1]]])->assertOk();
        $this->as()->patchJson("/api/admin/inventory/{$this->variantId}/levels", ['levels' => [['location_id' => $this->mainId(), 'available' => 10]]])->assertOk();
        $store = Store::find($this->a['store_id']);
        app(CurrentStore::class)->set($store);
        OperatorSettings::save($store, ['enabled' => true, 'limits' => ['transfers_per_week' => 1]]);
        $run = OperatorRun::create(['trigger' => 'manual', 'status' => 'running']);
        $tools = new Tools($store, $run, OperatorSettings::get($store->fresh()));

        $this->assertContains('create_stock_transfer', array_column($tools->definitions(), 'name'));
        $stock = collect($tools->call('list_stock_by_location', [])['locations'])->keyBy('code');
        $this->assertSame(10, $stock['MAIN']['units_in_stock']);
        $this->assertSame([$this->variantId, 1], [$stock['PAR']['low'][0]['variant_id'], $stock['PAR']['low'][0]['available']]);   // the shop is nearly out
        $this->assertSame([['location_id' => $this->mainId(), 'available' => 10]], $stock['PAR']['low'][0]['spare_elsewhere']);

        // More than the source holds: refused
        $this->assertSame('error', $tools->call('create_stock_transfer', ['from_location' => 'MAIN', 'to_location' => 'PAR',
            'items' => [['variant_id' => $this->variantId, 'quantity' => 50]], 'reason' => 'x'])['status']);

        $r = $tools->call('create_stock_transfer', ['from_location' => 'MAIN', 'to_location' => 'PAR', 'items' => [['variant_id' => $this->variantId, 'quantity' => 3]],
            'note' => '圣诞橱窗', 'reason' => '巴黎门店没有库存']);
        $this->assertSame('ok', $r['status']);
        $t = StockTransfer::withoutGlobalScope('store')->findOrFail($r['transfer_id']);
        $this->assertEquals(['draft', 'AI 店长', $shop['id']], [$t->status, $t->created_by, $t->to_location_id]);
        $this->assertSame(10, $this->level('MAIN'));   // never shipped by the AI
        $this->assertSame(['stock_transfer', $t->id], [OperatorAction::where('status', 'ok')->value('subject_type'), OperatorAction::where('status', 'ok')->value('subject_id')]);

        // The weekly limit holds
        $this->assertSame('blocked', $tools->call('create_stock_transfer', ['from_location' => 'MAIN', 'to_location' => 'PAR',
            'items' => [['variant_id' => $this->variantId, 'quantity' => 1]], 'reason' => 'x'])['status']);
        $this->assertSame(1, StockTransfer::withoutGlobalScope('store')->count());

        // Switched off: no tool
        OperatorSettings::save($store, ['areas' => ['inventory' => false]]);
        $this->assertNotContains('create_stock_transfer', array_column((new Tools($store, $run, OperatorSettings::get($store->fresh())))->definitions(), 'name'));
    }
}
