<?php

namespace Tests\Feature;

use App\Goals\GoalPlanner;
use App\Models\OperatorMemory;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Operator\Operator;
use App\Operator\OperatorSettings;
use App\Tenancy\CurrentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 经营目标: a profit target worked back into orders, visitors, pace, bottlenecks and today's quotas. */
class GoalPlannerTest extends TestCase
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

    /** $n paid orders today of one $price product costing $cost (major units) */
    private function sales(int $n, float $price, float $cost): void
    {
        $id = $this->as()->postJson('/api/admin/products', ['title' => 'Ring', 'price' => $price, 'inventory' => 500, 'status' => 'active'])->json('data.variants.0.id');
        $v = ProductVariant::withoutGlobalScope('store')->find($id);
        $v->forceFill(['cost' => (int) round($cost * 100)])->save();
        for ($i = 0; $i < $n; $i++) {
            $total = (int) round($price * 100);
            $o = Order::withoutGlobalScope('store')->forceCreate(['store_id' => $this->a['store_id'], 'number' => 2000 + $i, 'token' => bin2hex(random_bytes(16)),
                'email' => "b{$i}@x.test", 'shipping_address' => ['country' => 'US'], 'payment_gateway' => 'manual', 'currency' => 'USD', 'exchange_rate' => 1,
                'subtotal' => $total, 'total' => $total, 'financial_status' => 'paid', 'fulfillment_status' => 'unfulfilled']);
            $o->items()->create(['store_id' => $this->a['store_id'], 'product_id' => $v->product_id, 'variant_id' => $v->id, 'title' => 'Ring', 'price' => $total, 'quantity' => 1, 'total' => $total]);
        }
    }

    public function test_a_profit_target_is_worked_back_with_careful_assumptions_and_becomes_kpis(): void
    {
        $this->travelTo(now()->startOfMonth()->addDays(14)->setHour(12));
        $this->as()->putJson('/api/admin/operator/goals', ['monthly_profit' => 1000, 'ad_budget_month' => 300, 'ai_budget_usd' => 20, 'min_margin_pct' => 30, 'focus' => 'US pearls'])
            ->assertOk()->assertJsonPath('set', true);
        $p = $this->as()->getJson('/api/admin/operator/goals')->assertOk()->json();

        // No sales yet: $40 orders at 35% contribution = $14 an order, 1% conversion, $0.60 an ad visit
        $this->assertSame(14, (int) $p['assumptions']['contribution_per_order']);
        $this->assertSame(1320, (int) $p['month_needs']['contribution']);      // 1000 profit + 300 ads + 20 AI
        $this->assertSame(95, $p['month_needs']['orders']);                      // ceil(1320 / 14)
        $this->assertSame(9500, $p['month_needs']['visitors']);                  // 95 at 1%
        $this->assertSame(500, $p['month_needs']['paid_visitors']);              // $300 / $0.60
        $this->assertSame(9000, $p['month_needs']['organic_visitors']);
        $this->assertSame('push', $p['mode']);                                   // nothing earned halfway through the month
        $this->assertSame(['publish_per_day' => 5, 'seo_pages_per_day' => 3, 'sourcing_searches_per_day' => 3, 'enroll_per_day' => 30], $p['quotas']);
        $this->assertContains('catalog', array_column($p['bottlenecks'], 'code'));

        // The AI budget is the manager's monthly budget; profit and margin are pinned KPIs it is measured on
        $store = $this->store();
        $this->assertSame(20.0, (float) OperatorSettings::get($store)['max_usd_per_month']);
        $kpis = OperatorMemory::where('kind', 'kpi')->where('source', 'goal')->get();
        $this->assertEqualsCanonicalizing(['profit', 'margin'], $kpis->pluck('data.metric')->all());
        $this->assertSame(1000, (int) $kpis->firstWhere('data.metric', 'profit')->data['target']);

        // Quotas never go past the merchant's own limits
        OperatorSettings::save($store, ['limits' => ['publish_per_day' => 2]]);
        $this->assertSame(2, app(GoalPlanner::class)->plan($store->fresh())['quotas']['publish_per_day']);

        // The AI manager sees the plan in its daily facts
        $facts = app(Operator::class)->snapshot($store->fresh(), OperatorSettings::get($store->fresh()));
        $this->assertStringContainsString('"todays_quotas"', $facts);
        $this->assertStringContainsString('US pearls', $facts);

        // No target: the profit KPI goes away
        $this->as()->putJson('/api/admin/operator/goals', ['monthly_profit' => 0])->assertOk()->assertJsonPath('set', false);
        $this->assertFalse(OperatorMemory::where('source', 'goal')->get()->contains(fn ($m) => $m->data['metric'] === 'profit'));
    }

    public function test_real_sales_replace_the_assumptions_and_set_the_pace(): void
    {
        $this->travelTo(now()->startOfMonth()->addDays(14)->setHour(12));
        $store = $this->store();
        GoalPlanner::save($store, ['monthly_profit' => 100, 'min_margin_pct' => 30]);
        $this->sales(6, 50, 10);   // $40 contribution an order (no fees on manual payments, no shipping cost set)

        $p = app(GoalPlanner::class)->plan($store->fresh());
        $this->assertTrue($p['assumptions']['from_actuals']['orders']);
        $this->assertEquals(37.5, $p['assumptions']['contribution_per_order']);   // $50 − $10 goods − 5% reserve
        $this->assertSame('hold', $p['mode']);                                    // well ahead of a $100 month
        $this->assertTrue($p['month']['on_track']);

        // Selling at a thin margin: fix prices first
        GoalPlanner::save($store->fresh(), ['min_margin_pct' => 80]);
        $p = app(GoalPlanner::class)->plan($store->fresh());
        $this->assertSame('margin', $p['mode']);
        $this->assertSame('margin', $p['bottlenecks'][0]['code']);
        $this->assertSame(1, $p['quotas']['publish_per_day']);
    }
}
