<?php

namespace Tests\Feature;

use App\Models\ProductImage;
use App\Models\StoreMedia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Theme editor media library: GET /theme/media, POST /theme/media/import, PATCH /theme/media/{id}. */
class ThemeMediaLibraryTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lumee.media_disk'));
        $this->a = $this->register('a@example.com', 'Shop A');
    }

    private function register(string $email, string $store): array
    {
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => $email, 'password' => 'secret-pass', 'store_name' => $store])->assertCreated();

        return ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
    }

    private function as(?array $m = null): static
    {
        $m ??= $this->a;
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$m['token'], 'X-Store-Id' => (string) $m['store_id'], 'Accept' => 'application/json']);
    }

    private function media(array $m, string $path, array $attrs = []): StoreMedia
    {
        return StoreMedia::withoutGlobalScope('store')->forceCreate(['store_id' => $m['store_id'], 'disk' => config('lumee.media_disk'), 'path' => $path, 'width' => 10, 'height' => 10, 'size' => 100] + $attrs);
    }

    private function productImage(array $m, string $title, array $attrs = []): ProductImage
    {
        $pid = $this->as($m)->postJson('/api/admin/products', ['title' => $title, 'handle' => str($title)->slug(), 'price' => 10, 'inventory' => 1, 'status' => 'active'])->assertCreated()->json('id')
            ?? $this->as($m)->getJson('/api/admin/products')->json('data.0.id');

        return ProductImage::withoutGlobalScope('store')->forceCreate(['store_id' => $m['store_id'], 'product_id' => $pid, 'disk' => config('lumee.media_disk'), 'position' => 0] + $attrs);
    }

    public function test_lists_uploads_and_product_photos_of_the_store_only(): void
    {
        $this->getJson('/api/admin/theme/media')->assertUnauthorized();
        $b = $this->register('b@example.com', 'Shop B');
        $one = $this->media($this->a, 'stores/a/theme/one.jpg', ['alt' => 'Gold ring']);
        $this->media($this->a, 'stores/a/theme/two.jpg');
        $this->media($b, 'stores/b/theme/other.jpg');

        $list = $this->as()->getJson('/api/admin/theme/media')->assertOk();
        $this->assertCount(2, $list->json('data'));
        $this->assertSame(['id', 'url', 'width', 'height', 'alt', 'focal_x', 'focal_y', 'focal_mobile_x', 'focal_mobile_y', 'created_at'], array_keys($list->json('data.1')));
        $this->assertSame([$one->id], array_column($this->as()->getJson('/api/admin/theme/media?q=gold')->json('data'), 'id'));
        $this->assertSame(50, $list->json('data.1.focal_x'));
        $this->assertNull($list->json('data.1.focal_mobile_x'));
        $this->assertSame(1, $list->json('meta.current_page'));

        $this->productImage($this->a, 'Pearl Drop', ['path' => 'stores/a/p.jpg', 'alt' => 'Pearl']);
        $this->productImage($this->a, 'Clip', ['path' => 'stores/a/clip.mp4', 'media_type' => 'video']);
        $this->productImage($b, 'B Ring', ['path' => 'stores/b/p.jpg']);
        $products = $this->as()->getJson('/api/admin/theme/media?source=products')->assertOk()->json('data');
        $this->assertCount(1, $products);   // stills of this store only
        $this->assertSame('Pearl Drop', $products[0]['product_title']);
        $this->assertSame('Pearl', $products[0]['alt']);
        $this->as()->getJson('/api/admin/theme/media?source=other')->assertStatus(422);
    }

    public function test_import_copies_a_product_photo_into_the_theme_images(): void
    {
        Storage::disk(config('lumee.media_disk'))->put('stores/a/p.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));
        $img = $this->productImage($this->a, 'Pearl Drop', ['path' => 'stores/a/p.png', 'alt' => 'Pearl drop earring']);

        $res = $this->as()->postJson('/api/admin/theme/media/import', ['product_image_id' => $img->id])->assertCreated();
        $this->assertSame('Pearl drop earring', $res->json('data.alt'));
        $this->assertSame(1, $res->json('data.width'));
        $media = StoreMedia::withoutGlobalScope('store')->findOrFail($res->json('data.id'));
        $this->assertSame($this->a['store_id'], $media->store_id);
        $this->assertMatchesRegularExpression('#^stores/'.$this->a['store_id'].'/theme/[0-9a-f-]{36}\.png$#', $media->path);
        Storage::disk(config('lumee.media_disk'))->assertExists($media->path);

        // A video, a missing file, another store's photo
        $video = $this->productImage($this->a, 'Clip', ['path' => 'stores/a/v.mp4', 'media_type' => 'video']);
        $this->as()->postJson('/api/admin/theme/media/import', ['product_image_id' => $video->id])->assertStatus(422)->assertJsonValidationErrors('product_image_id');
        $gone = $this->productImage($this->a, 'Gone', ['path' => 'stores/a/missing.png']);
        $this->as()->postJson('/api/admin/theme/media/import', ['product_image_id' => $gone->id])->assertStatus(422);
        $b = $this->register('b@example.com', 'Shop B');
        $this->as($b)->postJson('/api/admin/theme/media/import', ['product_image_id' => $img->id])->assertNotFound();
        $this->as()->postJson('/api/admin/theme/media/import', [])->assertStatus(422);
    }

    public function test_alt_text_and_focal_points(): void
    {
        $m = $this->media($this->a, 'stores/a/theme/one.jpg');

        $res = $this->as()->patchJson("/api/admin/theme/media/{$m->id}", ['alt' => "  Ring\u{200B} on silk ", 'focal_x' => 30, 'focal_y' => 70, 'focal_mobile_x' => 20, 'focal_mobile_y' => 40])->assertOk();
        $this->assertSame('Ring on silk', $res->json('data.alt'));
        $this->assertSame([30, 70, 20, 40], [$res->json('data.focal_x'), $res->json('data.focal_y'), $res->json('data.focal_mobile_x'), $res->json('data.focal_mobile_y')]);

        // Clearing one phone coordinate clears both
        $res = $this->as()->patchJson("/api/admin/theme/media/{$m->id}", ['focal_mobile_x' => null])->assertOk();
        $this->assertNull($res->json('data.focal_mobile_x'));
        $this->assertNull($res->json('data.focal_mobile_y'));
        $this->assertSame(30, $res->json('data.focal_x'));

        $this->as()->patchJson("/api/admin/theme/media/{$m->id}", ['focal_x' => 101])->assertStatus(422)->assertJsonValidationErrors('focal_x');
        $this->as()->patchJson("/api/admin/theme/media/{$m->id}", ['focal_y' => -1])->assertStatus(422);
        $this->as()->patchJson("/api/admin/theme/media/{$m->id}", ['alt' => str_repeat('a', 256)])->assertStatus(422);
        $this->as()->patchJson("/api/admin/theme/media/{$m->id}", ['alt' => ''])->assertOk()->assertJsonPath('data.alt', '');

        $b = $this->register('b@example.com', 'Shop B');
        $this->as($b)->patchJson("/api/admin/theme/media/{$m->id}", ['alt' => 'x'])->assertNotFound();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->patchJson("/api/admin/theme/media/{$m->id}", ['alt' => 'x'])->assertUnauthorized();
    }
}
