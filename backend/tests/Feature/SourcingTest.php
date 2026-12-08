<?php

namespace Tests\Feature;

use App\Collect\CollectAi;
use App\Collect\Item;
use App\Collect\Pipeline;
use App\Models\CollectedItem;
use App\Models\OperatorRun;
use App\Models\SourcingTask;
use App\Models\Store;
use App\Operator\OperatorSettings;
use App\Operator\Tools;
use App\Tenancy\CurrentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Automatic sourcing (自动选品): the AI manager queues searches, the extension's autopilot runs them; missing supplier facts don't hold products back. */
class SourcingTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
    }

    private function as(): static
    {
        $this->app['auth']->forgetGuards();
        app(CurrentStore::class)->set(null);

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json']);
    }

    private function store(): Store
    {
        $s = Store::find($this->a['store_id']);
        app(CurrentStore::class)->set($s);

        return $s;
    }

    private function tools(): Tools
    {
        $store = $this->store();
        $run = OperatorRun::create(['trigger' => 'manual', 'status' => 'running']);

        return new Tools($store->fresh(), $run, OperatorSettings::get($store->fresh()));
    }

    private function key(): string
    {
        return $this->as()->postJson('/api/admin/collect/extension-key')->assertOk()->json('key');
    }

    public function test_ai_queues_a_search_and_the_extension_runs_it(): void
    {
        $tools = $this->tools();
        $names = array_column($tools->definitions(), 'name');
        $this->assertContains('queue_sourcing_search', $names);
        $this->assertContains('list_sourcing_searches', $names);

        $r = $tools->call('queue_sourcing_search', ['site' => 'temu', 'keyword' => 'gold huggie hoop earrings', 'max_items' => 99, 'reason' => '测试']);
        $this->assertSame('ok', $r['status'], json_encode($r));
        $task = SourcingTask::firstOrFail();
        $this->assertSame(30, $task->max_items);   // capped
        $this->assertNotNull($task->run_id);

        // Same search twice is refused; unknown sites too
        $this->assertSame('error', $tools->call('queue_sourcing_search', ['site' => 'temu', 'keyword' => 'gold huggie hoop earrings', 'reason' => '测试'])['status']);
        $this->assertSame('error', $tools->call('queue_sourcing_search', ['site' => 'ebay', 'keyword' => 'rings', 'reason' => '测试'])['status']);

        // The extension takes it: search page, the site's currency, a tag
        $key = $this->key();
        $this->postJson('/api/collector/tasks/next', [], ['X-Collector-Key' => $key.'x'])->assertUnauthorized();
        $t = $this->postJson('/api/collector/tasks/next', [], ['X-Collector-Key' => $key])->assertOk()->json('task');
        $this->assertSame('temu', $t['site']);
        $this->assertSame('USD', $t['currency']);
        $this->assertStringStartsWith('https://www.temu.com/search_result.html?search_key=gold%20huggie', $t['url']);
        $this->assertNull($this->postJson('/api/collector/tasks/next', [], ['X-Collector-Key' => $key])->json('task'));   // nothing else queued

        // Products it sends count toward the search (only new ones)
        $page = ['url' => 'https://www.temu.com/hoop-g-123.html', 'extracted' => ['title' => 'Gold Hoop Earrings', 'price' => '3.20', 'currency' => 'USD', 'images' => ['https://img.example.com/a.jpg']], 'task_id' => $t['id']];
        $this->postJson('/api/collector/pages', $page, ['X-Collector-Key' => $key])->assertCreated();
        $this->postJson('/api/collector/pages', $page, ['X-Collector-Key' => $key])->assertCreated();
        $this->postJson('/api/collector/tasks/'.$t['id'], ['status' => 'done', 'found' => 48], ['X-Collector-Key' => $key])->assertOk();

        $this->store();
        $task->refresh();
        $this->assertSame('done', $task->status);
        $this->assertSame(1, $task->collected);
        $this->assertSame(48, $task->found);

        $list = $tools->call('list_sourcing_searches', []);
        $this->assertTrue($list['autopilot_online']);
        $this->assertSame(1, $list['searches'][0]['collected']);
    }

    public function test_a_search_stopped_by_a_captcha_goes_back_in_the_queue_and_stale_ones_too(): void
    {
        $this->as()->postJson('/api/admin/collect/sourcing', ['site' => '1688', 'keyword' => '316L钛钢 耳环', 'max_items' => 5])->assertCreated();
        $key = $this->key();
        $t = $this->postJson('/api/collector/tasks/next', [], ['X-Collector-Key' => $key])->json('task');
        $this->assertSame('CNY', $t['currency']);
        $this->assertStringContainsString('air.1688.com', $t['url']);   // 跨境找货: the extension types the keyword in
        $this->assertTrue($t['search']);

        $this->postJson('/api/collector/tasks/'.$t['id'], ['status' => 'queued', 'error' => '网站要求验证'], ['X-Collector-Key' => $key])->assertOk();
        $this->assertSame($t['id'], $this->postJson('/api/collector/tasks/next', [], ['X-Collector-Key' => $key])->json('task.id'));

        // Taken and never finished: back in the queue after a while
        $this->store();
        SourcingTask::whereKey($t['id'])->update(['claimed_at' => now()->subHours(3)]);
        $this->assertSame($t['id'], $this->postJson('/api/collector/tasks/next', [], ['X-Collector-Key' => $key])->json('task.id'));

        // The merchant cancels it: a late report doesn't bring it back
        $this->as()->deleteJson('/api/admin/collect/sourcing/'.$t['id'])->assertOk();
        $this->postJson('/api/collector/tasks/'.$t['id'], ['status' => 'done'], ['X-Collector-Key' => $key])->assertOk();
        $this->store();
        $this->assertSame('cancelled', SourcingTask::find($t['id'])->status);

        $d = $this->as()->getJson('/api/admin/collect/sourcing')->assertOk();
        $this->assertTrue($d['online']);
        $this->assertCount(1, $d['tasks']);
        $this->assertFalse($d['tasks'][0]['by_ai']);
    }

    public function test_products_unrelated_to_the_search_are_dropped_before_collecting(): void
    {
        config(['services.anthropic.key' => null]);   // no AI: the keyword's words must be in the title
        $this->as()->postJson('/api/admin/collect/sourcing', ['site' => 'temu', 'keyword' => 'gold huggie hoop earrings', 'max_items' => 5])->assertCreated();
        $key = $this->key();
        $t = $this->postJson('/api/collector/tasks/next', [], ['X-Collector-Key' => $key])->json('task');

        $r = $this->postJson('/api/collector/tasks/'.$t['id'].'/screen', ['items' => [
            ['url' => 'https://www.temu.com/a-g-1.html', 'title' => '18K Gold Plated Huggie Hoop Earrings for Women'],
            ['url' => 'https://www.temu.com/b-g-2.html', 'title' => 'Small Gold Hoops Earring Set, 3 Pairs'],
            ['url' => 'https://www.temu.com/c-g-3.html', 'title' => 'Shockproof iPhone 15 Case with Card Holder'],
            ['url' => 'https://www.temu.com/d-g-4.html', 'title' => 'Wireless Car Phone Charger Mount'],
        ]], ['X-Collector-Key' => $key])->assertOk();
        $this->assertSame(['https://www.temu.com/a-g-1.html', 'https://www.temu.com/b-g-2.html'], $r['keep']);
        $this->assertSame(2, $r['dropped']);
        $this->postJson('/api/collector/tasks/'.$t['id'].'/screen', ['items' => []], ['X-Collector-Key' => $key.'x'])->assertUnauthorized();

        // Chinese keywords match Chinese titles by their two-character pieces
        $this->assertTrue(\App\Collect\Sourcing::matches('316L钛钢 耳环', '韩版316L钛钢珍珠耳环 不掉色'));
        $this->assertFalse(\App\Collect\Sourcing::matches('316L钛钢 耳环', '手机壳 硅胶防摔'));
        // Untitled results (nothing to judge by) are all kept
        $this->assertSame(['u1'], app(\App\Collect\Sourcing::class)->screen($this->store(), SourcingTask::findOrFail($t['id']), [['url' => 'u1', 'title' => '']])['keep']);
    }

    public function test_missing_supplier_facts_are_a_note_not_a_risk(): void
    {
        $store = $this->store();
        $data = Item::normalize(['title' => '金色耳环', 'description' => '', 'images' => ['https://img.example.com/a.jpg'], 'currency' => 'CNY',
            'options' => [], 'variants' => [['options' => [], 'cost' => 500, 'price' => 1999]]]);
        $item = CollectedItem::create(['url' => 'https://detail.1688.com/offer/1.html', 'url_hash' => Item::hash('https://detail.1688.com/offer/1.html'),
            'platform' => '1688', 'status' => 'ready', 'data' => $data, 'checks' => ['notes' => []]]);

        $this->mock(CollectAi::class, fn ($m) => $m->shouldReceive('rewrite')->andReturn(
            Item::normalize([...$data, 'title' => 'Gold-Tone Hoop Earrings']) + ['ai_risks' => [], 'ai_missing' => ['材质', '尺寸']]));

        $item = app(Pipeline::class)->rewrite($store, $item);
        $types = array_column($item->checks['notes'], 'type');
        $this->assertContains('missing', $types);
        $this->assertNotContains('ai', $types);   // publish_product only holds back 'ai' notes
        $this->assertSame(CollectAi::VERSION, $item->checks['ai_v']);
    }
}
