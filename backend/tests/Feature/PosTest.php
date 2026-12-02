<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\InventoryAdjustment;
use App\Models\InventoryLevel;
use App\Models\Location;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\TaxRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** 门店 POS: in-store sales at a register, tenders and change, cash shifts, refunds, receipts, channel reports. */
class PosTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private int $variantId;

    private int $shopId;

    private int $registerId;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['lumee.storefront_scheme' => 'http', 'lumee.storefront_port' => null]);
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
        $productId = $this->as()->postJson('/api/admin/products', ['title' => 'Rose Ring', 'price' => 40, 'inventory' => 10, 'status' => 'active', 'sku' => 'RING-07'])
            ->assertCreated()->json('data.id');
        $this->variantId = ProductVariant::withoutGlobalScope('store')->where('product_id', $productId)->value('id');
        ProductVariant::withoutGlobalScope('store')->whereKey($this->variantId)->update(['barcode' => '4006381333931']);

        $this->shopId = $this->as()->postJson('/api/admin/locations', [
            'name' => 'Paris shop', 'code' => 'PAR', 'type' => 'store', 'country' => 'FR', 'address' => ['address1' => '12 Rue de Rivoli', 'city' => 'Paris', 'zip' => '75004'],
        ])->assertCreated()->json('data.id');
        $this->as()->patchJson("/api/admin/inventory/{$this->variantId}/levels", ['levels' => [['location_id' => $this->shopId, 'available' => 5]]])->assertOk();
        $this->registerId = $this->as()->postJson('/api/admin/pos/registers', ['name' => 'Till 1', 'location_id' => $this->shopId, 'receipt_footer' => 'Merci !'])
            ->assertCreated()->json('data.id');
    }

    private function as(?string $token = null): static
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.($token ?? $this->a['token']), 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json']);
    }

    private function level(int $locationId): int
    {
        return (int) InventoryLevel::withoutGlobalScope('store')->where('location_id', $locationId)->where('variant_id', $this->variantId)->value('available');
    }

    private function openShift(float $float = 100): int
    {
        return $this->as()->postJson('/api/admin/pos/shifts/open', ['register_id' => $this->registerId, 'opening_cash' => $float])->assertCreated()->json('data.id');
    }

    private function sell(array $extra = [], int $qty = 1): \Illuminate\Testing\TestResponse
    {
        return $this->as()->postJson('/api/admin/pos/orders', [
            'register_id' => $this->registerId, 'items' => [['variant_id' => $this->variantId, 'quantity' => $qty]],
            'tenders' => [['method' => 'cash', 'amount' => 100]], ...$extra,
        ]);
    }

    public function test_cash_sale_gives_change_takes_stock_at_the_shop_and_earns_points(): void
    {
        $this->as()->putJson('/api/admin/loyalty', ['enabled' => true, 'earn_rate' => 1, 'redeem_points' => 100, 'min_redeem' => 50])->assertOk();
        TaxRate::withoutGlobalScope('store')->create(['store_id' => $this->a['store_id'], 'country' => 'FR', 'name' => 'TVA', 'rate' => 20]);
        $main = Location::withoutGlobalScope('store')->where('store_id', $this->a['store_id'])->where('code', 'MAIN')->value('id');
        $mainBefore = $this->level($main);
        $this->openShift();

        // Scan: the barcode comes back as an exact match with the shop's stock
        $boot = $this->as()->getJson('/api/admin/pos/bootstrap?register_id='.$this->registerId.'&q=4006381333931')->assertOk();
        $boot->assertJsonPath('exact.variant_id', $this->variantId)->assertJsonPath('products.0.variants.0.stock', 5);
        // The pay screen's quote: tax at the shop's country, nothing written
        $this->as()->postJson('/api/admin/pos/quote', ['register_id' => $this->registerId, 'items' => [['variant_id' => $this->variantId, 'quantity' => 2]]])
            ->assertOk()->assertJsonPath('data.tax', '16.00')->assertJsonPath('data.due', '96.00');
        $this->assertSame(5, $this->level($this->shopId));

        $res = $this->sell(['customer' => ['email' => 'Walkin@Example.com', 'first_name' => 'Léa']], 2)->assertCreated();
        // 2 × 40 = 80 + 20% TVA (shop in France) = 96; paid 100 cash → 4 change
        $res->assertJsonPath('data.channel', 'pos')->assertJsonPath('data.total', '96.00')->assertJsonPath('data.change', '4.00')
            ->assertJsonPath('data.financial_status', 'paid')->assertJsonPath('data.fulfillment_status', 'fulfilled');

        $order = Order::withoutGlobalScope('store')->latest('id')->first();
        $this->assertSame('pos', $order->channel);
        $this->assertSame('pos', $order->source);
        $this->assertSame($this->shopId, (int) $order->location_id);
        $this->assertSame(1600, (int) $order->tax_total);
        $this->assertSame(400, $order->tenders[0]['change']);
        $this->assertSame(3, $this->level($this->shopId));
        $this->assertSame($mainBefore, $this->level($main));   // the warehouse is untouched
        $this->assertTrue(InventoryAdjustment::withoutGlobalScope('store')->where('order_id', $order->id)->where('reason', 'pos')->where('location_id', $this->shopId)->exists());

        $customer = Customer::withoutGlobalScope('store')->where('email', 'walkin@example.com')->firstOrFail();
        $this->assertSame($customer->id, (int) $order->customer_id);
        $this->assertSame(96, (int) $customer->points);   // same loyalty program as online

        // Next visit: found by email at the till, and points turn into credit on the sale
        $this->as()->getJson('/api/admin/pos/customers?q=walkin@example.com')->assertOk()->assertJsonPath('data.0.points', 96);
        $res = $this->sell(['customer_id' => $customer->id, 'redeem_points' => 50, 'tenders' => [['method' => 'cash', 'amount' => 47.50]]])->assertCreated();
        $res->assertJsonPath('data.total', '47.50');   // 48 − 0.50 credit
        $this->assertSame(46 + 47, (int) $customer->fresh()->points);
    }

    public function test_split_tender_is_accepted_and_a_short_tender_is_refused(): void
    {
        $this->openShift();
        $this->sell(['tenders' => [['method' => 'card', 'amount' => 25, 'reference' => 'TERM-0042'], ['method' => 'cash', 'amount' => 20]]])
            ->assertCreated()->assertJsonPath('data.change', '5.00')->assertJsonPath('data.tenders.0.reference', 'TERM-0042');

        $this->sell(['tenders' => [['method' => 'card', 'amount' => 10], ['method' => 'cash', 'amount' => 20]]])
            ->assertStatus(422)->assertJsonValidationErrors('tenders');
        $this->sell(['tenders' => [['method' => 'card', 'amount' => 50]]])->assertStatus(422);   // card can't give change
        $this->assertSame(4, $this->level($this->shopId));   // nothing taken by the refused sales
        $this->assertSame(1, Order::withoutGlobalScope('store')->where('channel', 'pos')->count());
    }

    public function test_selling_needs_an_open_shift_and_closing_computes_the_difference(): void
    {
        $this->sell()->assertStatus(422)->assertJsonValidationErrors('shift');
        $shiftId = $this->openShift(100);
        $this->as()->postJson('/api/admin/pos/shifts/open', ['register_id' => $this->registerId, 'opening_cash' => 50])->assertStatus(422);

        $this->sell()->assertCreated();                                                                   // 40 cash
        $this->sell(['tenders' => [['method' => 'card', 'amount' => 40]]])->assertCreated();              // 40 card
        $this->as()->getJson("/api/admin/pos/shifts/{$shiftId}")->assertOk()->assertJsonPath('data.kind', 'X')->assertJsonPath('data.expected_cash', '140.00');

        $z = $this->as()->postJson('/api/admin/pos/shifts/close', ['shift_id' => $shiftId, 'counted_cash' => 135, 'note' => 'short 5'])->assertOk();
        $z->assertJsonPath('data.kind', 'Z')->assertJsonPath('data.expected_cash', '140.00')->assertJsonPath('data.counted_cash', '135.00')
            ->assertJsonPath('data.difference', '-5.00')->assertJsonPath('data.totals.orders', 2)->assertJsonPath('data.totals.cash', '40.00')
            ->assertJsonPath('data.totals.card', '40.00');
        $this->as()->getJson('/api/admin/pos/shifts')->assertOk()->assertJsonPath('data.0.difference', '-5.00');
        $this->sell()->assertStatus(422);   // closed
    }

    public function test_refund_at_the_till_restocks_the_shop_and_leaves_the_drawer(): void
    {
        $shiftId = $this->openShift(100);
        $orderId = $this->sell([], 2)->assertCreated()->json('data.id');
        $this->assertSame(3, $this->level($this->shopId));
        $itemId = Order::withoutGlobalScope('store')->find($orderId)->items()->value('id');

        $this->as()->postJson("/api/admin/pos/orders/{$orderId}/refund", ['register_id' => $this->registerId, 'items' => [['id' => $itemId, 'quantity' => 1]]])
            ->assertCreated()->assertJsonPath('data.refund.amount', '40.00')->assertJsonPath('data.refund.method', 'cash')
            ->assertJsonPath('data.order.financial_status', 'partially_refunded');
        $this->assertSame(4, $this->level($this->shopId));

        $z = $this->as()->postJson('/api/admin/pos/shifts/close', ['shift_id' => $shiftId, 'counted_cash' => 140])->assertOk();
        $z->assertJsonPath('data.expected_cash', '140.00')->assertJsonPath('data.difference', '0.00')->assertJsonPath('data.totals.cash_refunds', '40.00');
    }

    public function test_receipt_renders_with_the_order_number_and_a_qr_code(): void
    {
        $this->openShift();
        $orderId = $this->sell()->assertCreated()->json('data.id');
        $order = Order::withoutGlobalScope('store')->find($orderId);

        $html = $this->as()->get("/api/admin/pos/orders/{$orderId}/receipt")->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')->getContent();
        $this->assertStringContainsString('#'.$order->number, $html);
        $this->assertStringContainsString('Paris shop', $html);
        $this->assertStringContainsString('Merci !', $html);
        $this->assertStringContainsString('80mm', $html);
        $this->assertStringContainsString('<svg', $html);
        $this->assertStringContainsString('Rose Ring', $html);
        $this->as()->get("/api/admin/pos/orders/{$orderId}/receipt?size=a4")->assertOk()->assertSee('A4', false);
    }

    public function test_staff_without_the_pos_permission_is_forbidden(): void
    {
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'S', 'email' => 's@example.com', 'password' => 'secret-pass', 'store_name' => 'Other'])->assertCreated();
        $staffId = User::where('email', 's@example.com')->value('id');
        Store::find($this->a['store_id'])->users()->attach($staffId, ['role' => 'staff', 'permissions' => json_encode(['orders'])]);

        $this->as($res['token'])->getJson('/api/admin/pos/bootstrap')->assertForbidden();
        $this->as($res['token'])->postJson('/api/admin/pos/shifts/open', ['register_id' => $this->registerId, 'opening_cash' => 0])->assertForbidden();

        DB::table('store_user')->where('store_id', $this->a['store_id'])->where('user_id', $staffId)->update(['permissions' => json_encode(['pos'])]);
        $this->as($res['token'])->getJson('/api/admin/pos/bootstrap')->assertOk()->assertJsonPath('register.id', $this->registerId);
    }

    public function test_analytics_splits_sales_by_channel_and_location(): void
    {
        $this->openShift();
        $this->sell()->assertCreated();                      // pos 40
        $this->sell([], 2)->assertCreated();                 // pos 80
        $this->as()->postJson('/api/admin/orders/manual', [  // a phone order → online 40
            'email' => 'phone@example.com', 'items' => [['variant_id' => $this->variantId, 'quantity' => 1]], 'payment' => 'paid',
        ])->assertCreated()->assertJsonPath('data.channel', 'online');

        $res = $this->as()->getJson('/api/admin/analytics?days=7')->assertOk();
        $channels = collect($res->json('channels'))->keyBy('channel');
        $this->assertSame(2, $channels['pos']['orders']);
        $this->assertSame('120.00', $channels['pos']['revenue']);
        $this->assertSame('60.00', $channels['pos']['aov']);
        $this->assertSame('40.00', $channels['online']['revenue']);
        $this->assertSame(75.0, (float) $channels['pos']['share']);
        $shop = collect($res->json('locations'))->firstWhere('location_id', $this->shopId);
        $this->assertSame('120.00', $shop['revenue']);
        $this->assertSame(2, $shop['pos_orders']);

        $this->as()->getJson('/api/admin/orders?channel=pos')->assertOk()->assertJsonCount(2, 'data');
        $this->as()->getJson('/api/admin/pos/orders?register_id='.$this->registerId)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.channel', 'pos');
        $customer = Customer::withoutGlobalScope('store')->where('email', 'phone@example.com')->value('id');
        $this->as()->getJson("/api/admin/customers/{$customer}")->assertOk()->assertJsonPath('data.channels.0.channel', 'online');

        // The AI manager reads the same split
        $report = (new \App\Operator\Tools(Store::find($this->a['store_id']), new \App\Models\OperatorRun, []))->call('channel_report', []);
        $this->assertSame('pos', collect($report['channels'])->sortByDesc(fn ($c) => $c['last_30_days']['orders'])->first()['channel']);
        $this->assertSame('PAR', collect($report['locations'])->firstWhere('location_id', $this->shopId)['code']);
    }

    public function test_backfill_maps_existing_order_sources_to_channels(): void
    {
        $make = fn (array $attrs) => DB::table('orders')->insertGetId([
            'store_id' => $this->a['store_id'], 'number' => random_int(2000, 99999), 'token' => (string) \Illuminate\Support\Str::uuid(), 'email' => 'x@example.com',
            'currency' => 'USD', 'subtotal' => 100, 'total' => 100, 'shipping_address' => '{}', 'payment_gateway' => 'manual', 'financial_status' => 'paid', 'fulfillment_status' => 'unfulfilled',
            'created_at' => now(), 'updated_at' => now(), ...$attrs,
        ]);
        $company = DB::table('companies')->insertGetId(['store_id' => $this->a['store_id'], 'name' => 'Boutique SARL', 'created_at' => now(), 'updated_at' => now()]);
        $web = $make(['source' => null]);
        $admin = $make(['source' => 'admin']);
        $quote = $make(['source' => 'quote', 'company_id' => $company]);
        $b2bAdmin = $make(['source' => 'admin', 'company_id' => $company]);
        $api = $make(['source' => 'api']);
        $sub = $make(['source' => 'subscription', 'subscription_id' => 1]);

        (require database_path('migrations/2026_12_07_200000_pos.php'))->backfill();

        $channel = fn (int $id) => DB::table('orders')->where('id', $id)->value('channel');
        $this->assertSame('online', $channel($web));
        $this->assertSame('online', $channel($admin));
        $this->assertSame('b2b', $channel($quote));
        $this->assertSame('b2b', $channel($b2bAdmin));
        $this->assertSame('api', $channel($api));
        $this->assertSame('subscription', $channel($sub));
    }
}
