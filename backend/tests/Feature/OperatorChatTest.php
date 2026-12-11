<?php

namespace Tests\Feature;

use App\Models\OperatorAction;
use App\Models\OperatorMessage;
use App\Models\OperatorRun;
use App\Models\Product;
use App\Models\Store;
use App\Operator\Operator;
use App\Operator\OperatorChat;
use App\Operator\OperatorSettings;
use App\Operator\ReplyOperatorChat;
use App\Tenancy\CurrentStore;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Talking to the AI store manager: the chat runs the same tool loop, permissions and budgets as scheduled runs. */
class OperatorChatTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    /** @var array<int, array> what the fake AI was sent */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 15:00:00');
        CarbonImmutable::setTestNow('2026-12-01 15:00:00');
        config(['services.anthropic.key' => 'test-key']);
        $this->a = $this->register('a@example.com', 'Shop A');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function register(string $email, string $name): array
    {
        $this->app['auth']->forgetGuards();
        app(CurrentStore::class)->set(null);
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => $email, 'password' => 'secret-pass', 'store_name' => $name])->assertCreated();

        return ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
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

    private static function reply(string $stop, array $blocks, array $usage = ['input' => 1000, 'output' => 200]): array
    {
        return ['stop' => $stop, 'content' => $blocks, 'blocks' => $blocks, 'usage' => $usage];
    }

    /** The AI answers with these replies in turn (the queue is sync in tests, so the job runs in the request) */
    private function ai(array $answers): void
    {
        $op = (new Operator)->fake(function (Store $s, array $p) use (&$answers) {
            $this->calls[] = $p;

            return array_shift($answers) ?? self::reply('end_turn', [['type' => 'text', 'text' => '好的']]);
        });
        $this->app->instance(Operator::class, $op);
    }

    private function settings(array $over = []): void
    {
        $store = $this->store();
        OperatorSettings::save($store, array_replace_recursive(['enabled' => true, 'areas' => ['products' => true], 'schedule' => ['hourly' => false],
            'limits' => ['retire_per_day' => 3]], $over));
        app(CurrentStore::class)->set(null);
    }

    public function test_a_message_runs_a_tool_and_records_the_action_under_the_chat(): void
    {
        $cold = $this->product('Old ring', 'cold');
        $this->settings();
        $this->ai([
            self::reply('tool_use', [['type' => 'tool_use', 'id' => 't1', 'name' => 'retire_product', 'input' => ['product_id' => $cold, 'reason' => '店主要求下架']]]),
            self::reply('end_turn', [['type' => 'text', 'text' => '已把 Old ring 下架。']]),
        ]);

        $id = $this->as()->postJson('/api/admin/operator/chats', ['message' => '把 Old ring 下架吧'])->assertStatus(202)
            ->assertJsonPath('data.title', '把 Old ring 下架吧')->json('data.id');

        $this->assertSame('draft', Product::withoutGlobalScopes()->find($cold)->status);
        $run = OperatorRun::withoutGlobalScopes()->find($id);
        $this->assertSame('chat', $run->kind);
        $this->assertSame('chat', $run->trigger);
        $this->assertSame(1, $run->actions_count);
        $this->assertGreaterThan(0, $run->cost_usd);
        $action = OperatorAction::withoutGlobalScopes()->where('run_id', $id)->sole();
        $this->assertSame(['retire_product', 'ok'], [$action->tool, $action->status]);

        // The AI was told it is talking to the owner, with the store's facts, and got the message as the last user turn
        $this->assertStringContainsString('talking to the store owner', $this->calls[0]['system']);
        $this->assertStringContainsString('This is a CHAT', $this->calls[0]['system']);
        $this->assertSame(['role' => 'user', 'content' => '把 Old ring 下架吧'], $this->calls[0]['messages'][0]);

        $res = $this->as()->getJson("/api/admin/operator/chats/{$id}")->assertOk()
            ->assertJsonPath('data.status', 'idle')
            ->assertJsonPath('data.actions.0.id', $action->id)
            ->assertJsonPath('data.actions.0.can_undo', true);
        $messages = $res->json('data.messages');
        $this->assertSame(['user', 'tool', 'assistant'], array_column($messages, 'role'));
        $last = end($messages)['content'];
        $this->assertSame(['type' => 'tool_use', 'name' => 'retire_product', 'input' => ['product_id' => $cold], 'action_id' => $action->id, 'status' => 'ok'], $last[0]);
        $this->assertSame('已把 Old ring 下架。', end($last)['text']);

        // A follow-up sends the earlier exchange as history, the tool call as a short note
        $this->calls = [];
        $this->ai([self::reply('end_turn', [['type' => 'text', 'text' => '不客气']])]);
        $this->as()->postJson("/api/admin/operator/chats/{$id}/messages", ['message' => '谢谢'])->assertStatus(202);
        $sent = $this->calls[0]['messages'];
        $this->assertSame(['user', 'assistant', 'user'], array_column($sent, 'role'));
        $this->assertStringContainsString('[called retire_product → ok #'.$action->id.']', $sent[1]['content']);
        $this->assertSame('谢谢', $sent[2]['content']);
        $this->as()->getJson('/api/admin/operator/chats')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
    }

    public function test_an_approve_level_tool_files_a_request_and_the_reply_says_so(): void
    {
        $cold = $this->product('Old ring', 'cold');
        $this->settings(['permissions' => ['retire_product' => 'approve']]);
        $this->ai([
            self::reply('tool_use', [['type' => 'tool_use', 'id' => 't1', 'name' => 'retire_product', 'input' => ['product_id' => $cold, 'reason' => '店主要求']]]),
            self::reply('end_turn', [['type' => 'text', 'text' => '好的，已经处理。']]),
        ]);

        $id = $this->as()->postJson('/api/admin/operator/chats', ['message' => '下架 Old ring'])->assertStatus(202)->json('data.id');

        $this->assertSame('active', Product::withoutGlobalScopes()->find($cold)->status);   // nothing happened yet
        $pending = OperatorAction::withoutGlobalScopes()->where('run_id', $id)->sole();
        $this->assertSame(['pending', 'pending'], [$pending->status, $pending->approval]);
        $res = $this->as()->getJson("/api/admin/operator/chats/{$id}")->assertOk()->assertJsonPath('data.actions.0.status', 'pending');
        $messages = $res->json('data.messages');
        $text = collect(end($messages)['content'])->firstWhere('type', 'text')['text'];
        $this->assertStringContainsString('审批', $text);

        // Approving it from the queue runs it
        $this->as()->postJson("/api/admin/operator/actions/{$pending->id}/approve")->assertOk()->assertJsonPath('data.status', 'ok');
        $this->assertSame('draft', Product::withoutGlobalScopes()->find($cold)->status);
    }

    public function test_conversations_belong_to_their_store(): void
    {
        $this->settings();
        $this->ai([]);
        $id = $this->as()->postJson('/api/admin/operator/chats', ['message' => '今天怎么样？'])->assertStatus(202)->json('data.id');

        $b = $this->register('b@example.com', 'Shop B');
        $this->as($b)->getJson('/api/admin/operator/chats')->assertOk()->assertJsonCount(0, 'data');
        $this->as($b)->getJson("/api/admin/operator/chats/{$id}")->assertNotFound();
        $this->as($b)->postJson("/api/admin/operator/chats/{$id}/messages", ['message' => 'hi'])->assertNotFound();
        $this->assertSame(2, OperatorMessage::withoutGlobalScopes()->where('run_id', $id)->count());

        // A chat is not a scheduled run: the next daily run's "last run" skips it
        $this->assertFalse(OperatorRun::withoutGlobalScopes()->where('kind', '!=', 'chat')->exists());
    }

    public function test_a_second_message_waits_for_the_reply(): void
    {
        Queue::fake();
        $this->settings();
        $id = $this->as()->postJson('/api/admin/operator/chats', ['message' => '帮我看看库存'])->assertStatus(202)
            ->assertJsonPath('data.status', 'thinking')->json('data.id');
        Queue::assertPushed(ReplyOperatorChat::class, 1);

        $this->as()->postJson("/api/admin/operator/chats/{$id}/messages", ['message' => '还有吗？'])->assertStatus(422)->assertJsonValidationErrors('message');
        $this->as()->getJson("/api/admin/operator/chats/{$id}")->assertJsonPath('data.status', 'thinking');

        // A reply that never came (lost job) stops blocking after a while
        Carbon::setTestNow(now()->addMinutes(OperatorChat::STALE_MINUTES + 1));
        $this->as()->getJson("/api/admin/operator/chats/{$id}")->assertJsonPath('data.status', 'failed');
        $this->as()->postJson("/api/admin/operator/chats/{$id}/messages", ['message' => '还有吗？'])->assertStatus(202);
        Queue::assertPushed(ReplyOperatorChat::class, 2);

        // Scheduled runs are not blocked by a chat
        $this->as()->postJson('/api/admin/operator/run')->assertStatus(202);
    }

    public function test_the_console_gets_next_runs_and_expired_requests(): void
    {
        $this->settings(['schedule' => ['hourly' => true, 'daily_hour' => 9, 'weekly_day' => 3, 'weekly_hour' => 8]]);
        // 2026-12-01 15:00 UTC is a Tuesday
        $this->as()->getJson('/api/admin/operator')->assertOk()
            ->assertJsonPath('next_runs.hourly', '2026-12-01T15:05:00+00:00')
            ->assertJsonPath('next_runs.daily', '2026-12-02T09:05:00+00:00')
            ->assertJsonPath('next_runs.weekly', '2026-12-02T08:05:00+00:00');

        $this->store();
        $run = OperatorRun::create(['trigger' => 'manual', 'kind' => 'daily', 'status' => 'done']);
        OperatorAction::create(['run_id' => $run->id, 'tool' => 'retire_product', 'area' => 'products', 'status' => 'pending', 'approval' => 'pending', 'input' => ['product_id' => 1], 'result' => []]);
        $old = OperatorAction::create(['run_id' => $run->id, 'tool' => 'retire_product', 'area' => 'products', 'status' => 'blocked', 'approval' => 'expired', 'input' => ['product_id' => 2], 'result' => []]);
        $old->forceFill(['decided_at' => now()->subDay()])->save();
        app(CurrentStore::class)->set(null);

        $this->as()->getJson('/api/admin/operator/approvals')->assertOk()->assertJsonCount(1, 'data');
        $this->as()->getJson('/api/admin/operator/approvals?expired=1')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.status', 'pending')->assertJsonPath('data.1.approval', 'expired');
        $this->as()->getJson('/api/admin/operator?kind=chat')->assertOk()->assertJsonCount(0, 'runs');
    }

    public function test_an_exhausted_monthly_budget_leaves_a_friendly_message(): void
    {
        $this->settings(['max_usd_per_month' => 5]);
        $store = $this->store();
        OperatorRun::create(['trigger' => 'manual', 'kind' => 'daily', 'status' => 'done', 'cost_usd' => 5]);
        app(CurrentStore::class)->set(null);
        $this->ai([]);

        $id = $this->as()->postJson('/api/admin/operator/chats', ['message' => '下周黑五怎么准备？'])->assertStatus(202)->json('data.id');

        $this->assertSame([], $this->calls);   // the AI was not asked
        $res = $this->as()->getJson("/api/admin/operator/chats/{$id}")->assertOk()->assertJsonPath('data.status', 'failed');
        $messages = $res->json('data.messages');
        $last = end($messages);
        $this->assertSame('assistant', $last['role']);
        $this->assertTrue($last['content'][0]['error']);
        $this->assertStringContainsString('预算已经用完', $last['content'][0]['text']);
        $this->assertSame(OperatorChat::BUDGET_USED, OperatorRun::withoutGlobalScopes()->find($id)->error);
        $this->assertSame($store->id, OperatorRun::withoutGlobalScopes()->find($id)->store_id);
    }
}
