<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\Page;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Header search overlay: GET /search/suggest and the overlay markup. */
class StorefrontSearchOverlayTest extends TestCase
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

    private function as(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json']);
    }

    private function front(): static
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->withoutMiddleware(ValidateCsrfToken::class);

        return $this;
    }

    private function product(array $attrs): int
    {
        return $this->as()->postJson('/api/admin/products', ['price' => 50, 'inventory' => 20, 'status' => 'active', ...$attrs])->assertCreated()->json('data.id');
    }

    private function suggest(string $q): array
    {
        return $this->front()->getJson(self::HOST.'/search/suggest?q='.urlencode($q))->assertOk()->json();
    }

    public function test_suggestions_for_products_collections_and_pages_with_limits(): void
    {
        foreach (range(1, 8) as $i) {
            $this->product(['title' => "Gold Ring $i", 'price' => 10 + $i]);
        }
        $this->product(['title' => 'Hidden Gold Draft', 'status' => 'draft']);
        $this->product(['title' => 'Silver Chain']);
        foreach (['Gold Edit', 'Gold Gifts', 'Gold Sale', 'Gold Classics', 'Gold Archive'] as $i => $t) {
            Collection::withoutGlobalScopes()->forceCreate(['store_id' => $this->a['store_id'], 'title' => $t, 'handle' => 'gold-'.$i, 'published' => true]);
        }
        Collection::withoutGlobalScopes()->forceCreate(['store_id' => $this->a['store_id'], 'title' => 'Gold Unpublished', 'handle' => 'gold-x', 'published' => false]);
        foreach (['Gold care', 'Gold guide', 'Gold story', 'Gold FAQ'] as $i => $t) {
            Page::withoutGlobalScopes()->forceCreate(['store_id' => $this->a['store_id'], 'title' => $t, 'handle' => 'gold-page-'.$i, 'body' => 'x', 'published' => true]);
        }

        $r = $this->suggest('gold');
        $this->assertCount(6, $r['products']);
        $this->assertCount(4, $r['collections']);
        $this->assertCount(3, $r['pages']);
        $this->assertSame(['title', 'url', 'image', 'price'], array_keys($r['products'][0]));
        $this->assertStringStartsWith('/products/gold-ring-', $r['products'][0]['url']);
        $this->assertMatchesRegularExpression('/^\$\d+\.00$/', $r['products'][0]['price']);
        $this->assertNotContains('Hidden Gold Draft', array_column($r['products'], 'title'));
        $this->assertNotContains('Gold Unpublished', array_column($r['collections'], 'title'));
        $this->assertStringStartsWith('/collections/gold-', $r['collections'][0]['url']);
        $this->assertStringStartsWith('/pages/gold-page-', $r['pages'][0]['url']);

        $this->assertSame(['products' => [], 'collections' => [], 'pages' => []], $this->suggest(''));
        $this->assertSame(['Silver Chain'], array_column($this->suggest('chain')['products'], 'title'));
    }

    public function test_like_wildcards_are_taken_literally(): void
    {
        $this->product(['title' => '100% Silk Scarf']);
        $this->product(['title' => '100 Silk Ties']);
        $this->product(['title' => 'Snake_Chain']);
        $this->product(['title' => 'SnakeXChain']);

        $this->assertSame(['100% Silk Scarf'], array_column($this->suggest('100%')['products'], 'title'));
        $this->assertSame(['Snake_Chain'], array_column($this->suggest('_')['products'], 'title'));
        $this->assertSame([], $this->suggest('%%')['products']);
        $this->assertSame([], $this->suggest('!')['products']);
    }

    public function test_overlay_markup_only_when_the_header_asks_for_it(): void
    {
        $html = $this->front()->get(self::HOST.'/')->assertOk()->getContent();
        $this->assertStringNotContainsString('id="search-ov"', $html);
        $this->assertStringNotContainsString('data-search-open aria-controls', $html);

        $d = $this->as()->getJson('/api/admin/theme')->assertOk()->json();
        $c = $d['config'];
        $c['settings']['header']['search_style'] = 'overlay';
        $this->as()->putJson('/api/admin/theme', [...$c, 'id' => $d['id']])->assertOk();
        $this->as()->postJson('/api/admin/theme/publish', ['id' => $d['id']])->assertOk();

        $html = $this->front()->get(self::HOST.'/')->assertOk()->getContent();
        $this->assertStringContainsString('<div class="search-ov" id="search-ov" hidden data-suggest="/search/suggest"', $html);
        $this->assertStringContainsString('role="combobox" aria-expanded="false" aria-controls="so-list" aria-autocomplete="list"', $html);
        $this->assertMatchesRegularExpression('~<a class="bag" href="/search" aria-label="Search" title="Search" data-search-open aria-controls="search-ov" aria-expanded="false">~', $html);
        // The overlay sits inside the header (it opens under it)
        $this->assertLessThan(strpos($html, '</header>'), strpos($html, 'id="search-ov"'));
        $this->assertDoesNotMatchRegularExpression('/\p{sc=Han}/u', $html);
        $this->assertDoesNotMatchRegularExpression('/\p{sc=Han}/u', json_encode($this->suggest('a'), JSON_UNESCAPED_UNICODE));
    }
}
