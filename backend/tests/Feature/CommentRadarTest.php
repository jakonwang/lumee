<?php

namespace Tests\Feature;

use App\LeadFinder\LeadAi;
use App\Models\CommentOpportunity;
use App\Models\CommentWatch;
use App\Models\Creator;
use App\Social\CommentRadar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Comment opportunities: videos found for a watched keyword, scored, commented on by hand, their authors → creators. */
class CommentRadarTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    /** Extra YouTube results the fake returns (a later day's search) */
    private array $more = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.anthropic.key' => null, 'services.serpapi.key' => null]);
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
        Http::fake(fn (Request $r) => $this->web($r));
    }

    private function as(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json']);
    }

    private function web(Request $r)
    {
        if (! str_contains($r->url(), 'serpapi.com')) {
            return Http::response('', 404);
        }
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        $json = fn ($d) => Http::response(json_encode($d), 200, ['Content-Type' => 'application/json']);
        if (($q['engine'] ?? '') === 'youtube') {
            return $json(['video_results' => [
                ['title' => 'Best phone case for iPhone 17? Honest review', 'link' => 'https://www.youtube.com/watch?v=fresh00001', 'published_date' => '1 day ago', 'views' => 12400,
                    'description' => 'I tested five cases.', 'channel' => ['name' => 'Case Lab', 'link' => 'https://www.youtube.com/@caselab']],
                ['title' => 'Phone case haul', 'link' => 'https://www.youtube.com/watch?v=old0000002', 'published_date' => '3 weeks ago', 'views' => 3200000,
                    'channel' => ['name' => 'Mega Vlogs', 'link' => 'https://www.youtube.com/@megavlogs']],
                ['title' => 'A playlist', 'link' => 'https://www.youtube.com/playlist?list=PL1'],
                ...$this->more,
            ]]);
        }

        return $json(['organic_results' => [
            ['title' => 'My new phone case 😍 | TikTok', 'link' => 'https://www.tiktok.com/@anna.cases/video/7400000000000000001', 'snippet' => 'phone case unboxing', 'date' => '5 days ago'],
            ['title' => 'Anna (@anna.cases) | TikTok', 'link' => 'https://www.tiktok.com/@anna.cases'],   // a profile, not a video
        ]]);
    }

    public function test_videos_are_found_scored_and_worked_through_by_hand(): void
    {
        $search = ['keyword' => 'phone case', 'country' => 'US', 'platforms' => ['youtube', 'tiktok']];
        $this->as()->postJson('/api/admin/comment-opportunities/search', $search)->assertStatus(422);   // no SerpApi key yet
        $this->as()->putJson('/api/admin/lead-finder/settings', ['serpapi_key' => 'serp-test'])->assertOk();
        $this->as()->postJson('/api/admin/comment-opportunities/search', [...$search, 'platforms' => ['facebook']])->assertStatus(422);
        $this->as()->postJson('/api/admin/comment-opportunities/search', $search)->assertOk()
            ->assertJsonPath('found', 3)->assertJsonPath('new', 3)->assertJsonPath('drafted', 0)->assertJsonPath('watch.daily', true);

        $res = $this->as()->getJson('/api/admin/comment-opportunities')->assertOk()->assertJsonPath('ready.ai', false)->assertJsonPath('today', 0)->assertJsonCount(1, 'watches');
        $list = $res->json('data');
        // Best first: fresh, on topic, a comment still gets seen
        $this->assertSame(['Best phone case for iPhone 17? Honest review', 'My new phone case 😍', 'Phone case haul'], array_column($list, 'title'));
        $this->assertSame(100, $list[0]['score']);
        $this->assertSame('https://www.youtube.com/watch?v=fresh00001', $list[0]['url']);
        $this->assertSame('@anna.cases', $list[1]['channel']);
        $this->assertSame(60, $list[2]['score']);   // 3 weeks old, millions of views: a new comment is buried
        $this->assertNull($list[0]['draft']);
        $this->assertSame(['刚发布（2 天内），评论最容易被看到', '标题或简介和「phone case」相关', '观看量适中，评论不会被淹没'], $list[0]['score_reasons']);

        // Without AI the person writes the comment; posting it by hand marks it done
        $id = $list[0]['id'];
        $this->as()->postJson("/api/admin/comment-opportunities/{$id}/draft")->assertStatus(422);
        $this->as()->patchJson("/api/admin/comment-opportunities/{$id}", ['draft' => 'We make cases too — the raised lip you mention really is what saves the camera.'])->assertOk();
        $this->as()->patchJson("/api/admin/comment-opportunities/{$id}", ['status' => 'commented'])->assertOk()->assertJsonPath('data.status', 'commented');
        $this->as()->patchJson('/api/admin/comment-opportunities/'.$list[2]['id'], ['status' => 'skipped'])->assertOk();
        $this->as()->getJson('/api/admin/comment-opportunities')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('today', 1)
            ->assertJsonPath('counts.commented', 1)->assertJsonPath('counts.skipped', 1);
        $this->assertNotNull(CommentOpportunity::withoutGlobalScope('store')->find($id)->commented_by);

        // The video's author becomes a creator to collaborate with, once
        $this->as()->postJson("/api/admin/comment-opportunities/{$id}/creator")->assertCreated()->assertJsonPath('data.name', 'Case Lab');
        $this->as()->postJson("/api/admin/comment-opportunities/{$id}/creator")->assertOk();
        $creator = Creator::withoutGlobalScope('store')->sole();
        $this->assertSame(['youtube', 'caselab', 'phone case', 'US'], [$creator->platform, $creator->handle, $creator->niche, $creator->country]);

        // Another store sees none of it
        $other = $this->postJson('/api/admin/auth/register', ['name' => 'N', 'email' => 'b@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop B'])->assertCreated();
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$other['token'], 'X-Store-Id' => (string) $other['stores'][0]['id']])
            ->getJson('/api/admin/comment-opportunities?status=commented')->assertOk()->assertJsonCount(0, 'data')->assertJsonCount(0, 'watches');
        $this->withHeaders(['Authorization' => 'Bearer '.$other['token'], 'X-Store-Id' => (string) $other['stores'][0]['id']])
            ->patchJson("/api/admin/comment-opportunities/{$id}", ['status' => 'new'])->assertNotFound();
    }

    public function test_watched_keywords_are_searched_again_every_day_and_only_new_videos_are_added(): void
    {
        $this->as()->putJson('/api/admin/lead-finder/settings', ['serpapi_key' => 'serp-test'])->assertOk();
        $this->as()->postJson('/api/admin/comment-opportunities/search', ['keyword' => 'phone case', 'country' => 'US', 'platforms' => ['youtube']])->assertOk()->assertJsonPath('new', 2);
        $watch = CommentWatch::withoutGlobalScope('store')->sole();

        $this->artisan('lumee:comment-radar')->expectsOutputToContain('Searched 0 keyword(s)')->assertSuccessful();   // searched today already

        $this->travel(1)->days();
        Cache::flush();
        $this->more = [['title' => 'Clear phone case yellowing test', 'link' => 'https://www.youtube.com/shorts/short000003', 'published_date' => '2 hours ago', 'views' => 800]];
        $this->artisan('lumee:comment-radar')->expectsOutputToContain('1 new video(s)')->assertSuccessful();
        $this->assertSame(3, CommentOpportunity::withoutGlobalScope('store')->count());
        $this->assertSame('https://www.youtube.com/watch?v=short000003', CommentOpportunity::withoutGlobalScope('store')->where('external_id', 'short000003')->value('url'));

        // Not daily any more: left alone; deleting the keyword keeps the videos
        $this->as()->patchJson("/api/admin/comment-watches/{$watch->id}", ['daily' => false])->assertOk();
        $this->travel(1)->days();
        $this->artisan('lumee:comment-radar')->expectsOutputToContain('Searched 0 keyword(s)')->assertSuccessful();
        $this->as()->deleteJson("/api/admin/comment-watches/{$watch->id}")->assertOk();
        $this->assertSame(3, CommentOpportunity::withoutGlobalScope('store')->count());
    }

    public function test_the_best_new_videos_get_a_draft_and_a_weak_fit_drops_down_the_list(): void
    {
        config(['services.anthropic.key' => 'sk-test']);
        $this->as()->putJson('/api/admin/lead-finder/settings', ['serpapi_key' => 'serp-test'])->assertOk();
        $asked = [];
        $json = function ($store, $prompt) use (&$asked) {
            $asked[] = $prompt;
            $ids = CommentOpportunity::withoutGlobalScope('store')->orderByDesc('score')->pluck('id', 'external_id');

            return ['items' => array_values(array_filter([
                str_contains($prompt, 'Honest review') ? ['id' => $ids['fresh00001'], 'worth' => true, 'reason_zh' => '视频在问哪款壳好', 'comment' => 'We make cases: look for a raised lip. More at https://shop-a.example', 'comment_zh' => '我们做手机壳：看镜头边缘有没有加高。'] : null,
                str_contains($prompt, 'Phone case haul') ? ['id' => $ids['old0000002'], 'worth' => false, 'reason_zh' => '纯开箱，品牌评论不合适', 'comment' => '', 'comment_zh' => ''] : null,
            ]))];
        };
        $this->mock(LeadAi::class, fn ($m) => $m->shouldReceive('json')->andReturnUsing($json));

        $this->as()->postJson('/api/admin/comment-opportunities/search', ['keyword' => 'phone case', 'country' => 'US', 'platforms' => ['youtube']])->assertOk()->assertJsonPath('drafted', 1);
        $this->assertCount(1, $asked);   // one call for the whole batch
        $this->assertStringContainsString('never as a customer', $asked[0]);
        $list = collect($this->as()->getJson('/api/admin/comment-opportunities')->json('data'))->keyBy('title');
        $good = $list['Best phone case for iPhone 17? Honest review'];
        $this->assertSame('We make cases: look for a raised lip. More at', $good['draft']);   // the link is taken out
        $this->assertContains('AI：视频在问哪款壳好', $good['score_reasons']);
        $weak = $list['Phone case haul'];
        $this->assertSame(30, $weak['score']);
        $this->assertNull($weak['draft']);

        // Editing the draft drops the translation of the old text
        $this->as()->patchJson('/api/admin/comment-opportunities/'.$good['id'], ['draft' => 'Raised lips matter most.'])->assertOk()->assertJsonPath('data.draft_zh', null);
    }

    public function test_drafts_never_carry_links_or_addresses_and_dates_are_read(): void
    {
        $this->assertSame('Great tip! See for more, or write', CommentRadar::clean('Great tip! See https://shop.example/x for more, or write hi@shop.example'));
        $this->assertNull(CommentRadar::publishedAt('soon'));
        $this->assertSame(14, (int) CommentRadar::publishedAt('Streamed 2 weeks ago')->diffInDays(now(), true));
        $this->assertSame('2026-11-05', CommentRadar::publishedAt('Nov 5, 2026')?->toDateString());
        $this->assertNull(CommentRadar::fromGoogle('instagram', ['title' => 'A profile', 'link' => 'https://www.instagram.com/some.shop/']));
        $this->assertSame('DAbc12345', CommentRadar::fromGoogle('instagram', ['title' => 'Reel', 'link' => 'https://www.instagram.com/some.shop/reel/DAbc12345/'])['external_id']);
    }
}
