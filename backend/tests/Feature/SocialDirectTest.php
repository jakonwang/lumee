<?php

namespace Tests\Feature;

use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\SocialVideo;
use App\Models\Store;
use App\Tenancy\CurrentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 社媒账号: Instagram / Facebook Pages (Meta sign-in) and YouTube (Google sign-in) connected by the merchant, posted to
 * by lumee itself through the platforms' APIs. Meta and Google are faked.
 */
class SocialDirectTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    /** Fake platform state */
    private string $igStatus = 'IN_PROGRESS';

    private string $fbStatus = 'processing';

    private bool $tokenRevoked = false;

    private int $containers = 0;

    private int $refreshes = 0;

    private ?string $uploadedTitle = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.meta_social' => ['app_id' => 'meta-app', 'app_secret' => 'meta-secret', 'version' => 'v26.0'],
            'services.youtube' => ['client_id' => 'yt-client', 'client_secret' => 'yt-secret'],
            'app.url' => 'http://localhost', 'lumee.admin_url' => 'http://admin.test']);
        Storage::fake(config('lumee.media_disk'));
        $this->a = $this->register('a@example.com', 'Shop A');
        $this->b = $this->register('b@example.com', 'Shop B');
        Http::fake(fn (Request $req) => $this->platform($req));
    }

    private function platform(Request $req)
    {
        $url = $req->url();
        $path = (string) parse_url($url, PHP_URL_PATH);
        $revoked = Http::response(['error' => ['message' => 'Error validating access token: The session has been invalidated.', 'code' => 190]], 400);

        return match (true) {
            // Meta sign-in and accounts
            str_ends_with($path, '/oauth/access_token') => Http::response(['access_token' => str_contains($url, 'fb_exchange_token') ? 'user-long' : 'user-short']),
            str_ends_with($path, '/me/accounts') => Http::response(['data' => [
                ['id' => 'page1', 'name' => 'Aurora Page', 'access_token' => 'page-token', 'picture' => ['data' => ['url' => 'https://cdn.test/p.jpg']],
                    'instagram_business_account' => ['id' => 'ig1', 'username' => 'aurora.jewels', 'name' => 'Aurora']],
            ]]),
            // Instagram Reels
            $this->tokenRevoked && str_contains($url, 'graph.facebook.com') => $revoked,
            $req->method() === 'POST' && $path === '/v26.0/ig1/media' => Http::response(['id' => 'container'.(++$this->containers)]),
            $req->method() === 'GET' && str_starts_with($path, '/v26.0/container') => Http::response(['status_code' => $this->igStatus, 'id' => 'x']),
            $path === '/v26.0/ig1/media_publish' => Http::response(['id' => 'igmedia1']),
            $path === '/v26.0/igmedia1' => Http::response(['permalink' => 'https://www.instagram.com/reel/ABC/']),
            $path === '/v26.0/igmedia1/insights' => Http::response(['data' => [['name' => 'views', 'values' => [['value' => 1200]]], ['name' => 'likes', 'values' => [['value' => 80]]], ['name' => 'comments', 'values' => [['value' => 5]]]]]),
            // Facebook Page Reels
            $path === '/v26.0/page1/video_reels' && $req['upload_phase'] === 'start' => Http::response(['video_id' => 'fbv1', 'upload_url' => 'https://rupload.facebook.com/video-upload/v26.0/fbv1']),
            str_contains($url, 'rupload.facebook.com') => Http::response(['success' => true]),
            $path === '/v26.0/page1/video_reels' && $req['upload_phase'] === 'finish' => Http::response(['success' => true]),
            $path === '/v26.0/fbv1' && str_contains($url, 'status') => Http::response(['status' => ['video_status' => $this->fbStatus], 'permalink_url' => '/reel/fbv1']),
            // Google / YouTube
            $path === '/token' => $this->googleToken($req),
            $path === '/youtube/v3/channels' => Http::response(['items' => [['id' => 'UC1', 'snippet' => ['title' => 'Aurora TV', 'customUrl' => '@auroratv', 'thumbnails' => ['default' => ['url' => 'https://yt.test/a.jpg']]]]]]),
            $path === '/upload/youtube/v3/videos' && $req->method() === 'POST' => $this->ytSession($req),
            $path === '/upload/session/1' => Http::response(['id' => 'yt1']),
            $path === '/youtube/v3/videos' => Http::response(['items' => [['id' => 'yt1', 'statistics' => ['viewCount' => '300', 'likeCount' => '12', 'commentCount' => '2'], 'status' => ['privacyStatus' => 'private']]]]),
            default => Http::response(['error' => ['message' => 'unexpected '.$req->method().' '.$url]], 404),
        };
    }

    private function googleToken(Request $req)
    {
        if ($req['grant_type'] === 'refresh_token') {
            $this->refreshes++;

            return Http::response(['access_token' => 'yt-access-2', 'expires_in' => 3600]);
        }

        return Http::response(['access_token' => 'yt-access-1', 'refresh_token' => 'yt-refresh', 'expires_in' => 3600]);
    }

    private function ytSession(Request $req)
    {
        $this->uploadedTitle = $req['snippet']['title'] ?? null;

        return Http::response('', 200, ['Location' => 'https://www.googleapis.com/upload/session/1']);
    }

    private function register(string $email, string $name): array
    {
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => $email, 'password' => 'secret-pass', 'store_name' => $name])->assertCreated();

        return ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
    }

    private function as(array $who): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$who['token'], 'X-Store-Id' => (string) $who['store_id'], 'Accept' => 'application/json']);
    }

    /** Sign in with the platform and come back; returns the ticket */
    private function signIn(array $who, string $provider): string
    {
        $url = $this->as($who)->postJson('/api/admin/social-accounts/connect', ['provider' => $provider])->assertOk()->json('url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame("http://localhost/social/oauth/{$provider}/callback", $q['redirect_uri']);
        $back = $this->get("/social/oauth/{$provider}/callback?".http_build_query(['code' => 'c1', 'state' => $q['state']]))->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('http://admin.test/social/accounts?ticket=', $back);
        parse_str((string) parse_url($back, PHP_URL_QUERY), $r);

        return $r['ticket'];
    }

    private function connect(array $who, string $provider): void
    {
        $this->as($who)->postJson('/api/admin/social-accounts/complete', ['ticket' => $this->signIn($who, $provider)])->assertOk();
    }

    private function video(array $who): SocialVideo
    {
        app(CurrentStore::class)->set(Store::find($who['store_id']));
        Storage::disk(config('lumee.media_disk'))->put("social/v{$who['store_id']}.mp4", 'mp4-bytes');

        return SocialVideo::create(['prompt' => 'x', 'aspect_ratio' => '9:16', 'duration_sec' => 5, 'shots' => [], 'status' => 'ready',
            'disk' => config('lumee.media_disk'), 'path' => "social/v{$who['store_id']}.mp4", 'caption' => 'Gold hoops', 'hashtags' => ['hoops']]);
    }

    private function uid(string $platform): string
    {
        return SocialAccount::withoutGlobalScopes()->where('store_id', $this->a['store_id'])->where('platform', $platform)->firstOrFail()->uid();
    }

    private function postVideo(int $videoId, string $uid, array $extra = []): SocialPost
    {
        $id = $this->as($this->a)->postJson('/api/admin/social-posts', ['video_id' => $videoId, 'accounts' => [['uid' => $uid, 'name' => 'x']], 'caption' => "Gold hoops for every day\n\n#hoops"] + $extra)
            ->assertCreated()->json('data.0.id');

        return SocialPost::withoutGlobalScopes()->findOrFail($id);
    }

    private function tick(int $minutes): void
    {
        $this->travel($minutes)->minutes();
        $this->artisan('lumee:social-posts')->assertSuccessful();
    }

    public function test_connecting_meta_brings_the_page_and_its_instagram_account_to_this_store_only(): void
    {
        $ticket = $this->signIn($this->a, 'meta');
        // Another store (or someone the link was sent to) can't redeem it — and doesn't burn it
        $this->as($this->b)->postJson('/api/admin/social-accounts/complete', ['ticket' => $ticket])->assertStatus(422);
        $this->as($this->a)->postJson('/api/admin/social-accounts/complete', ['ticket' => $ticket])->assertOk()->assertJsonPath('connected', 2);
        $this->as($this->a)->postJson('/api/admin/social-accounts/complete', ['ticket' => $ticket])->assertStatus(422);   // once

        $list = $this->as($this->a)->getJson('/api/admin/social-accounts')->assertOk()->assertJsonPath('providers.meta', true)->json('data');
        $this->assertEqualsCanonicalizing(['facebook', 'instagram'], array_column($list, 'platform'));
        $this->assertArrayNotHasKey('access_token', $list[0]);
        $this->assertNotSame('page-token', DB::table('social_accounts')->value('access_token'));   // encrypted
        $this->as($this->b)->getJson('/api/admin/social-accounts')->assertOk()->assertJsonCount(0, 'data');

        // They show up as accounts a video can go to, without Klipmill or a computer
        $accounts = $this->as($this->a)->getJson('/api/admin/social-posts/accounts')->assertOk()->assertJsonPath('online', false)->json('accounts');
        $this->assertSame(['facebook', 'instagram'], array_column($accounts, 'platform'));
        $this->assertStringStartsWith('direct:', $accounts[0]['uid']);

        // Signing in again updates instead of duplicating; cancelling comes back with an error
        $this->connect($this->a, 'meta');
        $this->assertSame(2, SocialAccount::withoutGlobalScopes()->count());
        $this->get('/social/oauth/meta/callback?error=access_denied&state=garbage')->assertRedirect('http://admin.test/social/accounts?error=invalid');
    }

    public function test_an_instagram_reel_is_published_once_meta_has_processed_it_and_its_numbers_come_back(): void
    {
        $this->connect($this->a, 'meta');
        $video = $this->video($this->a);
        $post = $this->postVideo($video->id, $this->uid('instagram'));
        $post->refresh();
        $this->assertSame('submitted', $post->status);
        $this->assertSame('container1', $post->external_id);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/ig1/media') && $r['media_type'] === 'REELS'
            && str_starts_with($r['video_url'], 'http') && $r['caption'] === "Gold hoops for every day\n\n#hoops");   // no link in Instagram text

        $this->tick(6);
        $this->assertSame('submitted', $post->fresh()->status);   // still processing
        $this->igStatus = 'FINISHED';
        $this->tick(6);
        $post->refresh();
        $this->assertSame('published', $post->status);
        $this->assertSame('igmedia1', $post->external_id);
        $this->assertSame('https://www.instagram.com/reel/ABC/', $post->link);

        $this->tick(1);
        $post->refresh();
        $this->assertSame([1200, 80, 5], [$post->views, $post->likes, $post->comments]);
        $this->as($this->a)->getJson('/api/admin/social-posts/report?days=7')->assertOk()->assertJsonPath('totals.views', 1200)->assertJsonPath('videos.0.likes', 80);
        $this->as($this->a)->getJson('/api/admin/social-posts')->assertOk()->assertJsonPath('data.0.views', 1200)->assertJsonPath('data.0.direct', true);
    }

    public function test_a_facebook_reel_carries_the_tracked_link_and_a_scheduled_post_waits_for_its_time(): void
    {
        $this->connect($this->a, 'meta');
        $productId = $this->as($this->a)->postJson('/api/admin/products', ['title' => 'Gold Hoops', 'price' => 30, 'inventory' => 5, 'status' => 'active'])->assertCreated()->json('data.id');
        $video = $this->video($this->a);
        $video->update(['product_id' => $productId]);
        $at = now()->addHours(2)->startOfMinute();
        $post = $this->postVideo($video->id, $this->uid('facebook'), ['scheduled_at' => $at->toIso8601String()]);
        $this->assertSame('queued', $post->fresh()->status);
        $this->tick(30);
        $this->assertSame('queued', $post->fresh()->status);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'video_reels'));

        $this->tick(91);   // its time
        $post->refresh();
        $this->assertSame('submitted', $post->status);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'rupload.facebook.com') && str_starts_with($r->header('file_url')[0] ?? '', 'http'));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && ($r->data()['upload_phase'] ?? null) === 'finish' && str_contains($r['description'], "Shop: {$post->trackedUrl(Store::find($this->a['store_id']))}"));
        $this->fbStatus = 'ready';
        $this->tick(6);
        $this->assertSame('published', $post->fresh()->status);
        $this->assertSame('https://www.facebook.com/reel/fbv1', $post->fresh()->link);
    }

    public function test_a_revoked_sign_in_fails_the_post_and_asks_to_reconnect(): void
    {
        $this->connect($this->a, 'meta');
        $video = $this->video($this->a);
        $this->tokenRevoked = true;
        $post = $this->postVideo($video->id, $this->uid('instagram'))->fresh();
        $this->assertSame('failed', $post->status);
        $this->assertStringContainsString('重新连接', $post->error);
        $this->assertSame('broken', SocialAccount::withoutGlobalScopes()->where('platform', 'instagram')->value('status'));
        // A broken account isn't offered, and can't be posted to
        $this->assertNotContains('instagram', array_column($this->as($this->a)->getJson('/api/admin/social-posts/accounts')->json('accounts'), 'platform'));
        $this->as($this->a)->postJson('/api/admin/social-posts', ['video_id' => $video->id, 'accounts' => [['uid' => $this->uid('instagram'), 'name' => 'x']], 'caption' => 'x'])->assertStatus(422);
        // Store B can't post to A's account
        $this->as($this->b)->postJson('/api/admin/social-posts', ['video_id' => $this->video($this->b)->id, 'accounts' => [['uid' => $this->uid('facebook'), 'name' => 'x']], 'caption' => 'x'])->assertStatus(422);
    }

    public function test_youtube_uploads_a_short_refreshes_its_sign_in_and_says_when_youtube_kept_it_private(): void
    {
        $this->connect($this->a, 'google');
        $this->assertSame('Aurora TV', SocialAccount::withoutGlobalScopes()->where('platform', 'youtube')->value('name'));
        $video = $this->video($this->a);
        $post = $this->postVideo($video->id, $this->uid('youtube'))->fresh();
        $this->assertSame('published', $post->status);
        $this->assertSame('https://www.youtube.com/shorts/yt1', $post->link);
        $this->assertSame('Gold hoops for every day #Shorts', $this->uploadedTitle);
        $this->assertSame(0, $this->refreshes);

        $this->tick(120);   // the hour-long Google token has run out: refreshed on the way
        $post->refresh();
        $this->assertSame(1, $this->refreshes);
        $this->assertSame(300, $post->views);
        $this->assertStringContainsString('仅自己可见', $post->error);
    }

    public function test_disconnecting_fails_what_was_still_waiting(): void
    {
        $this->connect($this->a, 'meta');
        $video = $this->video($this->a);
        $post = $this->postVideo($video->id, $this->uid('instagram'), ['scheduled_at' => now()->addDay()->toIso8601String()]);
        $id = SocialAccount::withoutGlobalScopes()->where('platform', 'instagram')->value('id');
        $this->as($this->b)->deleteJson("/api/admin/social-accounts/{$id}")->assertNotFound();
        $this->as($this->a)->deleteJson("/api/admin/social-accounts/{$id}")->assertOk();
        $this->assertSame('failed', $post->fresh()->status);
    }
}
