<?php

namespace Tests\Feature;

use App\Models\SocialPost;
use App\Models\SocialVideo;
use App\Models\Store;
use App\Tenancy\CurrentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Social posts: a ready video → Klipmill's publish API → the owner's computer → a GeeLark cloud phone.
 * Klipmill is faked: the computer can be on or off, and posts move as the test says.
 */
class SocialPostTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'kmk_store-key-123';

    private const TIKTOK = ['uid' => 'geelark:p1:tiktok', 'name' => '☁ Phone 1 · TikTok'];

    private const INSTAGRAM = ['uid' => 'geelark:p1:instagram', 'name' => '☁ Phone 1 · Instagram'];

    private array $a;

    private array $b;

    private bool $online = true;

    /** Klipmill posts: id => [state, error, link, body] */
    private array $remote = [];

    private int $uploads = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.klipmill.url' => 'https://klipmill.test', 'services.klipmill.key' => null]);
        Storage::fake(config('lumee.media_disk'));
        $this->a = $this->register('a@example.com', 'Shop A');
        $this->b = $this->register('b@example.com', 'Shop B');
        Http::fake(function (Request $req) {
            $path = parse_url($req->url(), PHP_URL_PATH);
            if (($req->header('Authorization')[0] ?? '') !== 'Bearer '.self::KEY) {
                return Http::response(['ok' => false, 'error' => 'bad key'], 401);
            }
            $offline = Http::response(['ok' => false, 'code' => 'DESKTOP_OFFLINE', 'error' => '电脑端不在线：请打开电脑上的 Klipmill 并登录同一账号'], 503);

            return match (true) {
                $path === '/api/v1/me' => Http::response(['ok' => true, 'user' => ['account' => 'boss@example.com']]),
                $req->method() === 'PUT' && $path === '/api/v1/files' => Http::response(['ok' => true, 'fileId' => 'vid_'.(++$this->uploads)]),
                $req->method() === 'GET' && $path === '/api/v1/publish/accounts' => Http::response(['ok' => true, 'online' => $this->online,
                    'accounts' => $this->online ? [self::TIKTOK + ['platform' => 'tiktok'], self::INSTAGRAM + ['platform' => 'instagram']] : []]),
                $req->method() === 'POST' && $path === '/api/v1/publish/posts' => $this->online ? $this->klipmillPost($req) : $offline,
                $req->method() === 'GET' && $path === '/api/v1/publish/posts' => Http::response(['ok' => true, 'online' => $this->online, 'posts' => $this->online
                    ? array_values(array_map(fn ($id) => array_filter(['id' => $id, 'state' => $this->remote[$id]['state'], 'error' => $this->remote[$id]['error'], 'link' => $this->remote[$id]['link']]),
                        array_values(array_intersect(explode(',', $req['ids']), array_keys($this->remote))))) : []]),
                default => Http::response(['ok' => false, 'error' => 'not found'], 404),
            };
        });
    }

    private function klipmillPost(Request $req)
    {
        if ($req['caption'] === 'refuse') {
            return Http::response(['ok' => false, 'code' => 'RELAY_FAILED', 'error' => 'GeeLark API Key 无效'], 502);
        }
        $id = 't'.(count($this->remote) + 1);
        $this->remote[$id] = ['state' => 'scheduled', 'error' => null, 'link' => null, 'body' => $req->data()];

        return Http::response(['ok' => true, 'post' => ['id' => $id, 'state' => 'scheduled']]);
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

    private function video(array $who, string $status = 'ready'): SocialVideo
    {
        $this->as($who)->putJson('/api/admin/social-videos/settings', ['api_key' => self::KEY])->assertOk();
        app(CurrentStore::class)->set(Store::find($who['store_id']));
        Storage::disk(config('lumee.media_disk'))->put("social/v{$who['store_id']}.mp4", 'mp4-bytes');

        return SocialVideo::create(['prompt' => 'x', 'aspect_ratio' => '9:16', 'duration_sec' => 5, 'shots' => [], 'status' => $status,
            'disk' => config('lumee.media_disk'), 'path' => "social/v{$who['store_id']}.mp4", 'caption' => 'Gold hoops', 'hashtags' => ['hoops']]);
    }

    private function schedule(int $videoId, array $accounts, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->as($this->a)->postJson('/api/admin/social-posts', ['video_id' => $videoId, 'accounts' => $accounts, 'caption' => "Gold hoops\n\n#hoops"] + $extra);
    }

    private function tick(int $minutes = 1): void
    {
        $this->travel($minutes)->minutes();
        $this->artisan('lumee:social-posts')->assertSuccessful();
    }

    public function test_lists_the_computers_cloud_phone_accounts(): void
    {
        $this->as($this->a)->getJson('/api/admin/social-posts/accounts')->assertOk()->assertJsonPath('online', false)->assertJsonPath('accounts', []);
        $this->video($this->a);
        $this->as($this->a)->getJson('/api/admin/social-posts/accounts')->assertOk()->assertJsonPath('online', true)
            ->assertJsonPath('accounts.0.uid', 'geelark:p1:tiktok')->assertJsonPath('accounts.1.platform', 'instagram');
        $this->online = false;
        $this->as($this->a)->getJson('/api/admin/social-posts/accounts')->assertOk()->assertJsonPath('online', false);
    }

    public function test_a_video_goes_to_two_accounts_and_is_followed_until_published(): void
    {
        $video = $this->video($this->a);
        $at = now()->addHours(3);
        $this->schedule($video->id, [self::TIKTOK, self::INSTAGRAM], ['scheduled_at' => $at->toIso8601String()])->assertCreated()
            ->assertJsonCount(2, 'data')->assertJsonPath('data.0.status', 'submitted')->assertJsonPath('data.1.account.platform', 'instagram');

        // Uploaded once per post, handed over with the caption and the time; GeeLark keeps the time
        $this->assertSame(2, $this->uploads);
        $this->assertSame("Gold hoops\n\n#hoops", $this->remote['t1']['body']['caption']);
        $this->assertSame('geelark:p1:tiktok', $this->remote['t1']['body']['accountUid']);
        $this->assertSame($at->utc()->toIso8601String(), $this->remote['t1']['body']['scheduleAt']);
        $this->assertSame("lumee:{$this->a['store_id']}:{$video->id}", $this->remote['t1']['body']['sourceRef']);

        // Checked every few minutes; GeeLark posts one and fails the other
        $this->tick(2);
        $this->assertSame(['submitted', 'submitted'], SocialPost::withoutGlobalScopes()->orderBy('id')->pluck('status')->all());
        $this->remote['t1'] = ['state' => 'published', 'link' => 'https://www.tiktok.com/@shop/video/1'] + $this->remote['t1'];
        $this->remote['t2'] = ['state' => 'failed', 'error' => 'Instagram 账号未登录'] + $this->remote['t2'];
        $this->tick(2);
        $this->assertSame('submitted', SocialPost::withoutGlobalScopes()->find(1)->status, 'not checked again before 5 minutes');
        $this->tick(4);
        $list = $this->as($this->a)->getJson('/api/admin/social-posts')->assertOk();
        $rows = collect($list->json('data'))->keyBy('id');
        $this->assertSame(['published', 'https://www.tiktok.com/@shop/video/1'], [$rows[1]['status'], $rows[1]['link']]);
        $this->assertSame(['failed', 'Instagram 账号未登录'], [$rows[2]['status'], $rows[2]['error']]);
        $list->assertJsonPath('counts.published', 1)->assertJsonPath('counts.failed', 1);

        // Retry: handed over again without uploading again; a published post can't be removed from here
        $this->as($this->a)->postJson('/api/admin/social-posts/2/retry')->assertOk()->assertJsonPath('data.status', 'submitted');
        $this->assertSame(2, $this->uploads);
        $this->assertSame('vid_2', $this->remote['t3']['body']['fileId']);
        $this->as($this->a)->deleteJson('/api/admin/social-posts/1')->assertUnprocessable();
    }

    public function test_waits_while_the_computer_is_off_and_gives_up_a_day_late(): void
    {
        $video = $this->video($this->a);
        $this->online = false;
        $id = $this->schedule($video->id, [self::TIKTOK])->assertCreated()->assertJsonPath('data.0.status', 'queued')->assertJsonPath('data.0.waiting', true)->json('data.0.id');
        $this->assertStringContainsString('电脑端不在线', SocialPost::withoutGlobalScopes()->find($id)->error);

        // Tried again later; once the computer is on, it goes out
        $this->tick(3);
        $this->online = true;
        $this->tick(5);
        $post = SocialPost::withoutGlobalScopes()->find($id);
        $this->assertSame('submitted', $post->status);
        $this->assertNull($post->error);
        $this->assertSame(1, $this->uploads, 'the upload is kept between tries');

        // Never on: a day past due it fails
        $this->online = false;
        $late = $this->schedule($video->id, [self::INSTAGRAM])->json('data.0.id');
        $this->travel(25)->hours();
        $this->artisan('lumee:social-posts')->assertSuccessful();
        $this->assertSame('failed', SocialPost::withoutGlobalScopes()->find($late)->status);
        $this->assertStringContainsString('电脑端一直不在线', SocialPost::withoutGlobalScopes()->find($late)->error);
    }

    public function test_what_the_computer_refuses_fails_right_away(): void
    {
        $video = $this->video($this->a);
        $this->as($this->a)->postJson('/api/admin/social-posts', ['video_id' => $video->id, 'accounts' => [self::TIKTOK], 'caption' => 'refuse'])->assertCreated()
            ->assertJsonPath('data.0.status', 'failed')->assertJsonPath('data.0.error', 'Klipmill: GeeLark API Key 无效');
        $this->as($this->a)->deleteJson('/api/admin/social-posts/1')->assertOk();
    }

    public function test_checks_the_request(): void
    {
        $video = $this->video($this->a);
        $this->schedule($video->id, [['uid' => 'creatok-shop-1', 'name' => 'x']])->assertJsonValidationErrors('accounts.0.uid');
        $this->schedule($video->id, [['uid' => 'geelark:p1:myspace', 'name' => 'x']])->assertJsonValidationErrors('accounts.0.uid');
        $this->schedule($video->id, [])->assertJsonValidationErrors('accounts');
        $this->schedule($video->id, [self::TIKTOK], ['scheduled_at' => now()->addDays(91)->toIso8601String()])->assertJsonValidationErrors('scheduled_at');
        $this->as($this->a)->postJson('/api/admin/social-posts', ['video_id' => $video->id, 'accounts' => [self::TIKTOK], 'caption' => ''])->assertJsonValidationErrors('caption');
        $generating = $this->video($this->a, 'generating');
        $this->schedule($generating->id, [self::TIKTOK])->assertJsonValidationErrors('video_id');
        $this->assertSame(0, SocialPost::withoutGlobalScopes()->count());
    }

    public function test_each_post_has_a_tracked_link_and_its_orders_are_credited_to_it(): void
    {
        config(['lumee.storefront_scheme' => 'http', 'lumee.storefront_port' => null]);
        $productId = $this->as($this->a)->postJson('/api/admin/products', ['title' => 'Gold Hoops', 'price' => 30, 'inventory' => 5, 'status' => 'active'])->assertCreated()->json('data.id');
        $video = $this->video($this->a);
        $video->update(['product_id' => $productId]);
        $posts = $this->schedule($video->id, [self::TIKTOK, ['uid' => 'geelark:p1:youtube', 'name' => 'Phone 1 · YouTube']])->assertCreated()->json('data');
        [$tiktok, $youtube] = [SocialPost::withoutGlobalScopes()->find($posts[0]['id']), SocialPost::withoutGlobalScopes()->find($posts[1]['id'])];

        // YouTube shows clickable links in the text: the post carries its own; TikTok's text stays as written (link in bio)
        $this->assertSame("Gold hoops\n\n#hoops", $tiktok->caption);
        $this->assertSame("Gold hoops\n\n#hoops\n\nShop: http://shop-a.lumee.localhost/v/{$youtube->link_token}", $youtube->caption);
        $this->assertSame($youtube->caption, $this->remote['t2']['body']['caption'], 'handed over with the link');
        $this->assertSame("http://shop-a.lumee.localhost/v/{$tiktok->link_token}", $posts[0]['tracked_url']);

        // The link counts the click (not link previews) and lands on the product, tagged
        $browser = ['User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0) Mobile/15E148'];
        $this->get("http://shop-a.lumee.localhost/v/{$tiktok->link_token}", $browser)
            ->assertRedirect('/products/'.\App\Models\Product::withoutGlobalScopes()->find($productId)->handle."?utm_source=tiktok&utm_medium=social&utm_campaign=lumee-video&utm_content=sp{$tiktok->id}");
        $this->get("http://shop-a.lumee.localhost/v/{$tiktok->link_token}", ['User-Agent' => 'facebookexternalhit/1.1'])->assertRedirect();
        $this->get('http://shop-a.lumee.localhost/v/nosuchlink', $browser)->assertRedirect('/');
        $this->assertSame(1, $tiktok->fresh()->clicks);

        // The visit keeps utm_content
        $this->get("http://shop-a.lumee.localhost/?utm_source=tiktok&utm_medium=social&utm_campaign=lumee-video&utm_content=sp{$tiktok->id}", $browser)->assertOk();
        $this->assertSame("sp{$tiktok->id}", DB::table('analytics_sessions')->value('utm_content'));

        // Two more visits from the link, one with a paid order of 45.00; a profile visit from TikTok without the link
        $visit = fn (array $attrs, ?int $total = null) => DB::table('analytics_sessions')->insert([
            'store_id' => $this->a['store_id'], 'token' => (string) Str::uuid(), 'visitor' => (string) Str::uuid(), 'started_at' => now(), 'last_seen_at' => now(), 'source' => 'social',
            'order_id' => $total === null ? null : DB::table('orders')->insertGetId(['store_id' => $this->a['store_id'], 'number' => 1001, 'token' => (string) Str::uuid(), 'email' => 'c@example.com',
                'currency' => 'USD', 'subtotal' => $total, 'total' => $total, 'shipping_address' => '{}', 'payment_gateway' => 'test', 'financial_status' => 'paid', 'exchange_rate' => 1,
                'created_at' => now(), 'updated_at' => now()]), ...$attrs]);
        $visit(['utm_content' => "sp{$tiktok->id}", 'added_to_cart' => true], 4500);
        $visit(['utm_content' => "sp{$tiktok->id}"]);
        $visit(['referrer_host' => 'tiktok.com']);

        $r = $this->as($this->a)->getJson('/api/admin/social-posts/report?days=30')->assertOk();
        $r->assertJsonPath('totals.posts', 2)->assertJsonPath('totals.clicks', 1)->assertJsonPath('totals.visits', 3)->assertJsonPath('totals.orders', 1)->assertJsonPath('totals.revenue', '45.00');
        $r->assertJsonPath('videos.0.video_id', $video->id)->assertJsonPath('videos.0.product', 'Gold Hoops')->assertJsonPath('videos.0.carts', 1);
        $platforms = collect($r->json('platforms'))->keyBy('platform');
        $this->assertSame([3, 1, '45.00', 1], [$platforms['tiktok']['visits'], $platforms['tiktok']['orders'], $platforms['tiktok']['revenue'], $platforms['tiktok']['other_visits']]);
        $this->assertSame(0, $platforms['youtube']['visits']);
        $this->as($this->b)->getJson('/api/admin/social-posts/report')->assertOk()->assertJsonPath('totals.posts', 0)->assertJsonPath('totals.visits', 0);
    }

    public function test_stores_only_see_and_post_their_own(): void
    {
        $video = $this->video($this->a);
        $id = $this->schedule($video->id, [self::TIKTOK])->assertCreated()->json('data.0.id');
        $this->video($this->b);
        $this->as($this->b)->getJson('/api/admin/social-posts')->assertOk()->assertJsonCount(0, 'data');
        $this->as($this->b)->postJson("/api/admin/social-posts/{$id}/retry")->assertNotFound();
        $this->as($this->b)->deleteJson("/api/admin/social-posts/{$id}")->assertNotFound();
        $this->as($this->b)->postJson('/api/admin/social-posts', ['video_id' => $video->id, 'accounts' => [self::TIKTOK], 'caption' => 'x'])->assertNotFound();
    }
}
