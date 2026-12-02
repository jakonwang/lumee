<?php

namespace Tests\Feature;

use App\Ai\AiModels;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Operator\Memory;
use App\Profit\ProfitReport;
use App\Profit\ProfitSettings;
use App\Tenancy\CurrentStore;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Profit ledger (利润台账): cost snapshots on order lines, profit after fees, shipping, returns, ads and AI. */
class ProfitTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
    }

    private function as(): static
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json']);
    }

    private function store(): Store
    {
        $s = Store::find($this->a['store_id']);
        app(CurrentStore::class)->set($s);

        return $s;
    }

    /** A product selling at $price with a $cost (major units); returns the variant */
    private function variant(string $title, float $price, float $cost): ProductVariant
    {
        $id = $this->as()->postJson('/api/admin/products', ['title' => $title, 'price' => $price, 'inventory' => 50, 'status' => 'active'])->assertCreated()->json('data.variants.0.id');
        ProductVariant::withoutGlobalScope('store')->whereKey($id)->update(['cost' => (int) round($cost * 100)]);

        return ProductVariant::withoutGlobalScope('store')->find($id);
    }

    private function order(ProductVariant $v, int $qty, array $attrs = []): Order
    {
        static $n = 1000;
        $n++;
        $total = $v->getAttributes()['price'] * $qty;
        $order = Order::withoutGlobalScope('store')->forceCreate([
            'store_id' => $this->a['store_id'], 'number' => $n, 'token' => bin2hex(random_bytes(16)), 'email' => "b{$n}@x.test",
            'shipping_address' => ['name' => "Buyer {$n}", 'country' => 'US'], 'payment_gateway' => 'stripe', 'currency' => 'USD', 'exchange_rate' => 1,
            'subtotal' => $total, 'total' => $total, 'financial_status' => 'paid', 'fulfillment_status' => 'unfulfilled', ...$attrs,
        ]);
        $order->items()->create(['store_id' => $this->a['store_id'], 'product_id' => $v->product_id, 'variant_id' => $v->id, 'title' => $v->product->title,
            'price' => $v->getAttributes()['price'], 'quantity' => $qty, 'total' => $total]);

        return $order;
    }

    public function test_profit_after_goods_fees_shipping_returns_ads_and_ai(): void
    {
        $store = $this->store();
        ProfitSettings::save($store, ['shipping_cost_per_order' => 5, 'payment_fee_pct' => 3.5, 'payment_fee_fixed' => 0.30, 'return_reserve_pct' => 5]);
        $ring = $this->variant('Pearl Ring', 50, 20);
        $order = $this->order($ring, 2);   // $100 paid, goods 2 × $20

        // The line keeps the cost at the time of sale; a later cost change doesn't rewrite it
        $this->assertSame(2000, $order->items()->first()->unit_cost);
        ProductVariant::withoutGlobalScope('store')->whereKey($ring->id)->update(['cost' => 4500]);

        // A fully refunded order adds nothing
        $refunded = $this->order($ring, 1, ['financial_status' => 'refunded', 'refunded_total' => 5000]);
        $refunded->items()->update(['refunded_quantity' => 1]);
        // An unpaid order doesn't count
        $this->order($ring, 1, ['financial_status' => 'pending']);

        DB::table('ad_spend')->insert(['store_id' => $store->id, 'date' => now()->toDateString(), 'platform' => 'meta', 'campaign' => '',
            'spend' => 1000, 'currency' => 'USD', 'amount' => 1000, 'created_at' => now(), 'updated_at' => now()]);
        AiModels::record($store, 'collect', AiModels::OPUS, ['input' => 250_000]);   // $1

        $today = CarbonImmutable::now();
        $t = app(ProfitReport::class)->build($store, $today->subDays(29)->startOfDay(), $today->endOfDay())['totals'];
        $this->assertSame(2, $t['orders']);
        $this->assertSame(10000, $t['revenue']);
        $this->assertSame(4000, $t['goods']);
        // $100 × 3.5% + $0.30 on the kept order; the refunded one paid its fee too ($50 × 3.5% + $0.30): fees are not returned
        $this->assertSame(380 + 205, $t['fees']);
        $this->assertSame(1000, $t['shipping']);              // $5 × 2 shipped orders (the refunded one was shipped too)
        $this->assertSame(500, $t['reserve']);                // 5% of net sales
        $this->assertSame(10000 - 4000 - 585 - 1000 - 500, $t['contribution']);
        $this->assertSame(1000, $t['ads']);
        $this->assertSame(100, $t['ai']);
        $this->assertSame($t['contribution'] - 1000 - 100, $t['profit']);

        // The AI manager's KPIs read the same ledger
        $from = $today->startOfMonth();
        $this->assertSame($t['contribution_margin'], Memory::actual($store, 'margin', null, $from, $today));
        $this->assertSame(round($t['profit'] / 100, 2), Memory::actual($store, 'profit', null, $from, $today));
    }

    public function test_losing_products_and_missing_costs_are_flagged_and_settings_saved(): void
    {
        $store = $this->store();
        $cheap = $this->variant('Cheap Hoop', 10, 9);   // $1 margin before fees and shipping
        $this->order($cheap, 1);
        $free = $this->variant('No Cost Chain', 30, 0);
        ProductVariant::withoutGlobalScope('store')->whereKey($free->id)->update(['cost' => null]);
        $this->order($free->fresh(), 1);

        $r = $this->as()->getJson('/api/admin/profit?days=30')->assertOk();
        $this->assertSame('USD', $r->json('currency'));
        $products = collect($r->json('products'));
        $this->assertTrue((float) $products->firstWhere('label', 'Cheap Hoop')['contribution'] < 0);
        $notes = implode(' ', $r->json('notes'));
        $this->assertStringContainsString('运费成本', $notes);       // shipping cost not set
        $this->assertStringContainsString('没有成本价', $notes);     // one line without a cost
        $this->assertStringContainsString('卖一单亏一单', $notes);

        $this->as()->putJson('/api/admin/profit/settings', ['shipping_cost_per_order' => 4.5, 'return_reserve_pct' => 80])->assertStatus(422);
        $this->as()->putJson('/api/admin/profit/settings', ['shipping_cost_per_order' => 4.5])->assertOk()->assertJsonPath('settings.shipping_cost_per_order', 4.5);
        $this->assertSame(4.5, ProfitSettings::get($store->fresh())['shipping_cost_per_order']);
        $this->assertStringNotContainsString('运费成本', implode(' ', $this->as()->getJson('/api/admin/profit')->json('notes')));
    }
}
