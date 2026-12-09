<?php

namespace Tests\Feature;

use App\LeadFinder\LeadAi;
use App\Models\ContentExperiment;
use App\Models\Discount;
use App\Models\MarketPrice;
use App\Models\OperatorAction;
use App\Models\OperatorRun;
use App\Models\OperatorTask;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\PurchaseOrder;
use App\Models\Store;
use App\Models\Supplier;
use App\Operator\OperatorSettings;
use App\Operator\ToolRegistry;
use App\Operator\Tools;
use App\Supply\Purchasing;
use App\Tenancy\CurrentStore;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** AI store manager, store-wide toolkit: each area's guardrails (enforced in code), happy path and undo, order exceptions, merchant tasks. */
class OperatorToolkitTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    /** Every toolkit area on, every toolkit tool on its own (approval is tested separately) */
    private const ALL_ON = ['areas' => ['pricing' => true, 'inventory' => true, 'promotions' => true, 'content' => true, 'service' => true,
        'orders' => true, 'ads' => true, 'testing' => true, 'tasks' => true, 'social' => true]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-12-01 15:00:00');
        Queue::fake();
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function at(string $time): void
    {
        Carbon::setTestNow($time);
        CarbonImmutable::setTestNow($time);
    }

    private function as(?array $who = null): static
    {
        $who ??= $this->a;
        $this->app['auth']->forgetGuards();
        app(CurrentStore::class)->set(null);

        return $this->withHeaders(['Authorization' => 'Bearer '.$who['token'], 'X-Store-Id' => (string) $who['store_id'], 'Accept' => 'application/json']);
    }

    private function store(): Store
    {
        $s = Store::find($this->a['store_id']);
        app(CurrentStore::class)->set($s);

        return $s;
    }

    private function tools(array $settings = []): Tools
    {
        $store = $this->store();
        OperatorSettings::save($store, array_replace_recursive(self::ALL_ON, $settings));
        $run = OperatorRun::create(['trigger' => 'manual', 'status' => 'running']);

        return new Tools($store->fresh(), $run, OperatorSettings::get($store->fresh()));
    }

    /** A product on sale; price and cost in the store currency (major units) */
    private function product(string $title, float $price, ?float $cost, array $attrs = []): Product
    {
        $id = $this->as()->postJson('/api/admin/products', ['title' => $title, 'price' => $price, 'inventory' => 5, 'status' => 'active'])->assertCreated()->json('data.id');
        ProductVariant::withoutGlobalScopes()->where('product_id', $id)->update(['cost' => $cost === null ? null : (int) round($cost * 100)]);
        if ($attrs) {
            Product::withoutGlobalScopes()->whereKey($id)->update($attrs);
        }
        $this->store();

        return Product::with('variants')->find($id);
    }

    private function market(): int
    {
        return $this->as()->postJson('/api/admin/markets', [
            'name' => 'Mexico', 'handle' => 'mx', 'countries' => ['MX'], 'currency' => 'MXN', 'default_locale' => 'es', 'locales' => [],
            'price_adjustment' => 0, 'rounding' => 'none', 'exchange_rate' => 20, 'enabled' => true,
        ])->assertCreated()->json('data.id');
    }

    private function order(array $attrs = []): Order
    {
        static $n = 1000;
        $n++;

        return Order::withoutGlobalScope('store')->forceCreate([
            'store_id' => $this->a['store_id'], 'number' => $n, 'token' => bin2hex(random_bytes(16)), 'email' => "b{$n}@x.test",
            'shipping_address' => ['name' => "Buyer {$n}", 'country' => 'US'], 'payment_gateway' => 'stripe', 'currency' => 'USD',
            'subtotal' => 2500, 'total' => 2500, 'financial_status' => 'paid', 'fulfillment_status' => 'unfulfilled', ...$attrs,
        ]);
    }

    public function test_market_price_respects_margin_floor_and_step_and_can_be_undone(): void
    {
        $mx = $this->market();
        $p = $this->product('Pearl Ring', 30, 16);   // 600 MXN at rate 20; cost 320 MXN
        $v = $p->variants->first();
        $tools = $this->tools(['permissions' => ['set_market_price' => 'auto']]);

        $r = $tools->call('list_market_prices', ['product_id' => $p->id]);
        $this->assertSame(600.0, $r['variants'][0]['markets'][0]['price']);
        $this->assertSame(46.7, $r['variants'][0]['markets'][0]['margin_pct']);

        $low = $tools->call('set_market_price', ['variant_id' => $v->id, 'market_id' => $mx, 'price' => 520, 'reason' => '测试']);
        $this->assertSame('error', $low['status']);
        $this->assertStringContainsString('底线 40%', $low['error']);
        $step = $tools->call('set_market_price', ['variant_id' => $v->id, 'market_id' => $mx, 'price' => 720, 'reason' => '测试']);
        $this->assertSame('error', $step['status']);
        $this->assertStringContainsString('单次上限 15%', $step['error']);
        $this->assertSame(0, MarketPrice::count());

        $ok = $tools->call('set_market_price', ['variant_id' => $v->id, 'market_id' => $mx, 'price' => 660, 'reason' => '墨西哥卖得好，小幅提价']);
        $this->assertSame('ok', $ok['status']);
        $this->assertSame(66000, MarketPrice::where('variant_id', $v->id)->value('price'));
        $this->assertSame(66000, (int) DB::table('variant_price_history')->where('product_variant_id', $v->id)->where('market_id', $mx)->value('price'));

        $tools->undo(OperatorAction::findOrFail($ok['action_id']));
        $this->assertSame(0, MarketPrice::count());   // there was no fixed price before: it follows the store price again

        // Default: needs approval, and a request that breaks a guardrail is refused right away
        $ask = $this->tools(['permissions' => ['set_market_price' => 'approve']]);
        $this->assertSame('error', $ask->call('set_market_price', ['variant_id' => $v->id, 'market_id' => $mx, 'price' => 300, 'reason' => 'x'])['status']);
        $pending = $ask->call('set_market_price', ['variant_id' => $v->id, 'market_id' => $mx, 'price' => 630, 'reason' => 'x']);
        $this->assertSame('pending', $pending['status']);
        $this->assertEquals(600, OperatorAction::find($pending['approval_id'])->input['current_price']);
    }

    public function test_sales_and_discount_codes_stay_honest_and_within_limits(): void
    {
        $good = $this->product('Gold Hoops', 30, 10);
        $thin = $this->product('Thin Chain', 30, 16);
        $tools = $this->tools();
        $end = '2026-12-08T23:00:00';

        $this->assertStringContainsString('1–30%', $tools->call('create_sale', ['product_ids' => [$good->id], 'percent' => 40, 'ends_at' => $end, 'reason' => 'x'])['error']);
        $this->assertStringContainsString('14 天', $tools->call('create_sale', ['product_ids' => [$good->id], 'percent' => 20, 'ends_at' => '2026-12-31T00:00:00', 'reason' => 'x'])['error']);
        $this->assertStringContainsString('底线', $tools->call('create_sale', ['product_ids' => [$thin->id], 'percent' => 30, 'ends_at' => $end, 'reason' => 'x'])['error']);
        $this->assertSame(0, Promotion::count());

        $ok = $tools->call('create_sale', ['product_ids' => [$good->id], 'percent' => 20, 'ends_at' => $end, 'reason' => '圣诞前清一波库存']);
        $this->assertSame('ok', $ok['status']);
        $promo = Promotion::firstOrFail();
        $this->assertSame(['value' => 20, 'applies_to' => 'products', 'product_ids' => [$good->id], 'collection_ids' => [], 'countdown' => false], $promo->config);
        $this->assertTrue($promo->enabled);
        $tools->undo(OperatorAction::findOrFail($ok['action_id']));
        $this->assertFalse($promo->fresh()->enabled);

        $codes = $this->tools(['permissions' => ['create_discount_code' => 'auto']]);
        $this->assertSame('error', $codes->call('create_discount_code', ['code' => 'BIG50', 'type' => 'percentage', 'value' => 50, 'usage_limit' => 10, 'ends_at' => $end, 'reason' => 'x'])['status']);
        $this->assertSame('error', $codes->call('create_discount_code', ['code' => 'FIX', 'type' => 'fixed', 'value' => 20, 'usage_limit' => 10, 'ends_at' => $end, 'reason' => 'x'])['status']);
        $made = $codes->call('create_discount_code', ['code' => 'shop10', 'type' => 'percentage', 'value' => 10, 'usage_limit' => 50, 'ends_at' => $end, 'reason' => '门店活动']);
        $this->assertSame('ok', $made['status']);
        $this->assertSame('SHOP10', Discount::firstOrFail()->code);
        $this->assertSame('error', $codes->call('create_discount_code', ['code' => 'shop10', 'type' => 'percentage', 'value' => 10, 'usage_limit' => 50, 'ends_at' => $end, 'reason' => 'x'])['status']);   // the admin's own rules: unique
    }

    public function test_purchase_order_drafts_are_capped_and_sending_needs_approval(): void
    {
        $this->store();
        $supplier = Supplier::create(['name' => 'Yiwu Pearl Co', 'token' => Purchasing::newToken()]);
        $p = $this->product('Hot Pearl', 30, 10, ['test_status' => 'hot', 'supplier_id' => $supplier->id]);
        ProductVariant::withoutGlobalScopes()->where('product_id', $p->id)->update(['inventory_quantity' => 0]);
        $v = $p->variants->first();

        $list = $this->tools()->call('list_reorder_suggestions', []);
        $this->assertSame(10, $list['suppliers'][0]['lines'][0]['suggested']);

        $capped = $this->tools(['limits' => ['po_max_amount' => 200]]);
        $this->assertStringContainsString('单张上限', $capped->call('draft_purchase_order', ['supplier_id' => $supplier->id, 'lines' => [['variant_id' => $v->id, 'quantity' => 30]], 'reason' => 'x'])['error']);
        $tools = $this->tools(['limits' => ['po_max_amount' => 2000]]);
        $this->assertStringContainsString('最多订 30 件', $tools->call('draft_purchase_order', ['supplier_id' => $supplier->id, 'lines' => [['variant_id' => $v->id, 'quantity' => 31]], 'reason' => 'x'])['error']);

        $ok = $tools->call('draft_purchase_order', ['supplier_id' => $supplier->id, 'lines' => [['variant_id' => $v->id, 'quantity' => 20]], 'reason' => '爆款快断货']);
        $this->assertSame('ok', $ok['status']);
        $po = PurchaseOrder::findOrFail($ok['purchase_order_id']);
        $this->assertSame(['draft', 20000], [$po->status, (int) $po->total]);

        $send = $tools->call('send_purchase_order', ['purchase_order_id' => $po->id, 'reason' => 'x']);
        $this->assertSame('pending', $send['status']);   // sending to a supplier waits for the merchant
        $this->assertSame('draft', $po->fresh()->status);

        $tools->undo(OperatorAction::findOrFail($ok['action_id']));
        $this->assertSame('cancelled', $po->fresh()->status);
    }

    public function test_content_rewrite_keeps_a_version_and_undo_restores_it(): void
    {
        config(['services.anthropic.key' => 'test-key']);
        $p = $this->product('RING', 30, 10);
        $this->mock(LeadAi::class, function ($m) {
            $m->shouldReceive('json')->andReturn(['title' => 'Aurora Ring – Sterling Silver', 'description_html' => '<p>New</p>',
                'seo_title' => 'Aurora Ring', 'seo_description' => 'A ring.', 'notes' => []]);
        });
        $tools = $this->tools();
        $r = $tools->call('rewrite_product_content', ['product_id' => $p->id, 'focus' => 'title', 'reason' => '标题太短']);
        $this->assertSame('ok', $r['status']);
        $this->assertArrayHasKey('score_before', $r);
        $this->assertSame('Aurora Ring – Sterling Silver', Product::find($p->id)->getRawOriginal('title'));

        $tools->undo(OperatorAction::findOrFail($r['action_id']));
        $this->assertSame('RING', Product::find($p->id)->getRawOriginal('title'));
    }

    public function test_review_replies_follow_the_rating_and_can_be_undone(): void
    {
        $p = $this->product('Ring', 30, 10);
        $good = ProductReview::create(['product_id' => $p->id, 'author' => 'Ana López', 'email' => 'ana@x.test', 'rating' => 5, 'body' => 'Precioso', 'status' => 'published', 'locale' => 'es']);
        $bad = ProductReview::create(['product_id' => $p->id, 'author' => 'Tom', 'email' => 't@x.test', 'rating' => 2, 'body' => 'Tarnished fast', 'status' => 'published', 'locale' => 'en']);
        $tools = $this->tools();

        $this->assertSame($bad->id, $tools->call('list_reviews_to_answer', [])['reviews'][0]['review_id']);   // low ratings first
        $this->assertStringContainsString('reply_review_negative', $tools->call('reply_review_positive', ['review_id' => $bad->id, 'reply' => 'Thanks', 'reason' => 'x'])['error']);
        $this->assertStringContainsString('退款', $tools->call('reply_review_negative', ['review_id' => $bad->id, 'reply' => 'We will refund you.', 'reason' => 'x'])['error']);
        $this->assertSame('pending', $tools->call('reply_review_negative', ['review_id' => $bad->id, 'reply' => 'Sorry to hear that — please write to us.', 'reason' => 'x'])['status']);
        $this->assertNull($bad->fresh()->reply);

        $ok = $tools->call('reply_review_positive', ['review_id' => $good->id, 'reply' => '¡Gracias, Ana!', 'reason' => '感谢好评']);
        $this->assertSame('¡Gracias, Ana!', $good->fresh()->reply);
        $tools->undo(OperatorAction::findOrFail($ok['action_id']));
        $this->assertNull($good->fresh()->reply);
        $this->assertNull($good->fresh()->replied_at);

        // Messages to customers never go out on their own, even when the merchant picks "auto"
        $this->assertSame('approve', OperatorSettings::permission(['permissions' => ['draft_customer_message' => 'auto']], 'draft_customer_message'));
    }

    public function test_order_exceptions_and_hold_with_undo(): void
    {
        $this->store();
        $unpaid = $this->order(['financial_status' => 'pending', 'created_at' => now()->subHours(3)]);
        $this->order(['financial_status' => 'pending', 'created_at' => now()->subMinutes(30)]);   // too new
        $this->order(['financial_status' => 'pending', 'created_at' => now()->subHours(5), 'cancelled_at' => now()]);
        $risky = $this->order(['risk_level' => 'high', 'risk_score' => 80, 'risk_reasons' => [['code' => 'disposable_email', 'points' => 30, 'domain' => 'temp.io']]]);
        $late = $this->order(['created_at' => now()->subDays(4)]);
        $this->order(['created_at' => now()->subDays(4), 'fulfillment_status' => 'fulfilled']);
        $this->order(['created_at' => now()->subDays(1)]);
        $tools = $this->tools();

        $x = $tools->call('list_order_exceptions', []);
        $this->assertSame([$unpaid->id], array_column($x['unpaid'], 'order_id'));
        $this->assertSame([$risky->id], array_column($x['risky'], 'order_id'));
        $this->assertStringContainsString('temp.io', $x['risky'][0]['reasons'][0]);
        $this->assertSame([$late->id], array_column($x['delayed'], 'order_id'));   // paid, not shipped after 3 days
    }

    public function test_hold_release_reminder_and_flag(): void
    {
        $this->store();
        $risky = $this->order(['risk_level' => 'high']);
        $unpaid = $this->order(['financial_status' => 'pending', 'created_at' => now()->subHours(3)]);
        $tools = $this->tools();

        $hold = $tools->call('hold_order', ['order_id' => $risky->id, 'reason' => '临时邮箱+大额首单']);
        $this->assertTrue($risky->fresh()->risk_hold);
        $tools->undo(OperatorAction::findOrFail($hold['action_id']));
        $this->assertFalse($risky->fresh()->risk_hold);

        $tools->call('hold_order', ['order_id' => $risky->id, 'reason' => 'x']);
        $release = $this->tools(['permissions' => ['release_order_hold' => 'auto']])->call('release_order_hold', ['order_id' => $risky->id, 'reason' => 'x']);
        $this->assertSame('pending', $release['status']);   // locked to approval
        $this->assertTrue($risky->fresh()->risk_hold);

        $this->assertSame('ok', $tools->call('send_payment_reminder', ['order_id' => $unpaid->id, 'reason' => '提醒付款'])['status']);
        $this->assertStringContainsString('提醒过', $tools->call('send_payment_reminder', ['order_id' => $unpaid->id, 'reason' => 'x'])['error']);

        $flag = $tools->call('flag_for_merchant', ['order_id' => $risky->id, 'note' => '请电话核实收货地址', 'reason' => 'x']);
        $this->assertSame('ok', $flag['status']);
        $this->assertSame('open', OperatorTask::findOrFail($flag['task_id'])->status);
    }

    public function test_finishing_a_test_needs_conclusive_numbers(): void
    {
        $p = $this->product('Old Title', 30, 10);
        $tools = $this->tools();
        $start = $tools->call('start_title_test', ['product_id' => $p->id, 'title_b' => 'New Better Title', 'reason' => '测试新标题']);
        $this->assertSame('ok', $start['status']);
        $e = ContentExperiment::findOrFail($start['experiment_id']);

        $e->forceFill(['a_views' => 60, 'a_carts' => 3, 'b_views' => 60, 'b_carts' => 9])->save();
        $this->assertStringContainsString('数据还不够', $tools->call('finish_experiment', ['experiment_id' => $e->id, 'winner' => 'b', 'reason' => 'x'])['error']);
        $e->forceFill(['a_views' => 1000, 'a_carts' => 50, 'b_views' => 1000, 'b_carts' => 110])->save();
        $this->assertStringContainsString('b 版本更好', $tools->call('finish_experiment', ['experiment_id' => $e->id, 'winner' => 'a', 'reason' => 'x'])['error']);
        $this->assertSame('ok', $tools->call('finish_experiment', ['experiment_id' => $e->id, 'winner' => 'b', 'reason' => 'B 加购率高一倍'])['status']);
        $this->assertSame('New Better Title', Product::find($p->id)->getRawOriginal('title'));
        $this->assertSame('finished', $e->fresh()->status);
    }

    public function test_merchant_tasks_are_store_scoped(): void
    {
        $tools = $this->tools();
        $t = $tools->call('create_merchant_task', ['area' => 'offline', 'title' => '线下门店：把爆款珍珠耳环摆到橱窗', 'priority' => 'high', 'reason' => '门店销量高']);
        $this->assertSame('ok', $t['status']);
        $this->assertStringContainsString('一样的待办', $tools->call('create_merchant_task', ['area' => 'offline', 'title' => '线下门店：把爆款珍珠耳环摆到橱窗', 'reason' => 'x'])['error']);
        $this->assertCount(1, $tools->call('list_merchant_tasks', [])['open']);
        $this->assertSame('collection', $tools->call('product_line_report', [])['by']);

        $this->as()->getJson('/api/admin/operator/tasks')->assertOk()->assertJsonPath('open', 1)->assertJsonPath('data.0.priority', 'high');
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'B', 'email' => 'b@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop B'])->assertCreated();
        $b = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
        $this->as($b)->getJson('/api/admin/operator/tasks')->assertOk()->assertJsonCount(0, 'data');
        $this->as($b)->patchJson("/api/admin/operator/tasks/{$t['task_id']}", ['status' => 'done'])->assertNotFound();
        $this->as()->patchJson("/api/admin/operator/tasks/{$t['task_id']}", ['status' => 'done'])->assertOk()->assertJsonPath('data.status', 'done');
        $this->as()->patchJson("/api/admin/operator/tasks/{$t['task_id']}", ['status' => 'maybe'])->assertStatus(422);
    }

    public function test_tools_are_offered_only_when_their_area_is_on_and_not_switched_off(): void
    {
        $toolkit = array_keys(array_filter(ToolRegistry::all(), fn ($m) => $m['group'] && str_starts_with($m['group'], 'App\\Operator\\Toolkit\\')));
        $this->assertGreaterThanOrEqual(25, count($toolkit));
        $names = array_column($this->tools()->definitions(), 'name');
        foreach ($toolkit as $tool) {
            $this->assertContains($tool, $names, "{$tool} should be offered");
        }

        $names = array_column($this->tools(['areas' => ['pricing' => false], 'permissions' => ['create_sale' => 'off']])->definitions(), 'name');
        $this->assertNotContains('set_market_price', $names);
        $this->assertNotContains('create_sale', $names);
        $this->assertContains('create_discount_code', $names);
        $this->assertContains('list_market_prices', $names);   // reading never changes anything

        // Every action has a limit the merchant can set, and the settings know it
        foreach (ToolRegistry::actions() as $tool => $m) {
            if (in_array($tool, $toolkit, true)) {
                $this->assertArrayHasKey($m['limit'], OperatorSettings::DEFAULTS['limits'], $tool);
            }
        }
    }
}
