<?php

namespace Tests\Feature;

use App\Collect\SupplierWatch;
use App\LeadFinder\SafeFetcher;
use App\Models\OperatorTask;
use App\Models\Product;
use App\Models\ProductSource;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Tenancy\CurrentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 供应商监控: supplier pages re-read; delisted or now-unprofitable products go back to draft with a to-do. */
class SupplierWatchTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
        $this->app->instance(SafeFetcher::class, new SafeFetcher(fn () => ['93.184.216.34']));   // public-looking DNS, no real network
        $json = fn (string $price) => Http::response(json_encode(['product' => ['id' => 1, 'handle' => 'x', 'title' => 'Ring', 'product_type' => 'Rings',
            'options' => [['name' => 'Title', 'values' => ['Default Title']]], 'images' => [],
            'variants' => [['option1' => 'Default Title', 'price' => $price, 'sku' => 'R1']]]]), 200, ['Content-Type' => 'application/json']);
        Http::fake(fn (Request $r) => match (true) {
            str_contains($r->url(), '/cart.js') => Http::response('{"currency":"USD"}', 200, ['Content-Type' => 'application/json']),
            str_contains($r->url(), '/products/pricier.json') => $json('30.00'),
            str_contains($r->url(), '/products/cheaper.json') => $json('12.00'),
            str_contains($r->url(), 'gone.example.com') => Http::response('Not found', 404),
            str_contains($r->url(), 'guarded.example.com') => Http::response('Blocked', 403),
            default => Http::response('', 500),
        });
    }

    /** A $40 product with a $10 cost, collected from $url */
    private function product(string $title, string $url, string $platform = 'shopify'): Product
    {
        $id = $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json'])
            ->postJson('/api/admin/products', ['title' => $title, 'price' => 40, 'inventory' => 50, 'status' => 'active'])->json('data.id');
        ProductVariant::withoutGlobalScope('store')->where('product_id', $id)->update(['cost' => 1000]);
        ProductSource::withoutGlobalScope('store')->forceCreate(['store_id' => $this->a['store_id'], 'product_id' => $id, 'url' => $url, 'url_hash' => sha1($url),
            'platform' => $platform, 'currency' => 'USD']);

        return Product::withoutGlobalScope('store')->find($id);
    }

    public function test_delisted_and_unprofitable_products_are_paused_and_costs_kept_true(): void
    {
        $pricier = $this->product('Pricier Ring', 'https://shop.example.com/products/pricier');
        $cheaper = $this->product('Cheaper Ring', 'https://shop.example.com/products/cheaper');
        $gone = $this->product('Gone Ring', 'https://gone.example.com/products/ring', 'page');
        $guarded = $this->product('Guarded Ring', 'https://guarded.example.com/item/1', 'page');
        $ali = $this->product('Ali Ring', 'https://detail.1688.com/offer/123.html', '1688');

        $store = Store::find($this->a['store_id']);
        app(CurrentStore::class)->set($store);
        $r = app(SupplierWatch::class)->run($store);
        $this->assertSame(['checked' => 4, 'ok' => 1, 'price_up' => 1, 'gone' => 1, 'blocked' => 1, 'extension' => 0, 'cost_updated' => 2], $r);   // 1688 is the extension's job

        // Supplier now asks $30 for a $40 product: 25% margin, under the 40% floor → paused, cost recorded, to-do
        $this->assertSame('draft', $pricier->fresh()->status);
        $this->assertSame(3000, ProductVariant::withoutGlobalScope('store')->where('product_id', $pricier->id)->value('cost'));
        $task = OperatorTask::where('subject_id', $pricier->id)->first();
        $this->assertSame('high', $task->priority);
        $this->assertStringContainsString('25', $task->body);
        // Cheaper at the supplier: still on sale, cost updated so the profit ledger is right
        $this->assertSame('active', $cheaper->fresh()->status);
        $this->assertSame(1200, ProductVariant::withoutGlobalScope('store')->where('product_id', $cheaper->id)->value('cost'));
        // Page gone: paused with a to-do
        $this->assertSame('draft', $gone->fresh()->status);
        $this->assertTrue(OperatorTask::where('subject_id', $gone->id)->exists());
        // A site that blocks servers, and 1688: nothing changes
        $this->assertSame('active', $guarded->fresh()->status);
        $this->assertSame('active', $ali->fresh()->status);
        $this->assertNull(ProductSource::where('product_id', $ali->id)->value('check_status'));

        // Checked again only after a few days; the same problem never adds a second to-do
        $this->assertSame(0, app(SupplierWatch::class)->run($store)['checked']);
        $this->travel(SupplierWatch::EVERY_DAYS + 1)->days();
        Product::whereKey($gone->id)->update(['status' => 'active']);
        app(SupplierWatch::class)->run($store);
        $this->assertSame(1, OperatorTask::where('subject_id', $gone->id)->count());
        // Paused products aren't re-checked: the pricier one keeps its "price_up"
        $this->assertSame(['ok' => 1, 'price_up' => 1, 'gone' => 1, 'blocked' => 1, 'extension' => 0], SupplierWatch::summary());
    }

    public function test_the_extension_checks_sites_that_block_servers(): void
    {
        $ali = $this->product('Pearl Studs', 'https://detail.1688.com/offer/111.html', '1688');
        $gone = $this->product('Old Hoops', 'https://detail.1688.com/offer/222.html', '1688');
        $this->product('Shopify Ring', 'https://shop.example.com/products/cheaper');   // not the extension's job
        $key = $this->collectorKey();
        $ext = fn () => $this->withHeaders(['X-Collector-Key' => $key, 'Accept' => 'application/json']);
        \Illuminate\Support\Facades\DB::table('exchange_rates')->insert(['currency' => 'CNY', 'per_usd' => 7.2, 'updated_at' => now()]);

        // The extension asks for work: one 1688 page at a time, never the same one twice while it's being looked at
        $first = $ext()->postJson('/api/collector/rechecks/next')->assertOk()->json('recheck');
        $second = $ext()->postJson('/api/collector/rechecks/next')->assertOk()->json('recheck');
        $this->assertEqualsCanonicalizing([$ali->id, $gone->id], ProductSource::whereIn('id', [$first['id'], $second['id']])->pluck('product_id')->all());
        $this->assertNull($ext()->postJson('/api/collector/rechecks/next')->json('recheck'));
        $byProduct = ProductSource::whereIn('id', [$first['id'], $second['id']])->pluck('id', 'product_id');

        // Still ¥36 = $5 at the supplier: a $40 product keeps selling, its cost now $5
        $ext()->postJson('/api/collector/rechecks/'.$byProduct[$ali->id], ['currency' => 'CNY',
            'extracted' => ['title' => 'Pearl Studs', 'currency' => 'CNY', 'price' => '36.00']])->assertOk()->assertJsonPath('status', 'ok');
        $this->assertSame('active', $ali->fresh()->status);
        $this->assertSame(500, ProductVariant::withoutGlobalScope('store')->where('product_id', $ali->id)->value('cost'));

        // The page says the product is gone: paused, with a to-do
        $ext()->postJson('/api/collector/rechecks/'.$byProduct[$gone->id], ['gone' => '商品已下架'])->assertOk()->assertJsonPath('status', 'gone');
        $this->assertSame('draft', $gone->fresh()->status);
        $this->assertStringContainsString('商品已下架', (string) OperatorTask::where('subject_id', $gone->id)->value('body'));

        // A claim the extension never reports on is free again after half an hour
        ProductSource::whereKey($byProduct[$ali->id])->update(['checked_at' => null]);
        $taken = $ext()->postJson('/api/collector/rechecks/next')->json('recheck.id');
        $this->assertNull($ext()->postJson('/api/collector/rechecks/next')->json('recheck'));
        $this->travel(SupplierWatch::CLAIM_MINUTES + 1)->minutes();
        $this->assertSame($taken, $ext()->postJson('/api/collector/rechecks/next')->json('recheck.id'));

        // Without the store's key: refused
        $this->withHeaders(['X-Collector-Key' => 'wrong', 'Accept' => 'application/json'])->postJson('/api/collector/rechecks/next')->assertUnauthorized();
    }

    private function collectorKey(): string
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json'])
            ->postJson('/api/admin/collect/extension-key')->assertOk()->json('key');
    }
}
