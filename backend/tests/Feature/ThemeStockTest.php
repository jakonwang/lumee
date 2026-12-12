<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\Product;
use App\Models\StoreMedia;
use App\Models\StoreTheme;
use App\Themes\ThemePresets;
use App\Themes\ThemeService;
use App\Themes\ThemeStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Template library pictures (ThemeStock) and the sample catalogue (ThemeSamples). */
class ThemeStockTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://shop-a.lumee.localhost';

    private array $a;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lumee.media_disk'));
        $this->dir = storage_path('framework/testing/stock-'.uniqid());
        config(['theme_stock.path' => $this->dir]);
        ThemeStock::flush();

        $res = $this->postJson('/api/admin/auth/register', [
            'name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A',
        ])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        ThemeStock::flush();
        parent::tearDown();
    }

    private function as(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id']]);
    }

    private function shopper(): static
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this;
    }

    /** Put picture files into the library folder. */
    private function pictures(string ...$keys): void
    {
        foreach ($keys as $key) {
            $im = imagecreatetruecolor(12, 8);
            ob_start();
            imagepng($im);
            File::ensureDirectoryExists(dirname($f = $this->dir.'/'.$key.'.png'));
            file_put_contents($f, ob_get_clean());
        }
        ThemeStock::flush();
    }

    private function imageValues(array $config): array
    {
        $ids = [];
        array_walk_recursive($config, function ($v) use (&$ids) {
            if (ThemeStock::key($v) !== null) {
                $ids[] = $v;
            }
        });

        return $ids;
    }

    public function test_manifest_is_complete_and_ids_round_trip(): void
    {
        $manifest = ThemeStock::manifest();
        // Every preset has an industry to take pictures and sample products from (scene presets borrow one)
        $industries = array_unique(array_map(fn ($k) => ThemePresets::stockIndustry($k), array_keys(config('theme_presets.presets'))));
        $this->assertContains('pets', $industries);
        foreach ($industries as $industry) {
            $this->assertArrayHasKey("$industry/hero-1", $manifest, $industry);
            $this->assertArrayHasKey("$industry/scene-1", $manifest, $industry);
            $this->assertCount(8, config("theme_stock.industries.$industry.products"), $industry);
        }
        foreach ($manifest as $key => $img) {
            $this->assertSame($key, ThemeStock::key(ThemeStock::id($key)));
            $this->assertNotSame('', $img['alt']);
            $this->assertDoesNotMatchRegularExpression('/\p{Han}/u', $img['alt'].$img['prompt'], $key);   // alt text is shown to shoppers
        }
        $this->assertNull(ThemeStock::key(12));
        $this->assertNull(ThemeStock::key('x'));
        $this->assertNull(ThemeStock::id('nope/hero-9'));
    }

    public function test_without_files_presets_are_unchanged(): void
    {
        foreach (['fine_gold', 'maison_gold_edit'] as $key) {
            $this->assertSame([], $this->imageValues(app(ThemePresets::class)->config($key)), $key);
        }
    }

    public function test_presets_get_their_industry_pictures_and_previews_show_them(): void
    {
        $this->pictures('jewelry/hero-1', 'jewelry/hero-2', 'jewelry/scene-1', 'jewelry/scene-2', 'jewelry/scene-3');

        $gold = app(ThemePresets::class)->config('fine_gold');
        $hero = collect($gold['sections'])->firstWhere('type', 'hero');
        $this->assertSame(ThemeStock::id('jewelry/hero-1'), $hero['settings']['image']);
        $this->assertNull($hero['settings']['mobile_image']);
        $story = collect($gold['sections'])->firstWhere('type', 'brand_story');
        $this->assertSame('jewelry/scene-1', ThemeStock::key($story['settings']['image']));
        // Never a logo, a reviewer's photo or a centred newsletter's hidden picture
        $this->assertNull($gold['settings']['header']['logo']);
        $this->assertNull(collect($gold['sections'])->firstWhere('type', 'newsletter')['settings']['image']);

        // The next template of the industry starts on the next banner
        $silver = app(ThemePresets::class)->config('silver_minimal');
        $this->assertSame(ThemeStock::id('jewelry/hero-2'), collect($silver['sections'])->firstWhere('type', 'hero')['settings']['image']);

        // Another industry has no files: untouched
        $other = collect(config('theme_presets.presets'))->search(fn ($p) => $p['industry'] === 'pets');
        $this->assertSame([], $this->imageValues(app(ThemePresets::class)->config($other)));

        // Preview: the picture and its alt text, nothing saved
        $token = app(ThemeService::class)->previewToken(\App\Models\Store::findOrFail($this->a['store_id']), 'p-fine_gold');
        $this->shopper()->get(self::HOST.'/?_preview='.$token)->assertOk()
            ->assertSee('/stock/jewelry/hero-1.png', false)->assertSee('Gold necklaces layered on a model');
        $this->assertSame(0, StoreMedia::withoutGlobalScopes()->count());
    }

    public function test_using_a_template_copies_its_pictures_into_the_store(): void
    {
        $this->pictures('jewelry/hero-1', 'jewelry/scene-1');

        $id = $this->as()->postJson('/api/admin/themes', ['preset' => 'fine_gold'])->assertCreated()['data']['id'];
        $draft = StoreTheme::withoutGlobalScopes()->findOrFail($id)->draft;
        $this->assertSame([], $this->imageValues($draft));   // no library ids left

        $media = StoreMedia::withoutGlobalScopes()->where('store_id', $this->a['store_id'])->get();
        $this->assertCount(2, $media);   // each picture once, however often it is used
        $hero = collect($draft['sections'])->firstWhere('type', 'hero');
        $m = $media->firstWhere('id', $hero['settings']['image']);
        $this->assertSame('Gold necklaces layered on a model', $m->alt);
        $this->assertSame(12, $m->width);
        Storage::disk($m->disk)->assertExists($m->path);
        $this->assertStringStartsWith('stores/'.$this->a['store_id'].'/theme/', $m->path);

        // The editor keeps them (they pass the store's media check)
        $clean = app(ThemeService::class);
        app(\App\Tenancy\CurrentStore::class)->set(\App\Models\Store::findOrFail($this->a['store_id']));
        $again = $clean->sanitize('luxe', $draft);
        $this->assertSame($hero['settings']['image'], collect($again['sections'])->firstWhere('type', 'hero')['settings']['image']);
    }

    public function test_sample_catalogue_for_an_empty_store(): void
    {
        $this->pictures('jewelry/product-1');

        $res = $this->as()->getJson('/api/admin/themes/presets')->assertOk();
        $this->assertSame(['available' => true, 'count' => 0], collect($res['samples'])->only('available', 'count')->all());
        $this->assertContains('jewelry', $res['samples']['industries']);

        $this->as()->postJson('/api/admin/themes', ['preset' => 'fine_gold', 'samples' => true])->assertCreated();
        $products = Product::withoutGlobalScopes()->where('store_id', $this->a['store_id'])->get();
        $this->assertCount(8, $products);
        $this->assertTrue($products->every(fn ($p) => (bool) $p->is_sample && $p->status === 'active'));
        $first = $products->firstWhere('title', 'Classic Gold Huggie Hoops');
        $this->assertNotNull($first->featured_image);
        $this->assertSame(4, Collection::withoutGlobalScopes()->where('store_id', $this->a['store_id'])->where('is_sample', true)->count());

        // The storefront sells them like any product
        $this->shopper()->get(self::HOST.'/products/'.$first->handle)->assertOk()->assertSee('Classic Gold Huggie Hoops');
        $this->shopper()->get(self::HOST.'/collections/earrings')->assertOk()->assertSee('Classic Gold Huggie Hoops');

        // Not a second set, and not once the store has products
        $res = $this->as()->getJson('/api/admin/themes/presets')->assertOk();
        $this->assertSame(['available' => false, 'count' => 8], collect($res['samples'])->only('available', 'count')->all());
        $this->as()->postJson('/api/admin/themes', ['preset' => 'silver_minimal', 'samples' => true])->assertCreated();
        $this->assertSame(8, Product::withoutGlobalScopes()->count());

        // The merchant's own product survives the clean-up
        $this->as()->postJson('/api/admin/products', ['title' => 'My Own Ring', 'price' => 20, 'inventory' => 3, 'status' => 'active'])->assertCreated();
        $this->as()->deleteJson('/api/admin/themes/samples')->assertOk()->assertJson(['removed' => 8]);
        $this->assertSame(['My Own Ring'], Product::withoutGlobalScopes()->pluck('title')->all());
        $this->assertSame(0, Collection::withoutGlobalScopes()->where('is_sample', true)->count());
        $this->assertSame([], Storage::disk(config('lumee.media_disk'))->allFiles('stores/'.$this->a['store_id'].'/products'));
    }

    public function test_library_covers_every_industry_and_scene_presets_borrow_one(): void
    {
        $presets = collect(config('theme_presets.presets'));
        $this->assertGreaterThanOrEqual(60, $presets->count());
        foreach (array_keys(config('theme_presets.industries')) as $industry) {
            $this->assertGreaterThanOrEqual(4, $presets->where('industry', $industry)->count(), $industry);
        }
        foreach ($presets as $key => $p) {
            $this->assertGreaterThanOrEqual(5, count($p['sections']), $key);
            if ($p['industry'] === 'scenes') {
                $this->assertArrayHasKey($p['stock'] ?? '', config('theme_stock.industries'), $key);   // pictures, samples and page copy come from here
            }
        }

        // "New" marks point at presets that exist
        $this->assertNotEmpty(config('theme_presets.new'));
        $this->assertSame([], array_diff(config('theme_presets.new'), $presets->keys()->all()));
        $res = $this->as()->getJson('/api/admin/themes/presets')->assertOk();
        $this->assertSame(config('theme_presets.new'), $res['newest']);
        $this->assertTrue(collect($res['data'])->firstWhere('key', 'valentines')['is_new']);
        $this->assertFalse(collect($res['data'])->firstWhere('key', 'fine_gold')['is_new']);

        // A scene preset in an empty store: the borrowed industry's pictures and sample products
        $this->pictures('jewelry/hero-1', 'jewelry/product-1');
        $card = collect($this->as()->getJson('/api/admin/themes/presets')->assertOk()['data'])->firstWhere('key', 'valentines');
        $this->assertSame(['scenes', 'jewelry'], [$card['industry'], $card['sample_industry']]);
        $hero = collect(app(ThemePresets::class)->config('valentines')['sections'])->firstWhere('type', 'hero');
        $this->assertSame('jewelry/hero-1', ThemeStock::key($hero['settings']['image']));

        $this->as()->postJson('/api/admin/themes', ['preset' => 'valentines', 'samples' => true])->assertCreated();
        $this->assertSame(8, Product::withoutGlobalScopes()->where('is_sample', true)->count());
        $this->assertNotNull(Product::withoutGlobalScopes()->where('title', 'Classic Gold Huggie Hoops')->value('featured_image'));
    }

    public function test_cards_show_a_screenshot_once_it_is_made(): void
    {
        $res = $this->as()->getJson('/api/admin/themes/presets')->assertOk();
        $this->assertNull(collect($res['data'])->firstWhere('key', 'fine_gold')['screenshot']);

        $this->pictures('screens/fine_gold', 'screens/fine_gold-mobile');
        $gold = collect($this->as()->getJson('/api/admin/themes/presets')->assertOk()['data'])->firstWhere('key', 'fine_gold');
        $this->assertMatchesRegularExpression('#^http://shop-a\.lumee\.localhost(:\d+)?/stock/screens/fine_gold\.png\?v=\d+$#', $gold['screenshot']);   // absolute: the admin is another origin
        $this->assertStringContainsString('/stock/screens/fine_gold-mobile.png', $gold['screenshot_mobile']);
        $this->assertNull(collect($this->as()->getJson('/api/admin/themes/presets')['data'])->firstWhere('key', 'silver_minimal')['screenshot']);

        $this->artisan('stock:screens', ['store' => 'no-such-store'])->assertFailed();
    }

    public function test_generate_command_saves_missing_pictures(): void
    {
        $im = imagecreatetruecolor(4, 4);
        ob_start();
        imagepng($im);
        $png = ob_get_clean();
        Http::fake(['api.openai.com/*' => Http::response(['data' => [['b64_json' => base64_encode($png)]]])]);

        $this->artisan('stock:generate', ['--industry' => 'pets', '--role' => 'hero'])->assertFailed();   // no key
        Http::assertNothingSent();

        config(['theme_stock.openai_key' => 'sk-test']);
        $this->artisan('stock:generate', ['--industry' => 'pets', '--role' => 'hero', '--limit' => 2])->assertSuccessful();
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => $r['size'] === '1536x1024' && str_contains($r['prompt'], 'No text'));
        $this->assertFileExists($this->dir.'/pets/hero-1.webp');
        $this->assertSame(['pets/hero-1', 'pets/hero-2'], ThemeStock::pool('pets', 'hero'));

        // Already made: skipped
        $this->artisan('stock:generate', ['--industry' => 'pets', '--role' => 'hero', '--limit' => 1])->assertSuccessful();
        Http::assertSentCount(3);
        $this->assertFileExists($this->dir.'/pets/hero-3.webp');
    }
}
