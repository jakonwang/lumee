<?php

namespace Tests\Feature;

use App\Models\OperatorAction;
use App\Models\OperatorRun;
use App\Models\ProductImage;
use App\Models\SocialPost;
use App\Models\SocialVideo;
use App\Models\Store;
use App\Operator\OperatorSettings;
use App\Operator\Tools;
use App\Tenancy\CurrentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The AI store manager's social video tools: off by default, making and posting ask first, the report reads. */
class SocialOperatorTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'kmk_store-key-123';

    private array $a;

    private array $jobs = [];

    private array $posts = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.klipmill.url' => 'https://klipmill.test', 'services.klipmill.key' => null]);
        Storage::fake(config('lumee.media_disk'));
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
        Http::fake(function (Request $req) {
            $path = parse_url($req->url(), PHP_URL_PATH);

            return match (true) {
                $path === '/api/v1/me' => Http::response(['ok' => true, 'user' => ['account' => 'boss@example.com']]),
                $path === '/api/v1/files' => Http::response(['ok' => true, 'fileId' => 'f'.md5($req->body())]),
                str_starts_with($path, '/api/v1/ai/jobs/') => Http::response(['ok' => true, 'job' => ['id' => basename($path), 'status' => 'running']]),
                $path === '/api/v1/ai/jobs' => Http::response(['ok' => true, 'job' => ['id' => $this->jobs[] = 'job_'.(count($this->jobs) + 1), 'status' => 'queued']]),
                $path === '/api/v1/publish/accounts' => Http::response(['ok' => true, 'online' => true, 'accounts' => [['uid' => 'geelark:p1:tiktok', 'name' => 'Phone 1 · TikTok', 'platform' => 'tiktok']]]),
                $path === '/api/v1/publish/posts' && $req->method() === 'POST' => Http::response(['ok' => true, 'post' => ['id' => $this->posts[] = 't'.(count($this->posts) + 1), 'state' => 'scheduled']]),
                default => Http::response(['ok' => false, 'error' => 'not found'], 404),
            };
        });
    }

    private function as(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json']);
    }

    private function tools(bool $socialOn = true): Tools
    {
        $store = Store::find($this->a['store_id']);
        if ($socialOn) {
            OperatorSettings::save($store, ['areas' => ['social' => true]]);
        }
        app(CurrentStore::class)->set($store->fresh());

        return new Tools($store->fresh(), OperatorRun::create(['trigger' => 'manual', 'status' => 'running']), OperatorSettings::get($store->fresh()));
    }

    public function test_off_until_the_merchant_switches_it_on(): void
    {
        $this->assertFalse(OperatorSettings::get(Store::find($this->a['store_id']))['areas']['social']);
        $names = array_column($this->tools(false)->definitions(), 'name');
        $this->assertNotContains('make_social_video', $names);
        $this->assertNotContains('social_video_report', $names);
        $this->assertContains('make_social_video', array_column($this->tools()->definitions(), 'name'));
    }

    public function test_makes_and_posts_a_video_only_after_approval(): void
    {
        $this->as()->putJson('/api/admin/social-videos/settings', ['api_key' => self::KEY])->assertOk();
        $productId = $this->as()->postJson('/api/admin/products', ['title' => 'Gold Hoops', 'price' => 30, 'inventory' => 5, 'status' => 'active'])->assertCreated()->json('data.id');
        $other = $this->as()->postJson('/api/admin/products', ['title' => 'No Photo', 'price' => 30, 'inventory' => 5, 'status' => 'active'])->assertCreated()->json('data.id');
        $tools = $this->tools();
        ob_start();
        imagepng(imagecreatetruecolor(8, 8));
        Storage::disk(config('lumee.media_disk'))->put('p/h.png', ob_get_clean());
        ProductImage::create(['product_id' => $productId, 'disk' => config('lumee.media_disk'), 'path' => 'p/h.png', 'position' => 0]);
        DB::table('analytics_product_stats')->insert(['store_id' => $this->a['store_id'], 'product_id' => $productId, 'date' => now()->toDateString(), 'views' => 40, 'carts' => 3]);

        // The report offers products with photos, the most viewed first; the computer's accounts
        $r = $tools->call('social_video_report', []);
        $this->assertSame('ok', $r['status'], json_encode($r));
        $this->assertSame([$productId], array_column($r['candidates']->all(), 'product_id'));
        $this->assertSame(40, $r['candidates'][0]['views_30d']);
        $this->assertSame('geelark:p1:tiktok', $r['accounts'][0]['uid']);

        // Making a video asks first and costs nothing until approved
        $this->assertSame('error', $tools->call('make_social_video', ['product_id' => $other, 'reason' => '试试'])['status'], 'a product without photos is refused right away');
        $req = $tools->call('make_social_video', ['product_id' => $productId, 'shots' => 2, 'reason' => '浏览量高']);
        $this->assertSame('pending', $req['status'], json_encode($req));
        $action = OperatorAction::findOrFail($req['approval_id']);
        $this->assertSame(['product' => 'Gold Hoops', 'shots' => 2, 'seconds' => 10, 'cost' => '2 次 Klipmill 图生视频'], $action->input['preview']);
        $this->assertSame([], $this->jobs);
        $this->as()->postJson("/api/admin/operator/actions/{$action->id}/approve")->assertOk()->assertJsonPath('data.status', 'ok');
        $video = SocialVideo::withoutGlobalScopes()->sole();
        $this->assertSame([$productId, 'generating', 2], [$video->product_id, $video->status, count($video->shots)], (string) $video->error);
        $this->assertCount(2, $this->jobs, 'one generation per shot');
        $this->assertSame('blocked', $tools->call('make_social_video', ['product_id' => $productId, 'reason' => '再来'])['status'], 'one a day by default');

        // Posting a ready video asks first too; then it goes out, and not twice to the same account
        $video->update(['status' => 'ready', 'stage' => null, 'disk' => config('lumee.media_disk'), 'path' => 'social/v.mp4', 'caption' => 'Gold hoops.', 'hashtags' => ['hoops']]);
        Storage::disk(config('lumee.media_disk'))->put('social/v.mp4', 'mp4');
        $this->assertSame([$video->id], array_column($tools->call('social_video_report', [])['not_posted']->all(), 'video_id'));
        $this->assertSame('error', $tools->call('post_social_video', ['video_id' => $video->id, 'account_uids' => ['geelark:p9:tiktok'], 'reason' => 'x'])['status']);
        $req = $tools->call('post_social_video', ['video_id' => $video->id, 'account_uids' => ['geelark:p1:tiktok'], 'scheduled_at' => now()->addHours(5)->toIso8601String(), 'reason' => '晚上发']);
        $this->assertSame('pending', $req['status'], json_encode($req));
        $this->assertSame(['Phone 1 · TikTok'], OperatorAction::findOrFail($req['approval_id'])->input['preview']['accounts']);
        $this->assertSame(0, SocialPost::withoutGlobalScopes()->count());
        $this->as()->postJson("/api/admin/operator/actions/{$req['approval_id']}/approve")->assertOk()->assertJsonPath('data.status', 'ok');
        $post = SocialPost::withoutGlobalScopes()->sole();
        $this->assertSame(['submitted', "Gold hoops.\n\n#hoops"], [$post->status, $post->caption]);
        $again = $tools->call('post_social_video', ['video_id' => $video->id, 'account_uids' => ['geelark:p1:tiktok'], 'reason' => '再发']);
        $this->assertSame('error', $again['status']);
        $this->assertStringContainsString('已经发过', $again['error']);
    }
}
