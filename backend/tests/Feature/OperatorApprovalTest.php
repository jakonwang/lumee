<?php

namespace Tests\Feature;

use App\Models\CollectedItem;
use App\Models\EmailCampaign;
use App\Models\OperatorAction;
use App\Models\OperatorMemory;
use App\Models\OperatorRun;
use App\Models\Product;
use App\Models\Store;
use App\Operator\Operator;
use App\Operator\OperatorSettings;
use App\Operator\RunOperator;
use App\Operator\ToolRegistry;
use App\Operator\Tools;
use App\Tenancy\CurrentStore;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** AI store manager v2: per-tool permissions and the approval queue, undo, memory (goals / KPIs), run kinds and the monthly budget. */
class OperatorApprovalTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-12-01 15:00:00');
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

    private function product(string $title, string $verdict): int
    {
        $id = $this->as()->postJson('/api/admin/products', ['title' => $title, 'price' => 30, 'inventory' => 5, 'status' => 'active'])->assertCreated()->json('data.id');
        Product::withoutGlobalScopes()->whereKey($id)->update(['test_status' => $verdict]);

        return $id;
    }

    private function tools(array $settings = []): Tools
    {
        $store = $this->store();
        OperatorSettings::save($store, $settings);
        $run = OperatorRun::create(['trigger' => 'manual', 'status' => 'running']);

        return new Tools($store->fresh(), $run, OperatorSettings::get($store->fresh()));
    }

    private static function reply(string $stop, array $blocks, array $usage = ['input' => 1000, 'output' => 200]): array
    {
        return ['stop' => $stop, 'content' => $blocks, 'blocks' => $blocks, 'usage' => $usage];
    }

    public function test_the_registry_and_settings_know_every_tool(): void
    {
        $this->assertSame('approve', ToolRegistry::get('enroll_leads')['default']);
        $this->assertSame(['publish_product', 'day'], ToolRegistry::limitUsage()['publish_per_day']);
        $store = $this->store();
        $this->assertSame('auto', OperatorSettings::permission($store, 'publish_product'));
        $this->assertSame('approve', OperatorSettings::permission($store, 'schedule_email_campaign'));

        // Older settings: run_hour becomes the daily hour; unknown tools and modes are dropped
        $store->forceFill(['settings' => ['operator' => ['run_hour' => 9]]])->save();
        $this->assertSame(9, OperatorSettings::get($store->fresh())['schedule']['daily_hour']);
        $saved = OperatorSettings::save($store->fresh(), ['permissions' => ['publish_product' => 'approve', 'nope' => 'auto', 'retire_product' => 'maybe']]);
        $this->assertSame(['publish_product' => 'approve'], $saved['permissions']);
        $this->assertSame(9, $saved['run_hour']);

        config(['services.anthropic.key' => 'test-key']);
        $this->as()->getJson('/api/admin/operator')->assertOk()
            ->assertJsonPath('settings.schedule.weekly_day', 1)->assertJsonPath('settings.max_usd_per_month', 40)
            ->assertJsonPath('pending_count', 0)
            ->assertJsonFragment(['name' => 'publish_product', 'mode' => 'approve', 'undo' => true]);
        $this->as()->putJson('/api/admin/operator', [
            'enabled' => true, 'goals' => '', 'web_research' => false, 'max_usd_per_run' => 2, 'areas' => ['products' => true],
            'limits' => ['publish_per_day' => 5, 'retire_per_day' => 1, 'collect_per_day' => 5, 'seo_pages_per_day' => 3, 'lead_searches_per_day' => 1,
                'enroll_per_day' => 30, 'campaigns_per_week' => 1, 'designs_per_week' => 1],
            'permissions' => ['unknown_tool' => 'auto'],
        ])->assertStatus(422)->assertJsonValidationErrors('permissions');
    }

    public function test_a_tool_that_needs_approval_waits_and_runs_once_approved(): void
    {
        $tools = $this->tools(['permissions' => ['publish_product' => 'approve']]);
        $item = CollectedItem::withoutGlobalScope('store')->forceCreate([
            'store_id' => $this->a['store_id'], 'url' => 'https://x.example.com/p/1', 'url_hash' => sha1('x'), 'platform' => 'page', 'status' => 'ready',
            'data' => \App\Collect\Item::normalize(['title' => 'Pearl Drop Earrings', 'currency' => 'USD', 'variants' => [['options' => [], 'cost' => 1000, 'price' => 3999]]]),
        ]);
        $before = Product::count();

        $r = $tools->call('publish_product', ['item_id' => $item->id, 'reason' => '高毛利']);
        $this->assertSame('pending', $r['status']);
        $this->assertSame($before, Product::count());   // nothing happened yet
        $this->assertSame('ready', $item->fresh()->status);
        $this->assertSame(1, $tools->used('publish_product', 'day'));   // the request counts toward the limit
        $this->assertSame(0, $tools->run()->fresh()->actions_count);

        $this->as()->getJson('/api/admin/operator/approvals')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.label', '上架商品')->assertJsonPath('data.0.reason', '高毛利')->assertJsonPath('data.0.preview.item_id', $item->id);
        $id = $r['approval_id'];
        $this->as()->postJson("/api/admin/operator/actions/{$id}/approve")->assertOk()
            ->assertJsonPath('data.status', 'ok')->assertJsonPath('data.approval', 'approved')->assertJsonPath('data.subject_type', 'product');

        $a = OperatorAction::find($id);
        $this->assertNotNull($a->decided_by);
        $this->assertSame('published', $item->fresh()->status);
        $this->assertSame($before + 1, Product::count());
        $this->assertSame(1, $tools->run()->fresh()->actions_count);
        $this->as()->postJson("/api/admin/operator/actions/{$id}/approve")->assertNotFound();   // only once
    }

    public function test_a_rejected_request_changes_nothing_and_the_next_run_learns_why(): void
    {
        $cold = $this->product('Old ring', 'cold');
        $tools = $this->tools(['permissions' => ['retire_product' => 'approve'], 'limits' => ['retire_per_day' => 1]]);

        $r = $tools->call('retire_product', ['product_id' => $cold, 'reason' => '30 天没有订单']);
        $this->assertSame('pending', $r['status']);
        $this->assertSame('blocked', $tools->call('retire_product', ['product_id' => $cold, 'reason' => 'again'])['status']);   // limit 1, the request counts

        $this->as()->postJson("/api/admin/operator/actions/{$r['approval_id']}/reject", ['note' => '这款圣诞节要主推，别下架'])->assertOk()
            ->assertJsonPath('data.approval', 'rejected')->assertJsonPath('data.status', 'blocked');
        $this->assertSame('active', Product::find($cold)->status);

        $store = $this->store();
        $facts = app(Operator::class)->snapshot($store, OperatorSettings::get($store));
        $this->assertStringContainsString('这款圣诞节要主推，别下架', $facts);
        $this->assertStringContainsString('"waiting": 0', $facts);
    }

    public function test_a_tool_switched_off_is_blocked_and_not_offered(): void
    {
        $cold = $this->product('Old ring', 'cold');
        $tools = $this->tools(['permissions' => ['retire_product' => 'off']]);
        $this->assertNotContains('retire_product', array_column($tools->definitions(), 'name'));
        $r = $tools->call('retire_product', ['product_id' => $cold, 'reason' => 'x']);
        $this->assertSame('blocked', $r['status']);
        $this->assertSame('商家已关闭这个工具', $r['error']);
        $this->assertSame('active', Product::find($cold)->status);

        // Approval tools are offered with a warning
        $tools = $this->tools(['permissions' => ['retire_product' => 'approve']]);
        $def = collect($tools->definitions())->firstWhere('name', 'retire_product');
        $this->assertStringContainsString('APPROVAL', $def['description']);
    }

    public function test_undo_reverses_once_and_refuses_what_cannot_be_reversed(): void
    {
        $cold = $this->product('Old ring', 'cold');
        $tools = $this->tools(['limits' => ['retire_per_day' => 3]]);
        $r = $tools->call('retire_product', ['product_id' => $cold, 'reason' => '滞销']);
        $this->assertSame('draft', Product::find($cold)->status);

        $this->as()->postJson("/api/admin/operator/actions/{$r['action_id']}/undo")->assertOk()->assertJsonPath('data.status', 'undone')->assertJsonPath('data.can_undo', false);
        $this->assertSame('active', Product::find($cold)->status);
        $this->as()->postJson("/api/admin/operator/actions/{$r['action_id']}/undo")->assertStatus(422)->assertJsonValidationErrors('undo');

        // A campaign that already went out cannot be called back
        $this->store();
        $c = new EmailCampaign(['subject' => 'Hi', 'body' => '<p>Hi</p>', 'audience' => 'subscribers', 'status' => 'draft']);
        $c->save();
        $c->forceFill(['status' => 'sent'])->save();
        $sent = OperatorAction::create(['run_id' => $tools->run()->id, 'tool' => 'schedule_email_campaign', 'area' => 'email', 'status' => 'ok',
            'result' => ['campaign_id' => $c->id], 'undo' => ['type' => 'email_campaign', 'campaign_id' => $c->id]]);
        $this->as()->postJson("/api/admin/operator/actions/{$sent->id}/undo")->assertStatus(422);
        $this->assertSame('sent', $c->fresh()->status);

        // Still scheduled: back to draft
        $c->forceFill(['status' => 'scheduled', 'scheduled_at' => now()->addDay()])->save();
        $this->as()->postJson("/api/admin/operator/actions/{$sent->id}/undo")->assertOk();
        $this->assertSame('draft', $c->fresh()->status);

        // Not undoable tools, and older than 7 days
        $lead = OperatorAction::create(['run_id' => $tools->run()->id, 'tool' => 'start_lead_search', 'area' => 'leads', 'status' => 'ok']);
        $this->as()->postJson("/api/admin/operator/actions/{$lead->id}/undo")->assertStatus(422);
        $this->at('2026-12-09 15:00:00');
        $cold2 = $this->product('Old bangle', 'cold');
        $old = OperatorAction::create(['run_id' => $tools->run()->id, 'tool' => 'retire_product', 'area' => 'products', 'status' => 'ok',
            'undo' => ['type' => 'product_status', 'product_id' => $cold2, 'from' => 'active']]);
        $old->forceFill(['created_at' => now()->subDays(8)])->save();
        $this->as()->postJson("/api/admin/operator/actions/{$old->id}/undo")->assertStatus(422);
    }

    public function test_the_schedule_starts_hourly_daily_and_weekly_runs_at_store_times_one_at_a_time(): void
    {
        Queue::fake();
        config(['services.anthropic.key' => 'test-key']);
        $store = $this->store();
        $store->forceFill(['timezone' => 'Asia/Shanghai'])->save();   // UTC+8
        OperatorSettings::save($store, ['enabled' => true, 'schedule' => ['hourly' => true, 'daily_hour' => 6, 'weekly_day' => 1, 'weekly_hour' => 8]]);
        app(CurrentStore::class)->set(null);
        $kinds = fn () => OperatorRun::withoutGlobalScopes()->oldest('id')->pluck('kind')->all();
        $tick = function (string $local) {
            $this->at(CarbonImmutable::parse($local, 'Asia/Shanghai')->utc()->toDateTimeString());
            $this->artisan('lumee:operator')->assertSuccessful();
        };
        $finish = fn () => OperatorRun::withoutGlobalScopes()->update(['status' => 'done']);

        $tick('2026-12-01 05:10');            // Tuesday, before the daily hour: an hourly check
        $this->assertSame(['hourly'], $kinds());
        $tick('2026-12-01 05:40');            // still running: never two at once
        $finish();
        $tick('2026-12-01 05:50');            // finished, but the last check was 40 minutes ago
        $this->assertSame(['hourly'], $kinds());
        $tick('2026-12-01 06:05');            // the daily plan
        $this->assertSame(['hourly', 'daily'], $kinds());
        $finish();
        $tick('2026-12-01 06:55');            // the daily hour: no hourly check on top
        $tick('2026-12-01 07:10');
        $this->assertSame(['hourly', 'daily', 'hourly'], $kinds());
        $finish();

        $tick('2026-12-07 08:05');            // Monday at the weekly hour: the review first …
        $this->assertSame('weekly', last($kinds()));
        $finish();
        $tick('2026-12-07 08:20');            // … then the day's plan (not done yet today)
        $this->assertSame('daily', last($kinds()));
        $finish();
        $tick('2026-12-07 09:30');
        $this->assertSame('hourly', last($kinds()));
        $finish();
        $tick('2026-12-07 10:40');            // the weekly review ran this week already
        $this->assertSame(['hourly', 'daily', 'hourly', 'weekly', 'daily', 'hourly', 'hourly'], $kinds());
        Queue::assertPushed(RunOperator::class, 7);
    }

    public function test_hourly_runs_are_short_and_the_monthly_budget_stops_runs(): void
    {
        $store = $this->store();
        OperatorSettings::save($store, ['max_usd_per_run' => 2, 'max_usd_per_month' => 5]);
        $calls = [];
        $hourly = function () use ($store, &$calls) {
            $run = OperatorRun::create(['trigger' => 'schedule', 'kind' => 'hourly', 'status' => 'queued']);
            app(Operator::class)->fake(function (Store $s, array $p) use (&$calls) {
                $calls[] = $p;

                return self::reply('end_turn', [['type' => 'text', 'text' => '没有发现问题']]);
            })->run($store, $run);

            return $run->fresh();
        };

        // A quiet hour: done without asking the AI (no cost)
        $quiet = $hourly();
        $this->assertSame([], $calls);
        $this->assertSame('done', $quiet->status);
        $this->assertSame(0.0, (float) $quiet->cost_usd);
        // … and the log says what was checked, not only that nothing was found
        $this->assertSame('没有发现异常。检查了 4 项：有风险或暂停发货的订单 0 个，付款超过 3 天未发货的订单 0 个，自提等待超过 24 小时的订单 0 个，'
            .'付款超过 24 小时还没向供应商采购的订单 0 个。本次没有调用 AI。', $quiet->summary);
        $this->assertNull($quiet->error);

        // A paid order shipping late: the AI looks at it, with the short hourly brief
        \App\Models\Order::withoutGlobalScope('store')->forceCreate(['store_id' => $store->id, 'number' => 1001, 'token' => bin2hex(random_bytes(16)),
            'email' => 'b@x.test', 'shipping_address' => ['name' => 'B', 'country' => 'US'], 'payment_gateway' => 'stripe', 'currency' => 'USD',
            'subtotal' => 2500, 'total' => 2500, 'financial_status' => 'paid', 'fulfillment_status' => 'unfulfilled', 'created_at' => now()->subDays(5)]);
        $run = $hourly();
        $this->assertSame('done', $run->status);
        $this->assertCount(1, $calls);
        $this->assertSame(\App\Ai\AiModels::OPUS, $calls[0]['model']);
        $this->assertStringContainsString('HOURLY', $calls[0]['messages'][0]['content']);
        $this->assertStringContainsString('hourly: a short check', $calls[0]['system']);

        // The same late order an hour later: already reported, no second AI call; on the economy level routine runs use Sonnet
        $again = $hourly();
        $this->assertSame('done', $again->status);
        $this->assertCount(1, $calls);
        $this->assertStringContainsString('付款超过 3 天未发货的订单 1 个', $again->summary);

        // A check that breaks is reported as not done, never as "nothing found"
        $this->app->bind(\App\Orders\Dropship::class, fn () => throw new \RuntimeException('boom'));
        $broken = $hourly();
        $this->app->offsetUnset(\App\Orders\Dropship::class);
        $this->assertSame('done', $broken->status);
        $this->assertStringContainsString('还没向供应商采购的订单 没查成', $broken->summary);
        $this->assertStringContainsString('有 1 项检查出错没有完成', $broken->error);
        $this->assertSame(\App\Ai\AiModels::SONNET, \App\Ai\AiModels::forRun(OperatorSettings::save($store, ['ai_model' => 'economy']) ? $store->fresh() : $store, 'hourly'));
        $this->assertSame(\App\Ai\AiModels::OPUS, \App\Ai\AiModels::forRun($store->fresh(), 'daily'));

        // $5 already spent this month: the next run stops before asking the AI
        OperatorRun::whereKey($run->id)->update(['cost_usd' => 5]);
        $calls = [];
        $next = OperatorRun::create(['trigger' => 'manual', 'kind' => 'daily', 'status' => 'queued']);
        app(Operator::class)->fake(function () use (&$calls) {
            $calls[] = 1;

            return self::reply('end_turn', [['type' => 'text', 'text' => 'x']]);
        })->run($store, $next);
        $this->assertSame([], $calls);
        $this->assertSame('failed', $next->fresh()->status);
        $this->assertSame('本月 AI 预算已用完', $next->fresh()->error);

        config(['services.anthropic.key' => 'test-key']);
        $this->as()->postJson('/api/admin/operator/run', ['kind' => 'weekly'])->assertStatus(422)->assertJsonValidationErrors('run');

        // Last month's spend does not count
        OperatorRun::whereKey($run->id)->update(['created_at' => now()->subMonth()]);
        Queue::fake();
        $this->as()->postJson('/api/admin/operator/run', ['kind' => 'weekly'])->assertStatus(202)->assertJsonPath('data.kind', 'weekly');
    }

    public function test_unanswered_approvals_expire(): void
    {
        $cold = $this->product('Old ring', 'cold');
        $tools = $this->tools(['permissions' => ['retire_product' => 'approve'], 'approval_expires_hours' => 48]);
        $r = $tools->call('retire_product', ['product_id' => $cold, 'reason' => 'x']);
        app(CurrentStore::class)->set(null);

        $this->at('2026-12-03 14:00:00');   // 47 hours
        $this->artisan('lumee:operator')->assertSuccessful();
        $this->assertSame('pending', OperatorAction::withoutGlobalScopes()->find($r['approval_id'])->approval);

        $this->at('2026-12-03 16:00:00');   // 49 hours
        $this->artisan('lumee:operator')->assertSuccessful();
        $a = OperatorAction::withoutGlobalScopes()->find($r['approval_id']);
        $this->assertSame('expired', $a->approval);
        $this->assertSame('blocked', $a->status);
        $this->as()->postJson("/api/admin/operator/actions/{$a->id}/approve")->assertNotFound();
        $this->assertSame('active', Product::withoutGlobalScopes()->find($cold)->status);
    }

    public function test_tool_groups_plug_into_permissions_limits_and_undo(): void
    {
        ToolRegistry::register(FakeTaskTools::class);
        try {
            $tools = $this->tools(['limits' => []]);
            $names = array_column($tools->definitions(), 'name');
            $this->assertContains('peek_tasks', $names);
            $this->assertContains('add_task', $names);
            $this->assertSame(['tasks' => 3, 'status' => 'ok'], $tools->call('peek_tasks', []));
            $this->assertSame(0, OperatorAction::count());   // read tools are not logged

            $r = $tools->call('add_task', ['title' => 'Call supplier', 'reason' => 'x']);
            $this->assertSame('ok', $r['status']);
            $this->assertSame('Call supplier', FakeTaskTools::$done[0]);
            $this->as()->postJson("/api/admin/operator/actions/{$r['action_id']}/undo")->assertOk();
            $this->assertSame([], FakeTaskTools::$done);

            OperatorSettings::save($this->store(), ['permissions' => ['add_task' => 'approve']]);
            $this->assertSame('pending', $this->tools()->call('add_task', ['title' => 'Later'])['status']);
        } finally {
            ToolRegistry::unregister(FakeTaskTools::class);
        }
        $this->assertNull(ToolRegistry::get('add_task'));
    }

    public function test_memories_goals_and_kpis_are_per_store_and_reach_the_ai(): void
    {
        $this->as()->postJson('/api/admin/operator/memories', ['kind' => 'kpi', 'title' => '月销售额'])->assertStatus(422)->assertJsonValidationErrors('data.metric');
        $kpi = $this->as()->postJson('/api/admin/operator/memories', ['kind' => 'kpi', 'title' => '月销售额 5000',
            'data' => ['metric' => 'revenue', 'target' => 5000, 'period' => 'month']])->assertCreated()
            ->assertJsonPath('data.progress.actual', 0)->assertJsonPath('data.source', 'merchant')->json('data.id');
        $goal = $this->as()->postJson('/api/admin/operator/memories', ['kind' => 'goal', 'title' => '主推美国市场珍珠耳环', 'pinned' => true])->assertCreated()->json('data.id');
        $this->as()->putJson("/api/admin/operator/memories/{$goal}", ['kind' => 'goal', 'title' => '主推美国和英国的珍珠耳环'])->assertOk()
            ->assertJsonPath('data.title', '主推美国和英国的珍珠耳环')->assertJsonPath('data.pinned', true);
        $this->as()->getJson('/api/admin/operator/memories')->assertOk()->assertJsonCount(2, 'data');

        // The AI reads them, can add lessons but not goals or KPIs
        $tools = $this->tools();
        $mem = $tools->call('get_memory', []);
        $this->assertSame('主推美国和英国的珍珠耳环', $mem['goals'][0]['title']);
        $this->assertSame(5000.0, $mem['kpis'][0]['target']);
        $this->assertSame('error', $tools->call('remember', ['kind' => 'goal', 'title' => 'x'])['status']);
        $this->assertSame('ok', $tools->call('remember', ['kind' => 'lesson', 'title' => '周末邮件打开率更高'])['status']);
        $store = $this->store();
        $this->assertStringContainsString('周末邮件打开率更高', app(Operator::class)->snapshot($store, OperatorSettings::get($store)));
        $this->assertSame('ai', OperatorMemory::where('kind', 'lesson')->first()->source);

        // Another store sees none of it
        $b = $this->postJson('/api/admin/auth/register', ['name' => 'B', 'email' => 'b@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop B'])->json();
        $mb = ['token' => $b['token'], 'store_id' => $b['stores'][0]['id']];
        $this->as($mb)->getJson('/api/admin/operator/memories')->assertOk()->assertJsonCount(0, 'data');
        $this->as($mb)->putJson("/api/admin/operator/memories/{$kpi}", ['kind' => 'goal', 'title' => 'x'])->assertNotFound();
        $this->as($mb)->deleteJson("/api/admin/operator/memories/{$kpi}")->assertNotFound();
        $this->as()->deleteJson("/api/admin/operator/memories/{$kpi}")->assertNoContent();
        $this->as()->getJson('/api/admin/operator/memories')->assertOk()->assertJsonCount(2, 'data');   // goal + the AI's lesson
    }
}

/** A tool group as later modules add them (ToolRegistry::register) */
class FakeTaskTools extends \App\Operator\ToolGroup
{
    public static array $done = [];

    public static function meta(): array
    {
        return [
            'peek_tasks' => ['area' => 'tasks', 'risk' => 'read', 'label' => '查看任务'],
            'add_task' => ['area' => 'tasks', 'risk' => 'low', 'default' => 'auto', 'undo' => true, 'label' => '新建任务'],
        ];
    }

    public function definitions(Tools $ctx, array $settings): array
    {
        return [$ctx->def('peek_tasks', 'Tasks', []), $ctx->def('add_task', 'Add a task', ['title' => ['type' => 'string']])];
    }

    public function act(string $name, array $in, int $remaining): array
    {
        if ($name === 'peek_tasks') {
            return [['tasks' => 3]];
        }
        self::$done[] = $in['title'];

        return [['title' => $in['title']], null, ['title' => $in['title']]];
    }

    public function undo(OperatorAction $a): void
    {
        self::$done = array_values(array_diff(self::$done, [$a->undo['title']]));
    }
}
