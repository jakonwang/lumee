<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\StoreTheme;
use App\Themes\ThemeService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** Phase 1 integration: Maison and its presets, the new blocks with and without pictures, editor placeholders, older saved designs. */
class ThemeIntegrationTest extends TestCase
{
    use RefreshDatabase;
    private const HOST = 'http://shop-a.lumee.localhost';
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        config(['lumee.storefront_scheme' => 'http', 'lumee.storefront_port' => null]);
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
    }
    private function as(): static { $this->app['auth']->forgetGuards(); return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json']); }
    private function front(): static { $this->flushHeaders(); $this->app['auth']->forgetGuards(); $this->withoutMiddleware(ValidateCsrfToken::class); return $this; }
    private function media(): int { return $this->as()->post('/api/admin/uploads/media', ['file' => UploadedFile::fake()->image('m.jpg', 1200, 900)])->assertCreated()->json('data.id'); }
    private function img(): int { return $this->as()->post('/api/admin/uploads/images', ['file' => UploadedFile::fake()->image('p.jpg', 800, 1000)])->assertCreated()->json('data.id'); }
    private function noHan(string $html, string $msg): void
    {
        if (preg_match_all('/.{0,60}\p{sc=Han}+.{0,60}/u', $html, $m)) $this->fail($msg.': '.implode(' | ', array_slice($m[0], 0, 5)));
        $this->assertTrue(true);
    }

    public function test_maison_new_blocks_placeholders_and_older_designs_render_without_chinese(): void
    {
        $i1 = $this->img(); $i2 = $this->img();
        $this->as()->postJson('/api/admin/products', ['title' => 'Gold Hoops', 'price' => 50, 'inventory' => 9, 'status' => 'active', 'images' => [['id' => $i1], ['id' => $i2]]])->assertCreated();
        $this->as()->postJson('/api/admin/products', ['title' => 'Plain Ring', 'price' => 30, 'inventory' => 9, 'status' => 'active'])->assertCreated();

        // 1. Maison defaults published
        $d = $this->as()->getJson('/api/admin/theme?theme=maison')->assertOk()->json();
        $this->as()->putJson('/api/admin/theme', [...$d['config'], 'theme' => 'maison'])->assertOk();
        $this->as()->postJson('/api/admin/theme/publish', ['theme' => 'maison'])->assertOk();
        $html = $this->front()->get(self::HOST.'/')->assertOk()->getContent();
        $this->noHan($html, 'maison default');
        $this->assertStringContainsString('Gold Hoops', $html);
        foreach (['/collections/all', '/search?q=gold'] as $p) $this->noHan($this->front()->get(self::HOST.$p)->assertOk()->getContent(), $p);

        // 2. Each Maison preset (preview url) renders
        $res = $this->as()->getJson('/api/admin/themes/presets')->assertOk();
        foreach (['maison_gold_edit', 'maison_sterling', 'maison_gifting', 'maison_pearl'] as $key) {
            $p = collect($res['data'])->firstWhere('key', $key);
            $h = $this->front()->get(self::HOST.substr($p['preview_url'], strpos($p['preview_url'], '/?')))->assertOk()->getContent();
            $this->noHan($h, $key);
        }

        // 3. New sections with images, and with sparse settings, on Maison
        $m1 = $this->media(); $m2 = $this->media(); $m3 = $this->media();
        $d = $this->as()->getJson('/api/admin/theme?theme=maison')->assertOk()->json();
        $c = $d['config'];
        $c['settings']['header']['logo_inverse'] = $m3;
        $c['sections'] = [
            ['id' => 'gg', 'type' => 'gift_guide', 'enabled' => true, 'settings' => ['tile1_image' => $m1]],
            ['id' => 'pg', 'type' => 'promo_grid', 'enabled' => true, 'settings' => ['cell1_image' => $m1, 'cell1_mobile_image' => $m2, 'layout' => '3_equal']],
            ['id' => 'mt', 'type' => 'materials', 'enabled' => true, 'settings' => ['card1_image' => $m2]],
            ['id' => 'gg2', 'type' => 'gift_guide', 'enabled' => true, 'settings' => ['style' => 'pills']],
            ['id' => 'pg2', 'type' => 'promo_grid', 'enabled' => true, 'settings' => []],
            ['id' => 'mt2', 'type' => 'materials', 'enabled' => true, 'settings' => ['style' => 'care_list']],
            ['id' => 'hr', 'type' => 'hero', 'enabled' => true, 'settings' => ['layout' => 'split_left', 'color_scheme' => 's2']],
        ];
        $this->as()->putJson('/api/admin/theme', [...$c, 'theme' => 'maison'])->assertOk();
        $this->as()->postJson('/api/admin/theme/publish', ['theme' => 'maison'])->assertOk();
        $media = collect($this->as()->getJson('/api/admin/theme?theme=maison')->assertOk()->json('media'))->pluck('id')->all();
        foreach ([$m1, $m2, $m3] as $m) $this->assertContains($m, $media);
        $html = $this->front()->get(self::HOST.'/')->assertOk()->getContent();
        $this->noHan($html, 'new sections with images');
        $this->assertStringContainsString('<source media="(max-width: 720px)"', $html);
        $this->assertStringContainsString('has-img', $html);
        foreach (['gg', 'pg', 'mt', 'gg2', 'pg2', 'mt2'] as $id) $this->assertStringContainsString('data-section-id="'.$id.'"', $html, $id);
        $this->assertStringNotContainsString('class="gg-img gg-ph"', $html);

        // 4. Without any product photos: delete products' images -> no empty frames; preview shows placeholders
        \DB::table('product_images')->delete();
        \Illuminate\Support\Facades\Cache::flush();
        $c['sections'] = [
            ['id' => 'gg', 'type' => 'gift_guide', 'enabled' => true, 'settings' => []],
            ['id' => 'pg', 'type' => 'promo_grid', 'enabled' => true, 'settings' => []],
            ['id' => 'mt', 'type' => 'materials', 'enabled' => true, 'settings' => []],
            ['id' => 'hr', 'type' => 'hero', 'enabled' => true, 'settings' => ['layout' => 'split_right']],
            ['id' => 'nl', 'type' => 'newsletter', 'enabled' => true, 'settings' => ['layout' => 'split']],
            ['id' => 'cl', 'type' => 'collection_list', 'enabled' => true, 'settings' => ['style' => 'mosaic']],
            ['id' => 'fp', 'type' => 'featured_products', 'enabled' => true, 'settings' => ['layout' => 'carousel']],
        ];
        $this->as()->putJson('/api/admin/theme', [...$c, 'theme' => 'maison'])->assertOk();
        $this->as()->postJson('/api/admin/theme/publish', ['theme' => 'maison'])->assertOk();
        $html = $this->front()->get(self::HOST.'/')->assertOk()->getContent();
        $this->noHan($html, 'no images');
        $this->assertStringNotContainsString('class="gg-img gg-ph"', $html);
        $this->assertStringNotContainsString('class="hs-ph"', $html);
        $ed = $this->as()->getJson('/api/admin/theme?theme=maison')->assertOk()->json();
        parse_str((string) parse_url($ed['preview_url'], PHP_URL_QUERY), $q);
        $pv = $this->front()->get(self::HOST.'/?_preview='.$q['_preview'])->assertOk()->getContent();
        $this->assertStringContainsString('class="gg-img gg-ph"', $pv);
        $this->assertStringContainsString('class="hs-ph"', $pv);
        $this->noHan($pv, 'preview');

        // 5. Old-style raw config on maison and aurora
        foreach (['maison', 'aurora', 'luxe'] as $theme) {
            $row = StoreTheme::withoutGlobalScopes()->where('store_id', $this->a['store_id'])->where('theme', $theme)->first()
                ?? app(ThemeService::class)->liveRow(Store::findOrFail($this->a['store_id']));
            $old = ['settings' => ['colors' => ['primary' => '#B08A78'], 'header' => ['announcement_text' => 'Free shipping']], 'sections' => [
                ['id' => 'h', 'type' => 'hero', 'enabled' => true, 'settings' => ['heading' => 'Old hero', 'height' => 'medium']],
                ['id' => 'f', 'type' => 'featured_products', 'enabled' => true, 'settings' => ['heading' => 'Shop']],
                ['id' => 'n', 'type' => 'newsletter', 'enabled' => true, 'settings' => ['heading' => 'Join']],
                ['id' => 'c', 'type' => 'collection_list', 'enabled' => true, 'settings' => []],
            ]];
            $row->forceFill(['theme' => $theme, 'published' => $old, 'draft' => $old, 'published_at' => now()])->save();
            Store::whereKey($this->a['store_id'])->update(['theme' => $theme]);
            \Illuminate\Support\Facades\Cache::flush();
            $h = $this->front()->get(self::HOST.'/')->assertOk()->getContent();
            $this->noHan($h, "old $theme");
            $this->assertStringContainsString('Old hero', $h);
            $this->assertStringContainsString('Free shipping', $h);
        }
    }
}
