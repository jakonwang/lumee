<?php

namespace Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Storefront pages run a fixed number of queries however many products they show (no N+1),
 * and stay within a budget — so a slow page shows up here before it shows up in production.
 */
class StorefrontQueryBudgetTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://shop-a.lumee.localhost';

    /** path => most queries allowed with the page cache off (first visit, nothing cached) */
    // Product page: +2 for the shipping zones and rates behind the Offer's shipping details (Google free listings), a fixed cost
    private const BUDGET = ['/' => 20, '/collections/rings' => 26, '/collections/all' => 24, '/products/ring-3' => 34, '/search?q=ring' => 25, '/cart' => 16];

    private array $h;

    private int $collection;

    protected function setUp(): void
    {
        parent::setUp();
        config(['lumee.storefront_scheme' => 'http', 'lumee.storefront_port' => null, 'lumee.page_cache.enabled' => false]);
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->h = ['Authorization' => 'Bearer '.$res['token'], 'X-Store-Id' => (string) $res['stores'][0]['id'], 'Accept' => 'application/json'];
        $this->collection = $this->withHeaders($this->h)->postJson('/api/admin/collections', ['title' => 'Rings', 'published' => true])->json('data.id');
    }

    private function addProducts(int $from, int $to): void
    {
        for ($n = $from; $n <= $to; $n++) {
            $this->withHeaders($this->h)->postJson('/api/admin/products', ['title' => "Ring {$n}", 'status' => 'active', 'product_type' => 'Rings',
                'options' => [['name' => 'Size', 'values' => ['6', '7']]],
                'variants' => [['options' => ['Size' => '6'], 'price' => 40 + $n, 'inventory' => 3], ['options' => ['Size' => '7'], 'price' => 40 + $n, 'inventory' => 0]],
                'collection_ids' => [$this->collection]])->assertCreated();
        }
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
    }

    /** @return array<string, int> queries per page */
    private function queriesPerPage(): array
    {
        $out = [];
        foreach (array_keys(self::BUDGET) as $path) {
            $n = 0;
            DB::listen(function () use (&$n) {
                $n++;
            });
            $this->withHeader('User-Agent', 'Mozilla/5.0 Chrome/130')->get(self::HOST.$path)->assertOk();
            DB::getEventDispatcher()->forget(QueryExecuted::class);
            $out[$path] = $n;
        }

        return $out;
    }

    public function test_query_count_does_not_grow_with_products_and_stays_in_budget(): void
    {
        $this->addProducts(1, 6);
        $few = $this->queriesPerPage();
        $this->addProducts(7, 18);
        $many = $this->queriesPerPage();

        foreach (self::BUDGET as $path => $budget) {
            // Never more queries for more products (it can be fewer: e.g. "you may also like" needs a top-up query when the store is small)
            $this->assertLessThanOrEqual($few[$path], $many[$path], "{$path}: {$few[$path]} queries with 6 products but {$many[$path]} with 18 (a query per product?)");
            $this->assertLessThanOrEqual($budget, $many[$path], "{$path} runs {$many[$path]} queries (budget {$budget})");
        }
    }

    /** Home queries with hotspots of $points products, testimonials from reviews and a featured product. */
    private function homeWithBlocks(int $points): int
    {
        $this->app['auth']->forgetGuards();
        $d = $this->withHeaders($this->h)->getJson('/api/admin/theme')->assertOk()->json();
        $ids = \App\Models\Product::withoutGlobalScopes()->orderBy('id')->limit($points)->pluck('id')->all();
        $scene = \App\Models\StoreMedia::withoutGlobalScope('store')->forceCreate(['store_id' => $d['config'] ? \App\Models\Product::withoutGlobalScopes()->value('store_id') : null,
            'disk' => 'public', 'path' => 'scene.jpg', 'width' => 100, 'height' => 100, 'size' => 1])->id;
        $defaults = fn ($type) => array_map(fn ($f) => $f['default'] ?? null, array_filter($d['schema']['sections'][$type]['fields'], fn ($f) => ! in_array($f['type'], ['header', 'paragraph'], true)));
        $c = $d['config'];
        $c['settings']['cards']['quick_add'] = true;
        $c['sections'] = [
            ['id' => 'hs', 'type' => 'hotspots', 'enabled' => true, 'settings' => [...$defaults('hotspots'), 'image' => $scene],
                'blocks' => array_map(fn ($id, $i) => ['id' => "point-$i", 'type' => 'point', 'enabled' => true, 'settings' => ['product' => $id, 'x' => 10 * ($i + 1), 'y' => 50]], $ids, array_keys($ids))],
            ['id' => 'tm', 'type' => 'testimonials', 'enabled' => true, 'settings' => [...$defaults('testimonials'), 'source' => 'reviews', 'min_rating' => '4', 'limit' => 12, 'layout' => 'photo_cards'], 'blocks' => []],
            ['id' => 'fp', 'type' => 'featured_product', 'enabled' => true, 'settings' => [...$defaults('featured_product'), 'featured_product' => $ids[0]], 'blocks' => []],
            ['id' => 'fps', 'type' => 'featured_products', 'enabled' => true, 'settings' => [...$defaults('featured_products'), 'layout' => 'carousel'], 'blocks' => []],
        ];
        $this->withHeaders($this->h)->putJson('/api/admin/theme', [...$c, 'id' => $d['id']])->assertOk();
        $this->withHeaders($this->h)->postJson('/api/admin/theme/publish', ['id' => $d['id']])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $n = 0;
        DB::listen(function () use (&$n) {
            $n++;
        });
        $html = $this->withHeader('User-Agent', 'Mozilla/5.0 Chrome/130')->get(self::HOST.'/')->assertOk()->getContent();
        DB::getEventDispatcher()->forget(QueryExecuted::class);
        $this->assertSame($points, substr_count($html, 'class="hs-point"'));
        $this->assertStringContainsString('data-section-id="fp"', $html);

        return $n;
    }

    private function reviews(int $count): void
    {
        $products = \App\Models\Product::withoutGlobalScopes()->orderBy('id')->get(['id', 'store_id']);
        for ($i = 0; $i < $count; $i++) {
            $p = $products[$i % $products->count()];
            \App\Models\ProductReview::withoutGlobalScope('store')->forceCreate(['store_id' => $p->store_id, 'product_id' => $p->id, 'author' => "Buyer $i",
                'rating' => 5, 'body' => "Lovely $i", 'status' => 'published', 'images' => [['url' => "https://img.example.com/$i.jpg"]]]);
        }
    }

    public function test_home_blocks_query_count_does_not_grow_with_points_reviews_or_products(): void
    {
        $this->addProducts(1, 6);
        $this->reviews(2);
        $few = $this->homeWithBlocks(2);
        $this->addProducts(7, 12);
        $this->reviews(10);
        $many = $this->homeWithBlocks(6);

        $this->assertLessThanOrEqual($few, $many, "home: $few queries with 2 points / 2 reviews but $many with 6 / 12 (a query per block?)");
        $this->assertLessThanOrEqual(28, $many, "home with hotspots, review testimonials and a featured product runs $many queries");
    }
}
