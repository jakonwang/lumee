<?php

namespace Tests\Feature;

use App\Models\BlogPost;
use App\Models\StoreTheme;
use App\Themes\ThemeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Template library phase 3: before / after, comparison table, timeline, team and blog posts. */
class ThemeBrandBlocksTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://shop-a.lumee.localhost';

    private const TYPES = ['before_after', 'comparison_table', 'timeline', 'team', 'blog_posts'];

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $res = $this->postJson('/api/admin/auth/register', [
            'name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A',
        ])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
        $this->as()->postJson('/api/admin/products', ['title' => 'Glow Serum', 'price' => 35, 'inventory' => 9, 'status' => 'active'])->assertCreated();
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

    /** A library theme whose home page is the given blocks, and a preview token for it. */
    private function themeWith(string $theme, array $home): string
    {
        $themes = app(ThemeService::class);
        $config = $themes->defaults($theme);
        $config['sections'] = $home;
        $store = \App\Models\Store::findOrFail($this->a['store_id']);
        app(\App\Tenancy\CurrentStore::class)->set($store);
        $row = StoreTheme::create(['theme' => $theme, 'source' => 'template', 'draft' => $themes->sanitize($theme, $config)]);

        return $themes->previewToken($store, 'r'.$row->id);
    }

    public function test_new_blocks_exist_in_every_theme_with_english_defaults(): void
    {
        $themes = app(ThemeService::class);
        foreach (array_keys(config('themes')) as $theme) {
            $schema = $themes->schema($theme);
            foreach (self::TYPES as $type) {
                $this->assertContains('home', $schema['sections'][$type]['on'], "$theme: $type");
                $new = $themes->newSection($theme, $type);
                $this->assertDoesNotMatchRegularExpression('/\p{Han}/u', json_encode($new, JSON_UNESCAPED_UNICODE), "$theme: $type");   // defaults are shown to shoppers
            }
            $this->assertCount(4, $themes->newSection($theme, 'comparison_table')['blocks']);
            $this->assertCount(3, $themes->newSection($theme, 'timeline')['blocks']);
        }
    }

    public function test_blocks_render_on_the_storefront_in_every_theme(): void
    {
        BlogPost::withoutGlobalScopes()->forceCreate([
            'store_id' => $this->a['store_id'], 'title' => 'How to layer a serum', 'handle' => 'layer-a-serum', 'body' => 'Start with clean skin.',
            'published' => true, 'published_at' => now()->subDay(),
        ]);
        BlogPost::withoutGlobalScopes()->forceCreate([
            'store_id' => $this->a['store_id'], 'title' => 'A draft', 'handle' => 'a-draft', 'body' => 'Not yet.', 'published' => false,
        ]);
        $themes = app(ThemeService::class);

        foreach (array_keys(config('themes')) as $theme) {
            $token = $this->themeWith($theme, array_map(fn ($t) => $themes->newSection($theme, $t, "x-$t"), self::TYPES));
            $res = $this->shopper()->get(self::HOST.'/?_preview='.$token)->assertOk();
            foreach (self::TYPES as $type) {
                $res->assertSee('data-section-id="x-'.$type.'"', false);
            }
            $res->assertSee('See the difference')->assertSee('class="ba-range"', false)   // before / after (tinted halves while designing)
                ->assertSee('How we compare')->assertSee('Shop A')->assertSee('ct-yes', false)->assertSee('14 days')
                ->assertSee('It started with one idea')
                ->assertSee('Alex Morgan')->assertSee('AM')
                ->assertSee('How to layer a serum')->assertSee('/blog/layer-a-serum', false)->assertDontSee('A draft');
            $this->assertDoesNotMatchRegularExpression('/\p{Han}/u', $res->getContent(), $theme);
        }
    }

    public function test_empty_blocks_are_not_shown_to_shoppers(): void
    {
        $themes = app(ThemeService::class);
        $home = array_map(fn ($t) => [...$themes->newSection('aurora', $t, "x-$t"), 'blocks' => []], ['before_after', 'comparison_table', 'timeline', 'team', 'blog_posts']);
        $token = $this->themeWith('aurora', $home);
        $store = \App\Models\Store::findOrFail($this->a['store_id']);
        $themes->publish($store, StoreTheme::withoutGlobalScopes()->latest('id')->first(), null);

        $res = $this->shopper()->get(self::HOST.'/')->assertOk();
        foreach (self::TYPES as $type) {
            $res->assertDontSee('data-section-id="x-'.$type.'"', false);   // no pictures, rows, people or posts: nothing
        }
    }
}
