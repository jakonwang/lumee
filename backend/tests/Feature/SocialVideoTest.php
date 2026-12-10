<?php

namespace Tests\Feature;

use App\LeadFinder\LeadAi;
use App\Models\ProductImage;
use App\Models\SocialVideo;
use App\Models\Store;
use App\Social\KlipmillSettings;
use App\Tenancy\CurrentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Social videos: a script of shots → Klipmill image-to-video per shot → stitched → captions burned in → kept in the
 * store's media. Klipmill is faked with a small in-memory job table.
 */
class SocialVideoTest extends TestCase
{
    use RefreshDatabase;

    private const KLIPMILL = 'https://klipmill.test';

    private const KEY = 'kmk_store-key-123';

    private const MP4 = "\x00\x00\x00\x18ftypmp42video";

    private array $a;

    private array $b;

    /** Klipmill's jobs: id => [kind, status, outputFileId, error, body] */
    private array $jobs = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.klipmill.url' => self::KLIPMILL, 'services.klipmill.key' => null]);
        Storage::fake(config('lumee.media_disk'));
        $this->a = $this->register('a@example.com', 'Shop A');
        $this->b = $this->register('b@example.com', 'Shop B');
        Http::fake(function (Request $req) {
            $path = parse_url($req->url(), PHP_URL_PATH);
            $auth = $req->header('Authorization')[0] ?? '';
            if (! in_array($auth, ['Bearer '.self::KEY, 'Bearer kmk_platform-key'], true)) {
                return Http::response(['ok' => false, 'code' => 'UNAUTHORIZED', 'error' => 'API Key 无效或已删除'], 401);
            }
            if ($req->method() === 'POST' && $path === '/api/v1/ai/jobs') {
                $id = 'job_'.(count($this->jobs) + 1);
                $this->jobs[$id] = ['kind' => $req['kind'], 'status' => 'running', 'outputFileId' => null, 'error' => null, 'body' => $req->data()];

                return Http::response(['ok' => true, 'job' => ['id' => $id, 'kind' => $req['kind'], 'status' => 'queued']]);
            }
            if ($req->method() === 'GET' && preg_match('#^/api/v1/ai/jobs/(job_\d+)$#', $path, $m) && isset($this->jobs[$m[1]])) {
                $j = $this->jobs[$m[1]];

                return Http::response(['ok' => true, 'job' => array_filter(['id' => $m[1], 'kind' => $j['kind'], 'status' => $j['status'], 'outputFileId' => $j['outputFileId'], 'error' => $j['error']])]);
            }
            if ($req->method() === 'GET' && preg_match('#^/api/v1/files/(out_job_\d+)$#', $path, $m)) {
                return Http::response(self::MP4.$m[1], 200, ['Content-Type' => 'video/mp4']);
            }

            return match (true) {
                $req->method() === 'GET' && $path === '/api/v1/me' => Http::response(['ok' => true, 'user' => ['account' => 'boss@example.com']]),
                $req->method() === 'PUT' && $path === '/api/v1/files' => Http::response(['ok' => true, 'fileId' => 'img_'.md5($req->body()), 'size' => strlen($req->body()), 'mime' => $req->header('Content-Type')[0]]),
                default => Http::response(['ok' => false, 'code' => 'NOT_FOUND', 'error' => '接口不存在'], 404),
            };
        });
    }

    private function register(string $email, string $name): array
    {
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => $email, 'password' => 'secret-pass', 'store_name' => $name])->assertCreated();

        return ['token' => $res['token'], 'store_id' => $res['stores'][0]['id'], 'email' => $email];
    }

    private function as(array $who): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$who['token'], 'X-Store-Id' => (string) $who['store_id'], 'Accept' => 'application/json']);
    }

    /** A product of store A with real PNG photos; returns [product id, image ids] */
    private function product(int $photos = 2): array
    {
        $id = $this->as($this->a)->postJson('/api/admin/products', ['title' => 'Gold Hoops', 'price' => 30, 'inventory' => 5, 'status' => 'active', 'tags' => ['earrings', 'gold']])->assertCreated()->json('data.id');
        app(CurrentStore::class)->set(Store::find($this->a['store_id']));
        $ids = [];
        for ($i = 0; $i < $photos; $i++) {
            $img = imagecreatetruecolor(8 + $i, 8);
            ob_start();
            imagepng($img);
            Storage::disk(config('lumee.media_disk'))->put("p/hoops{$i}.png", ob_get_clean());
            $ids[] = ProductImage::create(['product_id' => $id, 'disk' => config('lumee.media_disk'), 'path' => "p/hoops{$i}.png", 'position' => $i])->id;
        }

        return [$id, $ids];
    }

    private function connect(array $who): void
    {
        $this->as($who)->putJson('/api/admin/social-videos/settings', ['api_key' => self::KEY])->assertOk();
    }

    private function make(int $productId, array $shots, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->as($this->a)->postJson('/api/admin/social-videos', ['product_id' => $productId, 'aspect_ratio' => '9:16', 'shots' => $shots] + $extra);
    }

    /** Klipmill finishes every running job of a kind (or fails one) */
    private function finish(string $kind, ?string $failId = null, string $error = '点数不足'): void
    {
        foreach ($this->jobs as $id => $j) {
            if ($j['kind'] === $kind && $j['status'] === 'running') {
                $this->jobs[$id] = $id === $failId ? ['status' => 'failed', 'error' => $error] + $j : ['status' => 'succeeded', 'outputFileId' => "out_{$id}"] + $j;
            }
        }
    }

    private function tick(): void
    {
        $this->travel(1)->minutes();
        $this->artisan('lumee:social-videos')->assertSuccessful();
    }

    private function jobsOf(string $kind): array
    {
        return array_filter($this->jobs, fn ($j) => $j['kind'] === $kind);
    }

    public function test_needs_a_klipmill_key_and_checks_it_before_saving(): void
    {
        [$pid, $iids] = $this->product();
        $this->make($pid, [['image_id' => $iids[0], 'duration' => 5]])->assertUnprocessable()->assertJsonValidationErrors('shots');
        $this->as($this->a)->getJson('/api/admin/social-videos')->assertOk()->assertJsonPath('klipmill.connected', false);

        $this->as($this->a)->putJson('/api/admin/social-videos/settings', ['api_key' => 'sk-wrong'])->assertJsonValidationErrors('api_key');
        $this->as($this->a)->putJson('/api/admin/social-videos/settings', ['api_key' => 'kmk_bad'])->assertJsonValidationErrors('api_key');
        $this->as($this->a)->putJson('/api/admin/social-videos/settings', ['api_key' => self::KEY])->assertOk()
            ->assertJsonPath('klipmill.connected', true)->assertJsonPath('klipmill.own_key', true)->assertJsonPath('account', 'boss@example.com');
        $this->assertNotSame(self::KEY, Store::find($this->a['store_id'])->settings['klipmill']['api_key'], 'stored encrypted');
        $this->assertStringNotContainsString(self::KEY, $this->as($this->a)->getJson('/api/admin/social-videos')->getContent());

        $this->as($this->a)->putJson('/api/admin/social-videos/settings', ['api_key' => ''])->assertOk()->assertJsonPath('klipmill.connected', false);
    }

    public function test_klipmill_is_reached_on_its_own_site_unless_overridden(): void
    {
        $this->assertSame('https://www.klipmill.com', (require base_path('config/services.php'))['klipmill']['url'] ?? null,
            'without KLIPMILL_URL the key is checked against Klipmill itself, not a local dev port');
    }

    public function test_a_klipmill_connection_failure_says_what_went_wrong(): void
    {
        config(['services.klipmill.url' => 'http://127.0.0.1:18300']);
        $cases = [
            'cURL error 7: Failed to connect to 127.0.0.1 port 18300 after 0 ms: Connection refused' => '127.0.0.1:18300 拒绝连接',
            'cURL error 6: Could not resolve host: klipmill.invalid' => '找不到 Klipmill 服务地址 127.0.0.1:18300',
            'cURL error 28: Operation timed out after 15001 milliseconds' => '连接 Klipmill 超时',
            'cURL error 35: OpenSSL SSL_connect: SSL_ERROR_SYSCALL' => '建立安全连接失败',
            'cURL error 56: Recv failure' => 'Klipmill 暂时连不上，请稍后再试',
        ];
        foreach ($cases as $raw => $shown) {
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException($raw));
            $res = $this->as($this->a)->putJson('/api/admin/social-videos/settings', ['api_key' => self::KEY])->assertJsonValidationErrors('api_key');
            $this->assertStringContainsString($shown, $res->json('errors.api_key.0'), $raw);
        }
        $this->assertFalse(KlipmillSettings::status(Store::find($this->a['store_id']))['connected'], 'an unchecked key is not saved');
    }

    public function test_a_script_becomes_one_stitched_captioned_video(): void
    {
        [$pid, $iids] = $this->product();
        $this->connect($this->a);
        $id = $this->make($pid, [
            ['image_id' => $iids[0], 'prompt' => 'Slow push-in', 'line' => 'Meet your everyday hoops', 'duration' => 5],
            ['image_id' => $iids[1], 'prompt' => 'Gentle orbit', 'line' => '', 'duration' => 8],
            ['image_id' => $iids[0], 'prompt' => 'Pull back', 'line' => 'Shop the link in bio', 'duration' => 5],
        ], ['caption' => 'Gold hoops for every day.', 'hashtags' => ['#Gold Hoops', 'earrings', 'earrings'], 'captions_on' => true])->assertCreated()->json('data.id');

        // Queue is sync in tests: each photo uploaded once, one image-to-video task per shot
        $video = SocialVideo::withoutGlobalScopes()->find($id);
        $this->assertSame(['generating', 'shots'], [$video->status, $video->stage]);
        $this->assertSame(18, $video->duration_sec);
        $this->assertSame(['goldhoops', 'earrings'], $video->hashtags);
        $this->assertCount(2, Http::recorded(fn (Request $r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/api/v1/files')));
        $shots = array_values($this->jobsOf('video'));
        $this->assertCount(3, $shots);
        $this->assertSame([5, 8, 5], array_map(fn ($j) => $j['body']['durationSec'], $shots));
        $this->assertSame('Slow push-in', $shots[0]['body']['prompt']);
        $this->assertSame($shots[0]['body']['imageFileIds'], $shots[2]['body']['imageFileIds'], 'same photo, same upload');

        // Shots still running: nothing moves
        $this->tick();
        $this->assertSame('shots', $video->fresh()->stage);
        $this->as($this->a)->getJson('/api/admin/social-videos')->assertJsonPath('data.0.shots.0.done', false);

        // All shots done → stitched in order, each kept to its length
        $this->finish('video');
        $this->tick();
        $this->assertSame('compose', $video->fresh()->stage);
        $compose = array_values($this->jobsOf('compose'))[0]['body'];
        $this->assertSame([['fileId' => 'out_job_1', 'durationSec' => 5], ['fileId' => 'out_job_2', 'durationSec' => 8], ['fileId' => 'out_job_3', 'durationSec' => 5]], $compose['clips']);
        $this->assertSame('9:16', $compose['aspectRatio']);

        // Stitched → each line burned in while its shot plays; the empty line is skipped
        $this->finish('compose');
        $this->tick();
        $this->assertSame('captions', $video->fresh()->stage);
        $wm = array_values($this->jobsOf('watermark'))[0]['body'];
        $this->assertSame('out_job_4', $wm['videoFileId']);
        $this->assertSame([['text' => 'Meet your everyday hoops', 'startSec' => 0.15, 'endSec' => 4.85], ['text' => 'Shop the link in bio', 'startSec' => 13.15, 'endSec' => 17.85]], $wm['options']['captions']);

        // Captioned → copied into the store's media
        $this->finish('watermark');
        $this->tick();
        $video->refresh();
        $this->assertSame(['ready', null], [$video->status, $video->stage]);
        $this->assertSame(self::MP4.'out_job_5', Storage::disk($video->disk)->get($video->path));
        $this->as($this->a)->getJson('/api/admin/social-videos')->assertOk()
            ->assertJsonPath('data.0.status', 'ready')->assertJsonPath('data.0.caption', 'Gold hoops for every day.')
            ->assertJsonPath('data.0.shots.2.done', true)->assertJsonPath('counts.ready', 1);

        // The post caption and hashtags can still be edited
        $this->as($this->a)->patchJson("/api/admin/social-videos/{$id}", ['caption' => 'New caption', 'hashtags' => ['#Hoops']])->assertOk()
            ->assertJsonPath('data.caption', 'New caption')->assertJsonPath('data.hashtags', ['hoops']);

        $this->as($this->a)->deleteJson("/api/admin/social-videos/{$id}")->assertOk();
        $this->assertFalse(Storage::disk($video->disk)->exists($video->path));
    }

    public function test_one_shot_without_a_line_skips_stitching_and_captions(): void
    {
        [$pid, $iids] = $this->product(1);
        $this->connect($this->a);
        $id = $this->make($pid, [['image_id' => $iids[0], 'line' => '', 'duration' => 5]])->assertCreated()->json('data.id');
        $this->assertStringContainsString('Gold Hoops', array_values($this->jobsOf('video'))[0]['body']['prompt'], 'default prompt');
        $this->finish('video');
        $this->tick();
        $this->assertSame('ready', SocialVideo::withoutGlobalScopes()->find($id)->status);
        $this->assertCount(1, $this->jobs, 'no compose, no captions');
    }

    public function test_a_failed_shot_shows_the_reason_and_retry_only_redoes_that_shot(): void
    {
        [$pid, $iids] = $this->product();
        $this->connect($this->a);
        $id = $this->make($pid, [['image_id' => $iids[0], 'line' => 'One', 'duration' => 5], ['image_id' => $iids[1], 'line' => 'Two', 'duration' => 5]])->assertCreated()->json('data.id');
        $this->finish('video', 'job_2');
        $this->tick();
        $this->as($this->a)->getJson('/api/admin/social-videos')->assertJsonPath('data.0.status', 'failed')
            ->assertJsonPath('data.0.error', '镜头 2 生成失败：点数不足')->assertJsonPath('data.0.shots.0.done', true)->assertJsonPath('data.0.shots.1.error', '点数不足');

        $this->as($this->a)->postJson("/api/admin/social-videos/{$id}/retry")->assertOk()->assertJsonPath('data.status', 'generating');
        $this->assertCount(3, $this->jobsOf('video'), 'only the failed shot is generated again');
        $this->assertSame('out_job_1', SocialVideo::withoutGlobalScopes()->find($id)->shots[0]['file_id']);
        $this->as($this->a)->postJson("/api/admin/social-videos/{$id}/retry")->assertUnprocessable();

        // A failed stitch is retried without generating any shot again
        $this->finish('video');
        $this->tick();
        $this->finish('compose', 'job_4', 'ffmpeg exploded');
        $this->tick();
        $this->assertStringContainsString('ffmpeg exploded', SocialVideo::withoutGlobalScopes()->find($id)->error);
        $this->as($this->a)->postJson("/api/admin/social-videos/{$id}/retry")->assertOk();
        $this->assertCount(3, $this->jobsOf('video'));
        $this->assertCount(2, $this->jobsOf('compose'));
    }

    public function test_a_step_klipmill_never_finishes_is_given_up(): void
    {
        [$pid, $iids] = $this->product(1);
        $this->connect($this->a);
        $id = $this->make($pid, [['image_id' => $iids[0], 'duration' => 5]])->assertCreated()->json('data.id');
        $this->travel(91)->minutes();
        $this->artisan('lumee:social-videos')->assertSuccessful();
        $this->assertSame('failed', SocialVideo::withoutGlobalScopes()->find($id)->status);
    }

    public function test_script_draft_from_a_template_without_ai(): void
    {
        [$pid, $iids] = $this->product();
        $d = $this->as($this->a)->postJson('/api/admin/social-videos/plan', ['product_id' => $pid, 'shots' => 3])->assertOk()->json('data');
        $this->assertFalse($d['ai']);
        $this->assertSame([$iids[0], $iids[1], $iids[0]], array_column($d['shots'], 'image_id'));
        $this->assertSame(['Gold Hoops', 'See every detail up close', 'Shop the link in bio'], array_column($d['shots'], 'line'));
        $this->assertContains('earrings', $d['hashtags']);
        $this->assertDoesNotMatchRegularExpression('/\p{sc=Han}/u', json_encode($d), 'shoppers see it: English');
    }

    public function test_script_draft_from_ai_uses_the_photos_and_keeps_the_product_unchanged(): void
    {
        [$pid, $iids] = $this->product();
        config(['services.anthropic.key' => 'test-key']);
        $this->mock(LeadAi::class, function ($m) {
            $m->shouldReceive('json')->once()->withArgs(fn ($store, $prompt, $schema, $effort, $max, $images) => count($images) === 2 && str_contains($prompt, '3-shot'))
                ->andReturn(['shots' => [['image' => 2, 'prompt' => 'Macro glide over the clasp.', 'line' => 'Stop scrolling'], ['image' => 9, 'prompt' => '', 'line' => str_repeat('x', 80)], ['image' => 1, 'prompt' => 'Pull back', 'line' => 'Shop now']],
                    'caption' => 'Your new everyday hoops.', 'hashtags' => ['#Hoops', 'gold jewelry']]);
        });
        $d = $this->as($this->a)->postJson('/api/admin/social-videos/plan', ['product_id' => $pid, 'shots' => 3])->assertOk()->json('data');
        $this->assertTrue($d['ai']);
        $this->assertSame([$iids[1], $iids[1], $iids[0]], array_column($d['shots'], 'image_id'), 'image numbers clamped to the photos');
        $this->assertStringContainsString('Macro glide over the clasp', $d['shots'][0]['prompt']);
        $this->assertStringContainsString('Keep the product exactly as in the photo', $d['shots'][0]['prompt']);
        $this->assertSame(60, mb_strlen($d['shots'][1]['line']));
        $this->assertSame(['hoops', 'goldjewelry'], $d['hashtags']);
    }

    public function test_the_platform_key_is_only_for_the_platform_admins_store(): void
    {
        config(['services.klipmill.key' => 'kmk_platform-key']);
        [$pid, $iids] = $this->product(1);
        $this->as($this->a)->getJson('/api/admin/social-videos')->assertJsonPath('klipmill.connected', false);
        $this->make($pid, [['image_id' => $iids[0], 'duration' => 5]])->assertUnprocessable();

        \App\Models\User::where('email', 'a@example.com')->update(['is_platform_admin' => true]);
        $this->as($this->a)->getJson('/api/admin/social-videos')->assertJsonPath('klipmill.connected', true)->assertJsonPath('klipmill.platform', true);
        $this->make($pid, [['image_id' => $iids[0], 'duration' => 5]])->assertCreated()->assertJsonPath('data.status', 'generating');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/v1/ai/jobs') && $r->header('Authorization')[0] === 'Bearer kmk_platform-key');
        $this->as($this->b)->getJson('/api/admin/social-videos')->assertJsonPath('klipmill.connected', false);
    }

    public function test_stores_only_see_their_own_videos_and_photos(): void
    {
        [$pid, $iids] = $this->product(1);
        $this->connect($this->a);
        $id = $this->make($pid, [['image_id' => $iids[0], 'duration' => 5]])->assertCreated()->json('data.id');
        $this->connect($this->b);

        $this->as($this->b)->getJson('/api/admin/social-videos')->assertOk()->assertJsonCount(0, 'data');
        $this->as($this->b)->deleteJson("/api/admin/social-videos/{$id}")->assertNotFound();
        $this->as($this->b)->patchJson("/api/admin/social-videos/{$id}", ['caption' => 'x'])->assertNotFound();
        $this->as($this->b)->postJson("/api/admin/social-videos/{$id}/retry")->assertNotFound();
        $this->as($this->b)->postJson('/api/admin/social-videos', ['product_id' => $pid, 'aspect_ratio' => '9:16', 'shots' => [['image_id' => $iids[0], 'duration' => 5]]])->assertNotFound();
        $this->as($this->b)->postJson('/api/admin/social-videos/plan', ['product_id' => $pid, 'shots' => 2])->assertNotFound();
        $this->as($this->b)->getJson('/api/admin/social-videos/products')->assertOk()->assertJsonCount(0, 'data');
    }
}
