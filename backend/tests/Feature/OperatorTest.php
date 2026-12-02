<?php

namespace Tests\Feature;

use App\Models\OperatorAction;
use App\Models\OperatorRun;
use App\Models\Product;
use App\Models\Store;
use App\Operator\Operator;
use App\Operator\OperatorSettings;
use App\Operator\RunOperator;
use App\Operator\Tools;
use App\Tenancy\CurrentStore;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** AI store manager: settings, code-enforced limits, supplier allowlist, the tool loop (faked API), the daily schedule. */
class OperatorTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 15:00:00');
        CarbonImmutable::setTestNow('2026-12-01 15:00:00');
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function as(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json']);
    }

    private function store(): Store
    {
        $s = Store::find($this->a['store_id']);
        app(CurrentStore::class)->set($s);

        return $s;
    }

    private function product(string $title, string $verdict): int
    {
        $id = $this->as()->postJson('/api/admin/products', ['title' => $title, 'price' => 30, 'inventory' => 5, 'status' => 'active'])->assertCreated()->json('data.id');
        Product::withoutGlobalScopes()->whereKey($id)->update(['test_status' => $verdict]);

        return $id;
    }

    private function settings(array $over = []): array
    {
        return array_replace_recursive([
            'enabled' => true, 'run_hour' => 6, 'goals' => 'Pearl earrings for the US', 'web_research' => false, 'max_usd_per_run' => 2,
            'areas' => ['products' => true, 'seo' => true, 'leads' => true, 'email' => true, 'design' => true],
            'limits' => ['publish_per_day' => 5, 'retire_per_day' => 1, 'collect_per_day' => 5, 'seo_pages_per_day' => 3, 'lead_searches_per_day' => 1,
                'enroll_per_day' => 30, 'campaigns_per_week' => 1, 'designs_per_week' => 1],
            'supplier_sites' => ['https://www.Supplier-Example.com/shop', 'not a domain'],
            'permissions' => ['schedule_email_campaign' => 'auto'],   // asks for approval by default (OperatorApprovalTest)
            'schedule' => ['hourly' => false],                        // only the daily run here (OperatorApprovalTest covers the rest)
        ], $over);
    }

    /** A normalized API answer, the shape Operator::send returns. */
    private static function reply(string $stop, array $blocks, array $usage = ['input' => 1000, 'output' => 200]): array
    {
        return ['stop' => $stop, 'content' => $blocks, 'blocks' => $blocks, 'usage' => $usage];
    }

    public function test_settings_need_an_ai_key_and_are_normalized(): void
    {
        $this->as()->getJson('/api/admin/operator')->assertOk()->assertJsonPath('settings.enabled', false)->assertJsonPath('ai_ready', false);
        $this->as()->putJson('/api/admin/operator', $this->settings())->assertStatus(422)->assertJsonValidationErrors('enabled');

        config(['services.anthropic.key' => 'test-key']);
        $this->as()->putJson('/api/admin/operator', $this->settings())->assertOk()
            ->assertJsonPath('settings.enabled', true)
            ->assertJsonPath('settings.supplier_sites', ['supplier-example.com'])
            ->assertJsonPath('settings.limits.retire_per_day', 1);
        $this->assertSame('Pearl earrings for the US', OperatorSettings::get($this->store()->fresh())['goals']);
    }

    public function test_limits_areas_and_rules_are_enforced_in_code(): void
    {
        $cold1 = $this->product('Old ring', 'cold');
        $cold2 = $this->product('Old bangle', 'cold');
        $hot = $this->product('Pearl studs', 'hot');
        $store = $this->store();
        OperatorSettings::save($store, $this->settings());
        $run = OperatorRun::create(['trigger' => 'manual', 'status' => 'running']);
        $tools = new Tools($store, $run, OperatorSettings::get($store->fresh()));

        // Only "cold" products may be retired
        $this->assertSame('error', $tools->call('retire_product', ['product_id' => $hot, 'reason' => 'x'])['status']);
        $this->assertSame('active', Product::find($hot)->status);

        // The daily limit (1) holds; the product is moved to draft, never deleted
        $this->assertSame('ok', $tools->call('retire_product', ['product_id' => $cold1, 'reason' => '滞销'])['status']);
        $this->assertSame('draft', Product::find($cold1)->status);
        $this->assertSame('blocked', $tools->call('retire_product', ['product_id' => $cold2, 'reason' => '滞销'])['status']);
        $this->assertSame('active', Product::find($cold2)->status);

        // Supplier allowlist: other sites are refused before anything is fetched
        $r = $tools->call('collect_supplier_product', ['url' => 'https://competitor-brand.com/products/ring', 'reason' => 'x']);
        $this->assertSame('error', $r['status']);
        $this->assertStringContainsString('supplier-example.com', $r['error']);

        // Emails must be scheduled at least 3 hours ahead
        $r = $tools->call('schedule_email_campaign', ['subject' => 'Hi', 'body_html' => '<p>Hi</p>', 'audience' => 'subscribers', 'send_at' => now()->addHour()->toIso8601String(), 'reason' => 'x']);
        $this->assertSame('error', $r['status']);

        // An area switched off blocks its tools, and its tools are not offered to the AI
        OperatorSettings::save($store, ['areas' => ['email' => false]]);
        $tools = new Tools($store, $run, OperatorSettings::get($store->fresh()));
        $this->assertNotContains('schedule_email_campaign', array_column($tools->definitions(), 'name'));
        $this->assertSame('blocked', $tools->call('schedule_email_campaign', ['subject' => 'Hi', 'body_html' => 'x', 'audience' => 'subscribers', 'send_at' => now()->addDay()->toIso8601String()])['status']);

        $this->assertSame(1, OperatorAction::where('status', 'ok')->count());
        $this->assertSame(1, $run->fresh()->actions_count);
    }

    public function test_a_run_plans_acts_and_keeps_the_report(): void
    {
        $cold1 = $this->product('Old ring', 'cold');
        $cold2 = $this->product('Old bangle', 'cold');
        $store = $this->store();
        OperatorSettings::save($store, $this->settings());
        $run = OperatorRun::create(['trigger' => 'manual', 'status' => 'queued']);

        $calls = [];
        $answers = [
            self::reply('tool_use', [
                ['type' => 'tool_use', 'id' => 't1', 'name' => 'set_plan', 'input' => ['items' => [['area' => 'products', 'title' => '下架滞销品']]]],
                ['type' => 'tool_use', 'id' => 't2', 'name' => 'retire_product', 'input' => ['product_id' => $cold1, 'reason' => '30 天没有订单']],
                ['type' => 'tool_use', 'id' => 't3', 'name' => 'retire_product', 'input' => ['product_id' => $cold2, 'reason' => '30 天没有订单']],
            ]),
            self::reply('end_turn', [['type' => 'text', 'text' => '今天下架了 1 个滞销品。']]),
        ];
        app(Operator::class)->fake(function (Store $s, array $p) use (&$calls, &$answers) {
            $calls[] = $p;

            return array_shift($answers);
        })->run($store, $run);

        $run->refresh();
        $this->assertSame('done', $run->status);
        $this->assertSame('今天下架了 1 个滞销品。', $run->summary);
        $this->assertSame([['area' => 'products', 'title' => '下架滞销品']], $run->plan);
        $this->assertSame(1, $run->actions_count);
        $this->assertSame(2, $run->turns);
        $this->assertEqualsWithDelta(2 * (1000 * 4 + 200 * 20) / 1_000_000, $run->cost_usd, 0.0001);

        // The first message carries today's facts and the merchant's goals; all results go back in one user message
        $this->assertStringContainsString('Pearl earrings for the US', $calls[0]['messages'][0]['content']);
        $results = end($calls[1]['messages'])['content'];
        $this->assertSame(['t1', 't2', 't3'], array_column($results, 'toolUseID'));
        $this->assertStringContainsString('blocked', $results[2]['content']);
        $this->assertSame('draft', Product::find($cold1)->status);
        $this->assertSame('active', Product::find($cold2)->status);
    }

    public function test_a_run_stops_at_the_daily_budget(): void
    {
        $store = $this->store();
        OperatorSettings::save($store, $this->settings(['max_usd_per_run' => 0.5]));
        $run = OperatorRun::create(['trigger' => 'manual', 'status' => 'queued']);
        $turns = 0;
        app(Operator::class)->fake(function () use (&$turns) {
            $turns++;

            return self::reply('tool_use', [['type' => 'tool_use', 'id' => 't'.$turns, 'name' => 'list_seo_pages', 'input' => []]], ['input' => 200_000, 'output' => 10_000]);
        })->run($store, $run);

        $run->refresh();
        $this->assertSame(1, $turns);   // $1.00 after the first turn, budget $0.50
        $this->assertSame('done', $run->status);
        $this->assertStringContainsString('预算', $run->error);
    }

    public function test_the_schedule_starts_each_due_store_once_a_day_and_run_now_waits_for_the_current_run(): void
    {
        Queue::fake();
        config(['services.anthropic.key' => 'test-key']);
        $store = $this->store();
        $store->forceFill(['timezone' => 'America/Chicago'])->save();   // 09:00 there
        OperatorSettings::save($store, $this->settings(['run_hour' => 10]));
        app(CurrentStore::class)->set(null);

        $this->artisan('lumee:operator')->assertSuccessful();
        Queue::assertNothingPushed();   // not 10:00 yet

        Carbon::setTestNow('2026-12-01 16:30:00');
        CarbonImmutable::setTestNow('2026-12-01 16:30:00');
        $this->artisan('lumee:operator')->assertSuccessful();
        $this->artisan('lumee:operator')->assertSuccessful();
        Queue::assertPushed(RunOperator::class, 1);

        $this->as()->postJson('/api/admin/operator/run')->assertStatus(422);   // today's run is still queued
        OperatorRun::withoutGlobalScopes()->update(['status' => 'done']);
        $this->as()->postJson('/api/admin/operator/run')->assertStatus(202)->assertJsonPath('data.trigger', 'manual');
        Queue::assertPushed(RunOperator::class, 2);
        $this->as()->getJson('/api/admin/operator')->assertOk()->assertJsonCount(2, 'runs');
    }
}
