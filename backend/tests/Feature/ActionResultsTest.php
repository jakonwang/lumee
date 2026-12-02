<?php

namespace Tests\Feature;

use App\Models\OperatorAction;
use App\Models\OperatorRun;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Operator\ActionResults;
use App\Operator\Operator;
use App\Operator\OperatorSettings;
use App\Tenancy\CurrentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 动作效果: what the AI manager's products and SEO pages brought since, judged for the weekly review. */
class ActionResultsTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private int $run;

    protected function setUp(): void
    {
        parent::setUp();
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
        app(CurrentStore::class)->set(Store::find($this->a['store_id']));
        $this->run = OperatorRun::create(['trigger' => 'schedule', 'kind' => 'daily', 'status' => 'done'])->id;
    }

    private function as(): static
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json']);
    }

    private function product(string $title): ProductVariant
    {
        $id = $this->as()->postJson('/api/admin/products', ['title' => $title, 'price' => 40, 'inventory' => 50, 'status' => 'active'])->json('data.variants.0.id');
        $v = ProductVariant::withoutGlobalScope('store')->find($id);
        $v->forceFill(['cost' => 1000])->save();

        return $v;
    }

    private function action(string $tool, string $type, int $id, int $daysAgo): void
    {
        $a = new OperatorAction(['tool' => $tool, 'status' => 'ok', 'reason' => 'x', 'input' => [], 'subject_type' => $type, 'subject_id' => $id]);
        $a->forceFill(['store_id' => $this->a['store_id'], 'run_id' => $this->run, 'created_at' => now()->subDays($daysAgo), 'updated_at' => now()->subDays($daysAgo)])->save();
    }

    private function seoPage(string $slug): int
    {
        return DB::table('seo_pages')->insertGetId(['store_id' => $this->a['store_id'], 'locale' => 'en', 'keyword' => $slug, 'slug' => $slug, 'title' => ucfirst($slug),
            'heading' => $slug, 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_each_action_is_judged_by_what_it_brought(): void
    {
        $selling = $this->product('Pearl Necklace');
        $viewed = $this->product('Silver Ring');
        $new = $this->product('New Earrings');
        $this->action('publish_product', 'product', $selling->product_id, 10);
        $this->action('publish_product', 'product', $viewed->product_id, 10);
        $this->action('publish_product', 'product', $new->product_id, 2);
        DB::table('product_market_stats')->insert(['store_id' => $this->a['store_id'], 'product_id' => $viewed->product_id, 'market_id' => 0, 'date' => now()->subDays(3)->toDateString(), 'views' => 45, 'carts' => 0]);
        $o = Order::withoutGlobalScope('store')->forceCreate(['store_id' => $this->a['store_id'], 'number' => 1001, 'token' => bin2hex(random_bytes(16)), 'email' => 'b@x.test',
            'shipping_address' => ['country' => 'US'], 'payment_gateway' => 'manual', 'currency' => 'USD', 'exchange_rate' => 1,
            'subtotal' => 8000, 'total' => 8000, 'financial_status' => 'paid', 'fulfillment_status' => 'unfulfilled']);
        $o->items()->create(['store_id' => $this->a['store_id'], 'product_id' => $selling->product_id, 'variant_id' => $selling->id, 'title' => 'Pearl Necklace', 'price' => 4000, 'quantity' => 2, 'total' => 8000]);

        $quiet = $this->seoPage('pearl-necklace-gift');
        $busy = $this->seoPage('silver-rings');
        $this->action('create_seo_page', 'seo_page', $quiet, 20);
        $this->action('create_seo_page', 'seo_page', $busy, 20);
        DB::table('analytics_sessions')->insert(['store_id' => $this->a['store_id'], 'token' => str_repeat('a', 36), 'visitor' => str_repeat('b', 36),
            'landing_path' => '/s/silver-rings', 'source' => 'search', 'started_at' => now(), 'last_seen_at' => now()]);

        $r = app(ActionResults::class)->report(Store::find($this->a['store_id']));
        $by = collect($r['best'])->merge($r['not_working'])->keyBy('title');
        $this->assertSame('earning', $by['Pearl Necklace']['verdict']);
        $this->assertEquals(60.0, $by['Pearl Necklace']['gross_profit']);   // $80 sold − 2 × $10 goods
        $this->assertSame('no_sales', $by['Silver Ring']['verdict']);
        $this->assertSame('no_visits', $by['Pearl-necklace-gift']['verdict']);
        $this->assertFalse($by->has('New Earrings'));                       // too early to judge

        $publish = collect($r['tools'])->firstWhere('tool', 'publish_product');
        $this->assertSame([3, 2, 1, 1], [$publish['actions'], $publish['judged'], $publish['working'], $publish['orders']]);
        $seo = collect($r['tools'])->firstWhere('tool', 'create_seo_page');
        $this->assertSame([1, 1], [$seo['working'], $seo['visits']]);

        // The admin shows it; the weekly review is built on it
        $this->as()->getJson('/api/admin/operator/action-results')->assertOk()->assertJsonPath('tools.0.tool', 'publish_product');
        $store = Store::find($this->a['store_id']);
        $weekly = app(Operator::class)->snapshot($store, OperatorSettings::get($store), 'weekly');
        $this->assertStringContainsString('"action_results"', $weekly);
        $this->assertStringContainsString('Silver Ring', $weekly);
        $this->assertStringNotContainsString('"action_results"', app(Operator::class)->snapshot($store, OperatorSettings::get($store), 'daily'));
    }

    public function test_a_crossed_out_price_never_really_charged_is_flagged(): void
    {
        $id = $this->as()->postJson('/api/admin/products', ['title' => 'Hoops', 'price' => 40, 'compare_at_price' => 80, 'inventory' => 5, 'status' => 'active'])
            ->assertCreated()->json('data.variants.0.id');
        $this->assertSame(1, \App\Catalog\PriceHistory::unbackedCompareAt()->count());   // never sold at $80
        $issue = collect(app(\App\Ops\Doctor::class)->run(Store::find($this->a['store_id']))['issues'])->firstWhere('code', 'compare_at');
        $this->assertSame('products', $issue['route']);

        // It really sold at $80, then went on sale at $40: a genuine reference price
        $v = ProductVariant::withoutGlobalScope('store')->find($id);
        $v->update(['price' => 8000]);
        $v->update(['price' => 4000]);
        $this->assertSame(0, \App\Catalog\PriceHistory::unbackedCompareAt()->count());

        // Ninety days later that price is too old to compare with
        $this->travel(\App\Catalog\PriceHistory::REFERENCE_DAYS + 1)->days();
        $this->assertSame(1, \App\Catalog\PriceHistory::unbackedCompareAt()->count());
    }
}
