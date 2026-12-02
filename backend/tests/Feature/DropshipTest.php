<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\ProductSource;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Ops\Doctor;
use App\Orders\Dropship;
use App\Tenancy\CurrentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Orders › 代发采购: paid orders of collected products to buy from the supplier, marked ordered, late ones flagged. */
class DropshipTest extends TestCase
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

    private function variant(string $title, ?string $source): ProductVariant
    {
        $id = $this->as()->postJson('/api/admin/products', ['title' => $title, 'price' => 40, 'inventory' => 50, 'status' => 'active'])->assertCreated()->json('data.variants.0.id');
        $v = ProductVariant::withoutGlobalScope('store')->find($id);
        $v->forceFill(['cost' => 900])->save();
        if ($source) {
            ProductSource::withoutGlobalScope('store')->forceCreate(['store_id' => $this->a['store_id'], 'product_id' => $v->product_id, 'url' => $source,
                'url_hash' => sha1($source), 'platform' => '1688', 'currency' => 'CNY']);
        }

        return $v;
    }

    private function order(ProductVariant $v, array $attrs = []): Order
    {
        static $n = 1000;
        $n++;
        $o = Order::withoutGlobalScope('store')->forceCreate([
            'store_id' => $this->a['store_id'], 'number' => $n, 'token' => bin2hex(random_bytes(16)), 'email' => "b{$n}@x.test",
            'shipping_address' => ['first_name' => 'Ana', 'last_name' => 'Lima', 'address1' => '1 Main St', 'city' => 'Austin', 'province' => 'TX', 'zip' => '73301', 'country' => 'US', 'phone' => '+1 555 0100'],
            'shipping_method' => ['name' => 'Standard Shipping'], 'payment_gateway' => 'stripe', 'currency' => 'USD', 'exchange_rate' => 1,
            'subtotal' => 4000, 'total' => 4000, 'financial_status' => 'paid', 'paid_at' => now(), 'fulfillment_status' => 'unfulfilled', ...$attrs,
        ]);
        $o->items()->create(['store_id' => $this->a['store_id'], 'product_id' => $v->product_id, 'variant_id' => $v->id, 'title' => $v->product->title,
            'variant_title' => 'Gold / 7', 'price' => 4000, 'quantity' => 2, 'total' => 8000]);

        return $o;
    }

    public function test_paid_orders_of_collected_products_are_listed_to_buy_then_marked_ordered(): void
    {
        $ring = $this->variant('Pearl Ring', 'https://detail.1688.com/offer/123.html');
        $own = $this->variant('Own Stock Bag', null);
        $paid = $this->order($ring);
        $cod = $this->order($ring, ['payment_gateway' => 'cod', 'financial_status' => 'pending', 'paid_at' => null]);   // cash on delivery ships before payment
        $this->order($ring, ['financial_status' => 'pending', 'paid_at' => null]);           // not paid yet
        $this->order($ring, ['cancelled_at' => now()]);                                      // cancelled
        $this->order($ring, ['fulfillment_status' => 'fulfilled']);                          // already shipped
        $this->order($ring, ['pickup_status' => 'preparing']);                               // picked up in a shop
        $this->order($own);                                                                  // not a collected product

        $r = $this->as()->getJson('/api/admin/dropship')->assertOk();
        $this->assertEqualsCanonicalizing([$paid->id, $cod->id], array_column($r->json('data'), 'id'));
        $row = collect($r->json('data'))->firstWhere('id', $paid->id);
        $this->assertSame('https://detail.1688.com/offer/123.html', $row['lines'][0]['supplier']['url']);
        $this->assertSame('Gold / 7', $row['lines'][0]['variant']);
        $this->assertSame(2, $row['lines'][0]['quantity']);
        $this->assertSame('9.00', $row['lines'][0]['unit_cost']);
        $this->assertSame("Ana Lima\n1 Main St\nAustin, TX, 73301\nUS\nTel: +1 555 0100", $row['address']);
        $this->assertFalse($row['late']);

        // Bought from the supplier: moves to "ordered", with the supplier's order number and the real cost
        $this->as()->postJson("/api/admin/dropship/{$paid->id}/ordered", ['supplier_ref' => '1688-998877', 'cost' => 21.5])
            ->assertOk()->assertJsonPath('counts.to_buy', 1)->assertJsonPath('counts.ordered', 1);
        $ordered = $this->as()->getJson('/api/admin/dropship?status=ordered')->json('data.0');
        $this->assertSame('1688-998877', $ordered['supplier_order']['ref']);
        $this->assertSame('21.50', $ordered['supplier_order']['cost']);
        $this->assertTrue($paid->events()->where('type', 'supplier_ordered')->exists());

        // Shipped: off the list; undo puts an unshipped one back
        $this->as()->deleteJson("/api/admin/dropship/{$paid->id}/ordered")->assertOk()->assertJsonPath('counts.to_buy', 2);
        $paid->forceFill(['fulfillment_status' => 'fulfilled'])->save();
        $this->as()->getJson('/api/admin/dropship')->assertJsonPath('counts.to_buy', 1);

        // An order that needs nothing from a supplier can't be marked
        $this->as()->postJson("/api/admin/dropship/{$paid->id}/ordered", [])->assertJsonValidationErrors('order');
        // The home page lists it as a to-do
        $todo = collect($this->as()->getJson('/api/admin/dashboard')->json('todos'))->firstWhere('key', 'dropship');
        $this->assertSame(['key' => 'dropship', 'count' => 1, 'route' => 'dropship'], $todo);
    }

    public function test_orders_not_bought_within_a_day_are_late_for_the_self_check(): void
    {
        $ring = $this->variant('Pearl Ring', 'https://detail.1688.com/offer/123.html');
        $this->order($ring, ['paid_at' => now()->subHours(Dropship::BUY_WITHIN_HOURS + 2)]);
        $this->order($ring);

        $store = Store::find($this->a['store_id']);
        app(CurrentStore::class)->set($store);
        $this->assertSame(1, app(Dropship::class)->counts()['late']);
        $issue = collect(app(Doctor::class)->run($store)['issues'])->firstWhere('code', 'dropship_late');
        $this->assertSame('critical', $issue['level']);
        $this->assertSame('dropship', $issue['route']);
        $this->assertTrue(collect($this->as()->getJson('/api/admin/dropship')->json('data'))->contains('late', true));
    }
}
