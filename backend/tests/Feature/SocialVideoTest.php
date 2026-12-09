<?php

namespace Tests\Feature;

use App\Models\ProductImage;
use App\Models\SocialVideo;
use App\Models\Store;
use App\Tenancy\CurrentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Social videos: product photo → Klipmill image-to-video → kept in the store's media, with a fake Klipmill cloud. */
class SocialVideoTest extends TestCase
{
    use RefreshDatabase;

    private const KLIPMILL = 'https://klipmill.test';

    private const KEY = 'kmk_store-key-123';

    private const MP4 = "\x00\x00\x00\x18ftypmp42video";

    private array $a;

    private array $b;

    /** What Klipmill answers for GET /ai/jobs/{id} */
    private array $job = ['id' => 'job_1', 'status' => 'running'];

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

            return match (true) {
                $req->method() === 'GET' && $path === '/api/v1/me' => Http::response(['ok' => true, 'user' => ['account' => 'boss@example.com']]),
                $req->method() === 'PUT' && $path === '/api/v1/files' => Http::response(['ok' => true, 'fileId' => str_repeat('a', 64), 'size' => strlen($req->body()), 'mime' => $req->header('Content-Type')[0]]),
                $req->method() === 'POST' && $path === '/api/v1/ai/jobs' => Http::response(['ok' => true, 'job' => ['id' => 'job_1', 'kind' => 'video', 'status' => 'queued']]),
                $req->method() === 'GET' && $path === '/api/v1/ai/jobs/job_1' => Http::response(['ok' => true, 'job' => $this->job]),
                $req->method() === 'GET' && $path === '/api/v1/files/'.str_repeat('b', 64) => Http::response(self::MP4, 200, ['Content-Type' => 'video/mp4']),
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

    /** A product of store A with one real PNG photo */
    private function product(): array
    {
        $id = $this->as($this->a)->postJson('/api/admin/products', ['title' => 'Gold Hoops', 'price' => 30, 'inventory' => 5, 'status' => 'active'])->assertCreated()->json('data.id');
        $img = imagecreatetruecolor(8, 8);
        ob_start();
        imagepng($img);
        Storage::disk(config('lumee.media_disk'))->put('p/hoops.png', ob_get_clean());
        app(CurrentStore::class)->set(Store::find($this->a['store_id']));
        $imageId = ProductImage::create(['product_id' => $id, 'disk' => config('lumee.media_disk'), 'path' => 'p/hoops.png', 'position' => 0])->id;

        return [$id, $imageId];
    }

    private function make(int $productId, int $imageId, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->as($this->a)->postJson('/api/admin/social-videos', ['product_id' => $productId, 'image_id' => $imageId, 'aspect_ratio' => '9:16', 'duration_sec' => 5] + $extra);
    }

    public function test_needs_a_klipmill_key_and_checks_it_before_saving(): void
    {
        [$pid, $iid] = $this->product();
        $this->make($pid, $iid)->assertUnprocessable()->assertJsonValidationErrors('image_id');
        $this->as($this->a)->getJson('/api/admin/social-videos')->assertOk()->assertJsonPath('klipmill.connected', false);

        $this->as($this->a)->putJson('/api/admin/social-videos/settings', ['api_key' => 'sk-wrong'])->assertJsonValidationErrors('api_key');
        $this->as($this->a)->putJson('/api/admin/social-videos/settings', ['api_key' => 'kmk_bad'])->assertJsonValidationErrors('api_key');
        $this->as($this->a)->putJson('/api/admin/social-videos/settings', ['api_key' => self::KEY])->assertOk()
            ->assertJsonPath('klipmill.connected', true)->assertJsonPath('klipmill.own_key', true)->assertJsonPath('account', 'boss@example.com');
        $settings = Store::find($this->a['store_id'])->settings['klipmill'];
        $this->assertNotSame(self::KEY, $settings['api_key'], 'stored encrypted');
        // The key is never sent back whole
        $this->assertStringNotContainsString(self::KEY, $this->as($this->a)->getJson('/api/admin/social-videos')->getContent());

        $this->as($this->a)->putJson('/api/admin/social-videos/settings', ['api_key' => ''])->assertOk()->assertJsonPath('klipmill.connected', false);
    }

    public function test_photo_becomes_a_video_kept_in_the_store_media(): void
    {
        [$pid, $iid] = $this->product();
        $this->as($this->a)->putJson('/api/admin/social-videos/settings', ['api_key' => self::KEY])->assertOk();

        $prompt = $this->as($this->a)->getJson('/api/admin/social-videos/products?q=Hoops')->assertOk()->json('data.0.prompt');
        $this->assertStringContainsString('Gold Hoops', $prompt);
        $this->assertDoesNotMatchRegularExpression('/\p{Han}/u', $prompt, 'shoppers see the video: English prompt');

        // Queue is sync in tests: the photo is uploaded and the task started right away
        $id = $this->make($pid, $iid)->assertCreated()->json('data.id');
        $video = SocialVideo::withoutGlobalScopes()->find($id);
        $this->assertSame('generating', $video->status);
        $this->assertSame('job_1', $video->klipmill_job_id);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/api/v1/files') && $r->header('Content-Type')[0] === 'image/png');
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/api/v1/ai/jobs')
            && $r['kind'] === 'video' && $r['imageFileIds'] === [str_repeat('a', 64)] && $r['aspectRatio'] === '9:16' && $r['durationSec'] === 5 && $r['prompt'] === $prompt);

        // Still running: nothing changes
        $this->travel(1)->minutes();
        $this->artisan('lumee:social-videos')->assertSuccessful();
        $this->assertSame('generating', $video->fresh()->status);

        // Done: the video is copied into the store's media
        $this->job = ['id' => 'job_1', 'status' => 'succeeded', 'outputFileId' => str_repeat('b', 64), 'outputMime' => 'video/mp4'];
        $this->artisan('lumee:social-videos')->assertSuccessful();
        $video->refresh();
        $this->assertSame('ready', $video->status);
        $this->assertStringStartsWith("stores/{$this->a['store_id']}/social/", $video->path);
        $this->assertSame(self::MP4, Storage::disk($video->disk)->get($video->path));
        $this->as($this->a)->getJson('/api/admin/social-videos')->assertOk()
            ->assertJsonPath('data.0.status', 'ready')->assertJsonPath('data.0.product.title', 'Gold Hoops')->assertJsonPath('counts.ready', 1);

        // Deleting it removes the file
        $this->as($this->a)->deleteJson("/api/admin/social-videos/{$id}")->assertOk();
        $this->assertFalse(Storage::disk($video->disk)->exists($video->path));
    }

    public function test_a_failed_task_shows_the_reason_and_can_be_retried(): void
    {
        [$pid, $iid] = $this->product();
        $this->as($this->a)->putJson('/api/admin/social-videos/settings', ['api_key' => self::KEY])->assertOk();
        $id = $this->make($pid, $iid, ['prompt' => 'Slow orbit, warm light'])->assertCreated()->json('data.id');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/v1/ai/jobs') && $r['prompt'] === 'Slow orbit, warm light');

        $this->job = ['id' => 'job_1', 'status' => 'failed', 'error' => '点数不足'];
        $this->travel(1)->minutes();
        $this->artisan('lumee:social-videos')->assertSuccessful();
        $this->as($this->a)->getJson('/api/admin/social-videos')->assertJsonPath('data.0.status', 'failed')->assertJsonPath('data.0.error', 'Klipmill: 点数不足');

        $this->job = ['id' => 'job_1', 'status' => 'running'];
        $this->as($this->a)->postJson("/api/admin/social-videos/{$id}/retry")->assertOk()->assertJsonPath('data.status', 'generating');
        // A video that is not failed can't be retried
        $this->as($this->a)->postJson("/api/admin/social-videos/{$id}/retry")->assertUnprocessable();
    }

    public function test_a_task_klipmill_never_finishes_is_given_up(): void
    {
        [$pid, $iid] = $this->product();
        $this->as($this->a)->putJson('/api/admin/social-videos/settings', ['api_key' => self::KEY])->assertOk();
        $id = $this->make($pid, $iid)->assertCreated()->json('data.id');
        $this->travel(91)->minutes();
        $this->artisan('lumee:social-videos')->assertSuccessful();
        $this->assertSame('failed', SocialVideo::withoutGlobalScopes()->find($id)->status);
    }

    public function test_the_platform_key_is_only_for_the_platform_admins_store(): void
    {
        config(['services.klipmill.key' => 'kmk_platform-key']);
        [$pid, $iid] = $this->product();
        $this->as($this->a)->getJson('/api/admin/social-videos')->assertJsonPath('klipmill.connected', false);
        $this->make($pid, $iid)->assertUnprocessable();

        \App\Models\User::where('email', 'a@example.com')->update(['is_platform_admin' => true]);
        $this->as($this->a)->getJson('/api/admin/social-videos')->assertJsonPath('klipmill.connected', true)->assertJsonPath('klipmill.platform', true);
        $this->make($pid, $iid)->assertCreated()->assertJsonPath('data.status', 'generating');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/v1/ai/jobs') && $r->header('Authorization')[0] === 'Bearer kmk_platform-key');

        // Shop B (not the platform admin's) still can't use it
        $this->as($this->b)->getJson('/api/admin/social-videos')->assertJsonPath('klipmill.connected', false);
    }

    public function test_stores_only_see_their_own_videos_and_photos(): void
    {
        [$pid, $iid] = $this->product();
        $this->as($this->a)->putJson('/api/admin/social-videos/settings', ['api_key' => self::KEY])->assertOk();
        $id = $this->make($pid, $iid)->assertCreated()->json('data.id');
        $this->as($this->b)->putJson('/api/admin/social-videos/settings', ['api_key' => self::KEY])->assertOk();

        $this->as($this->b)->getJson('/api/admin/social-videos')->assertOk()->assertJsonCount(0, 'data');
        $this->as($this->b)->deleteJson("/api/admin/social-videos/{$id}")->assertNotFound();
        $this->as($this->b)->postJson("/api/admin/social-videos/{$id}/retry")->assertNotFound();
        $this->as($this->b)->postJson('/api/admin/social-videos', ['product_id' => $pid, 'image_id' => $iid, 'aspect_ratio' => '9:16', 'duration_sec' => 5])->assertNotFound();
        $this->as($this->b)->getJson('/api/admin/social-videos/products')->assertOk()->assertJsonCount(0, 'data');
    }
}
