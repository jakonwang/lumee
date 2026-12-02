<?php

namespace Tests\Feature;

use App\LeadFinder\LeadAi;
use App\LeadFinder\LeadPipeline;
use App\LeadFinder\LeadSettings;
use App\LeadFinder\RunLeadSearch;
use App\LeadFinder\SafeFetcher;
use App\Models\Lead;
use App\Models\LeadSearch;
use App\Models\Store;
use App\Tenancy\CurrentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Lead finder: automatic AI analysis only runs on leads the rules already rate high enough (saves tokens). */
class LeadAiPrefilterTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
        $this->app->instance(SafeFetcher::class, new SafeFetcher(fn () => ['93.184.216.34']));   // no real network
        Http::fake(fn () => Http::response('', 404));
    }

    private function as(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json']);
    }

    private function settings(array $data): void
    {
        $this->as()->putJson('/api/admin/lead-finder/settings', ['anthropic_key' => 'sk-ant-test', ...$data])->assertOk();
    }

    /** A search with two leads already read: one clearly relevant and reachable, one unrelated with no contact. */
    private function searchWithLeads(array $extra = []): array
    {
        $store = Store::findOrFail($this->a['store_id']);
        app(CurrentStore::class)->set($store);
        $search = LeadSearch::create(['name' => 'Test', 'industry' => 'custom', 'keywords' => ['phone case'], 'country' => 'US', 'cities' => [], 'source' => 'manual', 'status' => 'queued']);
        $good = Lead::create([
            'lead_search_id' => $search->id, 'source' => 'manual', 'source_id' => 'pcw.com', 'name' => 'Phone Case Wholesale Ltd', 'category' => 'mobile phone accessories',
            'website' => 'https://pcw.com', 'domain' => 'pcw.com', 'emails' => ['sales@pcw.com'], 'phone' => '+1 555 0100', 'socials' => [],
            'summary' => 'Phone case wholesale distributor', 'enrich_status' => 'done', ...$extra,
        ]);
        $bad = Lead::create([
            'lead_search_id' => $search->id, 'source' => 'manual', 'source_id' => 'bakery', 'name' => 'Joe Bakery', 'category' => 'bakery',
            'emails' => [], 'socials' => [], 'enrich_status' => 'skipped',
        ]);

        return [$search, $good, $bad];
    }

    private function mockAi(int $times): void
    {
        $this->mock(LeadAi::class, fn ($m) => $m->shouldReceive('analyze')->times($times)
            ->andReturn(['fit' => 90, 'segment' => 'wholesale', 'summary' => '手机壳批发商', 'reasons' => ['主营手机壳']]));
    }

    private function runSearch(int $searchId, ?array $ids = null, bool $analyze = false): LeadSearch
    {
        (new RunLeadSearch($searchId, 60, $ids, $analyze))->handle(app(CurrentStore::class), app(LeadPipeline::class));

        return LeadSearch::withoutGlobalScope('store')->findOrFail($searchId);
    }

    public function test_auto_ai_skips_leads_below_the_rule_score(): void
    {
        $this->settings(['ai_auto' => true, 'ai_min_score' => 60]);
        [$search, $good, $bad] = $this->searchWithLeads();
        $this->mockAi(1);

        $search = $this->runSearch($search->id);

        $this->assertSame('done', $search->status, (string) $search->error);
        $this->assertSame(1, $search->ai_analyzed);
        $this->assertSame(1, $search->ai_skipped);
        $this->assertTrue($good->fresh()->ai_scored);
        $this->assertFalse($bad->fresh()->ai_scored);
        $this->assertLessThan(60, $bad->fresh()->score);
        $this->as()->getJson('/api/admin/lead-searches/'.$search->id)->assertOk()
            ->assertJsonPath('data.ai_analyzed', 1)->assertJsonPath('data.ai_skipped', 1);
    }

    public function test_threshold_zero_analyzes_everything(): void
    {
        $this->settings(['ai_auto' => true, 'ai_min_score' => 0]);
        [$search] = $this->searchWithLeads();
        $this->mockAi(2);

        $search = $this->runSearch($search->id);

        $this->assertSame(2, $search->ai_analyzed);
        $this->assertSame(0, $search->ai_skipped);
    }

    public function test_explicit_analyze_ignores_the_threshold(): void
    {
        $this->settings(['ai_auto' => false, 'ai_min_score' => 60]);
        [$search, $good, $bad] = $this->searchWithLeads();
        $this->mockAi(2);

        $search = $this->runSearch($search->id, [$good->id, $bad->id], analyze: true);

        $this->assertSame(2, $search->ai_analyzed);
        $this->assertSame(0, $search->ai_skipped);
        $this->assertTrue($bad->fresh()->ai_scored);
    }

    public function test_already_ai_scored_lead_is_not_reanalyzed_automatically(): void
    {
        $this->settings(['ai_auto' => true, 'ai_min_score' => 0]);
        [$search, $good] = $this->searchWithLeads(['ai_scored' => true, 'score' => 88, 'segment' => 'wholesale']);
        $this->mockAi(1);   // only the bakery

        $search = $this->runSearch($search->id);

        $this->assertSame(1, $search->ai_analyzed);
        $this->assertSame(0, $search->ai_skipped);   // kept its AI judgement: not counted as "filtered out by the rules"
        $this->assertSame(88, $good->fresh()->score);   // the earlier AI score is kept, not replaced by the rule score
        $this->assertTrue($good->fresh()->ai_scored);
    }

    public function test_a_rescraped_lead_under_the_line_no_longer_shows_as_ai_analysed(): void
    {
        $this->settings(['ai_auto' => true, 'ai_min_score' => 100]);   // nothing reaches the line
        [$search, , $bad] = $this->searchWithLeads();
        $bad->forceFill(['ai_scored' => true, 'score' => 77])->save();   // judged by the AI earlier
        $this->mockAi(0);

        $this->runSearch($search->id, [$bad->id]);   // re-scraped: the rules score it again

        $this->assertFalse($bad->fresh()->ai_scored);   // its score is the rule score now, and says so
        $this->assertLessThan(77, $bad->fresh()->score);
    }

    public function test_settings_save_and_clamp_ai_min_score(): void
    {
        $this->as()->getJson('/api/admin/lead-finder/meta')->assertOk()->assertJsonPath('settings.ai_min_score', LeadSettings::AI_MIN_SCORE);
        $this->as()->putJson('/api/admin/lead-finder/settings', ['ai_min_score' => 150])->assertStatus(422)->assertJsonValidationErrors('ai_min_score');
        $this->as()->putJson('/api/admin/lead-finder/settings', ['ai_min_score' => 70])->assertOk()->assertJsonPath('settings.ai_min_score', 70);
        // Other settings saved later keep it
        $this->as()->putJson('/api/admin/lead-finder/settings', ['ai_auto' => false])->assertOk()->assertJsonPath('settings.ai_min_score', 70);

        $store = Store::findOrFail($this->a['store_id']);
        LeadSettings::save($store, ['ai_min_score' => 250]);
        $this->assertSame(100, LeadSettings::aiMinScore($store->fresh()));
        $this->assertSame(100, LeadSettings::public($store->fresh())['ai_min_score']);
    }
}
