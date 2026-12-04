<?php

namespace Tests\Feature;

use App\Models\ThemeVersion;
use App\Themes\MarketThemes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Draft history: manual checkpoints and autosaves, separate from published versions. */
class ThemeCheckpointsTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        config(['lumee.default_theme' => 'aurora']);
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json']);
    }

    private function save(string $primary): void
    {
        $config = $this->as()->getJson('/api/admin/theme')->assertOk()->json('config');
        $config['settings']['colors']['primary'] = $primary;
        $this->as()->putJson('/api/admin/theme', $config)->assertOk();
    }

    private function versions(string $kind): array
    {
        return $this->as()->getJson('/api/admin/theme/versions?kind='.$kind)->assertOk()->json('data');
    }

    public function test_autosave_keeps_a_draft_version_at_most_every_ten_minutes(): void
    {
        Carbon::setTestNow('2026-12-04 10:00:00');
        $this->save('#111111');
        $this->assertSame(['autosave'], array_column($this->versions('draft'), 'source'));
        $this->assertSame('draft', $this->versions('draft')[0]['kind']);

        Carbon::setTestNow('2026-12-04 10:05:00');
        $this->save('#222222');
        $this->assertCount(1, $this->versions('draft'));   // too soon

        Carbon::setTestNow('2026-12-04 10:16:00');
        $this->save('#222222');
        $this->assertCount(2, $this->versions('draft'));
        Carbon::setTestNow('2026-12-04 10:30:00');
        $this->save('#222222');
        $this->assertCount(2, $this->versions('draft'));   // nothing changed since the last one

        $this->assertSame([], $this->versions('published'));
        $this->as()->getJson('/api/admin/theme/versions?kind=nope')->assertStatus(422);
    }

    public function test_manual_checkpoint_and_restore(): void
    {
        $this->save('#123456');
        $res = $this->as()->postJson('/api/admin/theme/checkpoints', ['note' => 'Before the sale'])->assertCreated();
        $this->assertSame('checkpoint', $res->json('data.source'));
        $this->assertSame('draft', $res->json('data.kind'));
        $this->assertSame('Before the sale', $res->json('data.note'));
        $this->assertSame('M', $res->json('data.by'));
        $this->as()->postJson('/api/admin/theme/checkpoints', ['note' => str_repeat('x', 121)])->assertStatus(422);

        $this->as()->postJson('/api/admin/theme/publish')->assertOk();
        $published = $this->versions('published');
        $this->assertNotEmpty($published);
        $this->assertNotContains('checkpoint', array_column($published, 'source'));
        $this->assertContains('checkpoint', array_column($this->versions('draft'), 'source'));

        $this->save('#654321');
        $this->as()->postJson('/api/admin/theme/versions/'.$res->json('data.id').'/restore')->assertOk()
            ->assertJsonPath('config.settings.colors.primary', '#123456');
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/admin/theme/checkpoints')->assertUnauthorized();
    }

    public function test_draft_versions_are_kept_in_their_own_buckets(): void
    {
        $this->save('#123456');
        for ($i = 0; $i < MarketThemes::KEEP['checkpoint'] + 3; $i++) {
            $this->as()->postJson('/api/admin/theme/checkpoints')->assertCreated();
        }
        $this->as()->postJson('/api/admin/theme/publish')->assertOk();

        $all = ThemeVersion::withoutGlobalScope('store')->get();
        $this->assertSame(MarketThemes::KEEP['checkpoint'], $all->where('source', 'checkpoint')->count());
        $this->assertSame(1, $all->where('source', 'autosave')->count());   // not pushed out by checkpoints
        $this->assertGreaterThanOrEqual(1, $all->whereNotIn('source', MarketThemes::DRAFT_SOURCES)->count());
        $this->assertSame('published', MarketThemes::kind('publish'));
        $this->assertSame('draft', MarketThemes::kind('autosave'));
    }
}
