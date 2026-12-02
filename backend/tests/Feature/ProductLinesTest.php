<?php

namespace Tests\Feature;

use App\Models\OperatorAction;
use App\Models\OperatorRun;
use App\Models\Product;
use App\Models\ProductLine;
use App\Models\Store;
use App\Operator\OperatorSettings;
use App\Operator\Tools;
use App\Tenancy\CurrentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Product lines / brands / series: admin CRUD, storefront catalog pages, filters, markets, sitemap, import, AI manager. */
class ProductLinesTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://shop-a.lumee.localhost';

    private array $a;

    /** @var array<string,int> product title => id */
    private array $p = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['lumee.storefront_scheme' => 'http', 'lumee.storefront_port' => null]);
        $this->a = $this->register('a@example.com', 'Shop A');
        foreach ([['Aurora Ring', 120], ['Aurora Studs', 60], ['Classic Band', 90], ['Draft Pendant', 50], ['Loose Chain', 30]] as [$title, $price]) {
            $this->p[$title] = $this->as($this->a)->postJson('/api/admin/products', [
                'title' => $title, 'price' => $price, 'inventory' => 5, 'status' => $title === 'Draft Pendant' ? 'draft' : 'active',
            ])->assertCreated()->json('data.id');
        }
    }

    private function register(string $email, string $store): array
    {
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => $email, 'password' => 'secret-pass', 'store_name' => $store])->assertCreated();

        return ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
    }

    private function as(array $m): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$m['token'], 'X-Store-Id' => (string) $m['store_id'], 'Accept' => 'application/json']);
    }

    private function shopper(): static
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this;
    }

    /** Brand "Aurora" with a series "Classic"; Aurora: ring, studs, draft pendant; Classic: band. */
    private function brand(): array
    {
        $brand = $this->as($this->a)->postJson('/api/admin/product-lines', [
            'title' => 'Aurora', 'kind' => 'brand', 'tagline' => 'Light you can wear', 'story' => 'Founded by the sea.',
            'accent' => '#0E8A5F', 'highlights' => [['title' => '18K gold plated', 'text' => 'Thick plating'], ['title' => ''], ['title' => 'Hypoallergenic']],
            'product_ids' => [$this->p['Aurora Ring'], $this->p['Aurora Studs'], $this->p['Draft Pendant']],
        ])->assertCreated()->json('data');
        $series = $this->as($this->a)->postJson('/api/admin/product-lines', [
            'title' => 'Classic', 'kind' => 'series', 'parent_id' => $brand['id'], 'product_ids' => [$this->p['Classic Band']],
        ])->assertCreated()->json('data');

        return [$brand, $series];
    }

    public function test_crud_handles_tree_and_bulk_assign(): void
    {
        [$brand, $series] = $this->brand();
        $this->assertSame('aurora', $brand['handle']);
        $this->assertSame(3, $brand['products_count']);
        $this->assertSame(2, $brand['active_count']);
        $this->assertCount(2, $brand['highlights']);   // empty ones dropped
        $this->assertSame($brand['id'], $series['parent_id']);

        // Handles are unique per store
        $this->as($this->a)->postJson('/api/admin/product-lines', ['title' => 'Aurora'])->assertCreated()->assertJsonPath('data.handle', 'aurora-2');
        $this->as($this->a)->getJson('/api/admin/product-lines')->assertOk()->assertJsonCount(3, 'data');

        // A series can't hold series; a line can't be its own parent; colours are validated
        $this->as($this->a)->postJson('/api/admin/product-lines', ['title' => 'Deep', 'parent_id' => $series['id']])->assertStatus(422);
        $this->as($this->a)->putJson("/api/admin/product-lines/{$brand['id']}", ['parent_id' => $brand['id']])->assertStatus(422);
        $this->as($this->a)->putJson("/api/admin/product-lines/{$brand['id']}", ['accent' => 'red;background:url(x)'])->assertStatus(422);

        // Bulk assign moves products between lines; the product editor shows and sets the line
        $this->as($this->a)->postJson("/api/admin/product-lines/{$series['id']}/products", ['product_ids' => [$this->p['Aurora Studs']]])
            ->assertOk()->assertJsonPath('data.changed', 1)->assertJsonPath('data.products_count', 2);
        $this->as($this->a)->getJson("/api/admin/products/{$this->p['Aurora Studs']}")->assertJsonPath('data.product_line_id', $series['id']);
        $this->as($this->a)->putJson("/api/admin/products/{$this->p['Loose Chain']}", ['product_line_id' => $brand['id']])->assertJsonPath('data.product_line_id', $brand['id']);
        $this->as($this->a)->getJson("/api/admin/products?line={$series['id']}")->assertJsonCount(2, 'data');
        $this->as($this->a)->getJson("/api/admin/products?line={$brand['id']}")->assertJsonCount(5, 'data');   // brand includes its series
        $this->as($this->a)->postJson("/api/admin/product-lines/{$series['id']}/products", ['product_ids' => [$this->p['Aurora Studs']], 'remove' => true])
            ->assertJsonPath('data.changed', 1);
        $this->as($this->a)->getJson('/api/admin/products?line=none')->assertJsonCount(1, 'data');

        // Deleting a brand keeps products and lifts its series to the top
        $this->as($this->a)->deleteJson("/api/admin/product-lines/{$brand['id']}")->assertNoContent();
        $this->assertNull(ProductLine::withoutGlobalScopes()->find($series['id'])->parent_id);
        $this->assertNull(Product::withoutGlobalScopes()->find($this->p['Aurora Ring'])->product_line_id);
        $this->assertDatabaseCount('products', 5);
    }

    public function test_lines_are_store_isolated(): void
    {
        [$brand] = $this->brand();
        $b = $this->register('b@example.com', 'Shop B');
        $bProduct = $this->as($b)->postJson('/api/admin/products', ['title' => 'B item', 'price' => 1, 'status' => 'active'])->json('data.id');

        $this->as($b)->getJson("/api/admin/product-lines/{$brand['id']}")->assertNotFound();
        $this->as($b)->getJson('/api/admin/product-lines')->assertJsonCount(0, 'data');
        // Same handle is fine in another store
        $this->as($b)->postJson('/api/admin/product-lines', ['title' => 'Aurora'])->assertCreated()->assertJsonPath('data.handle', 'aurora');
        // Can't put another store's product into my line, or my product into their line
        $this->as($this->a)->putJson("/api/admin/product-lines/{$brand['id']}", ['product_ids' => [$bProduct]])->assertStatus(422);
        $this->as($b)->postJson("/api/admin/product-lines/{$brand['id']}/products", ['product_ids' => [$bProduct]])->assertNotFound();
        $this->as($b)->putJson("/api/admin/products/{$bProduct}", ['product_line_id' => $brand['id']])->assertJsonPath('data.product_line_id', null);
        $this->shopper()->get('http://shop-b.lumee.localhost/lines/aurora')->assertNotFound();   // B's Aurora is empty
    }

    public function test_line_page_shows_active_products_of_the_line_and_its_series(): void
    {
        [$brand, $series] = $this->brand();

        $html = $this->shopper()->get(self::HOST.'/lines/aurora')->assertOk()->getContent();
        $this->assertStringContainsString('Light you can wear', $html);
        $this->assertStringContainsString('Founded by the sea.', $html);
        $this->assertStringContainsString('18K gold plated', $html);
        $this->assertStringContainsString('Aurora Ring', $html);
        $this->assertStringContainsString('Classic Band', $html);        // the series' products too
        $this->assertStringContainsString('/lines/classic', $html);      // series chip
        $this->assertStringNotContainsString('Draft Pendant', $html);    // drafts never show
        $this->assertStringNotContainsString('Loose Chain', $html);      // not in the line
        $this->assertStringContainsString('"@type":"Brand"', $html);

        // Series page: only its products; filter by line inside the brand page
        $series = $this->shopper()->get(self::HOST.'/lines/classic')->assertOk()->getContent();
        $this->assertStringContainsString('Classic Band', $series);
        $this->assertStringNotContainsString('Aurora Studs', $series);
        $filtered = $this->shopper()->get(self::HOST.'/lines/aurora?f[line][]=classic')->assertOk()->getContent();
        $this->assertStringContainsString('Classic Band', $filtered);
        $this->assertStringNotContainsString('Aurora Studs', $filtered);
        $this->shopper()->get(self::HOST.'/lines/aurora?sort=price_desc')->assertOk();

        // Index, the PDP eyebrow links to the line, JSON-LD brand is the brand line
        $this->shopper()->get(self::HOST.'/lines')->assertOk()->assertSee('Aurora')->assertSee('/lines/aurora', false);
        $pdp = $this->shopper()->get(self::HOST.'/products/classic-band')->assertOk()->getContent();
        $this->assertStringContainsString('href="/lines/classic"', $pdp);
        $this->assertStringContainsString('"brand":{"@type":"Brand","name":"Aurora"}', $pdp);

        // Unpublished or empty lines are hidden
        $this->as($this->a)->putJson("/api/admin/product-lines/{$brand['id']}", ['published' => false])->assertOk();
        $this->shopper()->get(self::HOST.'/lines/aurora')->assertNotFound();
        $empty = $this->as($this->a)->postJson('/api/admin/product-lines', ['title' => 'Empty'])->json('data');
        $this->shopper()->get(self::HOST.'/lines/'.$empty['handle'])->assertNotFound();
    }

    public function test_collection_page_filters_by_line(): void
    {
        $this->brand();
        $all = $this->shopper()->get(self::HOST.'/collections/all')->assertOk()->getContent();
        $this->assertStringContainsString('f[line][]', $all);
        $this->assertStringContainsString('Product line', $all);

        $html = $this->shopper()->get(self::HOST.'/collections/all?f[line][]=aurora')->assertOk()->getContent();
        $this->assertStringContainsString('Aurora Ring', $html);
        $this->assertStringNotContainsString('Loose Chain', $html);
        $this->assertStringNotContainsString('Classic Band', $html);   // the filter is a line's own products
    }

    public function test_market_exclusion_hides_a_line_whose_products_are_all_excluded(): void
    {
        [, $series] = $this->brand();
        Http::fake(['open.er-api.com/*' => Http::response(['result' => 'success', 'rates' => ['USD' => 1, 'MXN' => 20]])]);
        $this->artisan('lumee:exchange-rates')->assertSuccessful();
        $m = $this->as($this->a)->postJson('/api/admin/markets', [
            'name' => 'Mexico', 'handle' => 'mx', 'countries' => ['MX'], 'currency' => 'MXN', 'default_locale' => 'es', 'locales' => ['en'],
            'price_adjustment' => 0, 'rounding' => '0.99', 'exchange_rate' => null, 'enabled' => true,
        ])->assertCreated()->json('data');
        $this->as($this->a)->putJson("/api/admin/products/{$this->p['Classic Band']}/markets", ['markets' => [['id' => $m['id'], 'sold' => false, 'prices' => []]]])->assertOk();

        $this->shopper()->get(self::HOST.'/es-mx/lines/classic')->assertNotFound();
        $this->shopper()->get(self::HOST.'/lines/classic')->assertOk();
        $brand = $this->shopper()->get(self::HOST.'/es-mx/lines/aurora')->assertOk()->getContent();
        $this->assertStringNotContainsString('Classic Band', $brand);
        $this->assertStringNotContainsString('/lines/classic"', $brand);   // no chip for the hidden series
    }

    public function test_sitemap_menus_and_translations_include_lines(): void
    {
        [$brand] = $this->brand();
        $xml = $this->shopper()->get(self::HOST.'/sitemap.xml')->assertOk()->getContent();
        $this->assertStringContainsString('/lines/aurora</loc>', $xml);
        $this->assertStringContainsString('/lines/classic</loc>', $xml);

        // Menu item of type "line"
        $this->as($this->a)->putJson('/api/admin/menus/main', ['items' => [['id' => 'l1', 'title' => 'Aurora', 'type' => 'line', 'target_id' => $brand['id'], 'children' => []]]])
            ->assertOk()->assertJsonPath('data.items.0.target_label', 'Aurora');
        $this->assertStringContainsString('href="/lines/aurora"', $this->shopper()->get(self::HOST.'/')->getContent());

        // Translatable: title, tagline, story and each highlight
        $store = Store::find($this->a['store_id']);
        app(CurrentStore::class)->set($store);
        $item = app(\App\I18n\TranslatableRegistry::class)->list($store, 'line', null, 1)['items']->firstWhere('id', $brand['id']);
        $keys = array_column($item['fields'], 'key');
        foreach (['title', 'tagline', 'story', 'highlight.0.title', 'highlight.1.title'] as $k) {
            $this->assertContains($k, $keys);
        }
    }

    public function test_csv_import_assigns_lines_by_handle(): void
    {
        Storage::fake('public');
        $this->brand();
        $csv = "Handle,Title,Status,Product Line,Variant Price\n"
            ."new-cuff,New Cuff,active,classic,40\n"
            ."new-hoop,New Hoop,active,Bridal,55\n";
        $id = $this->as($this->a)->post('/api/admin/products/import', ['file' => UploadedFile::fake()->createWithContent('p.csv', $csv), 'mode' => 'create'])
            ->assertCreated()->json('data.id');
        $this->as($this->a)->postJson("/api/admin/products/import/{$id}/start")->assertOk();

        $classic = ProductLine::withoutGlobalScopes()->where('handle', 'classic')->value('id');
        $this->assertSame($classic, Product::withoutGlobalScopes()->where('handle', 'new-cuff')->value('product_line_id'));
        $bridal = ProductLine::withoutGlobalScopes()->where('handle', 'bridal')->first();   // unknown line → created
        $this->assertNotNull($bridal);
        $this->assertSame($bridal->id, Product::withoutGlobalScopes()->where('handle', 'new-hoop')->value('product_line_id'));

        // Export round-trips the line handle
        $this->assertStringContainsString('Product Line', $this->as($this->a)->get('/api/admin/products/export')->streamedContent());
    }

    public function test_smart_collection_rule_by_line(): void
    {
        $this->brand();
        $c = $this->as($this->a)->postJson('/api/admin/collections', [
            'title' => 'All Aurora', 'rules' => [['field' => 'line', 'op' => 'equals', 'value' => 'aurora']],
        ])->assertCreated()->json('data');
        // The brand rule takes its series' products too
        $this->assertEqualsCanonicalizing(['Aurora Ring', 'Aurora Studs', 'Classic Band', 'Draft Pendant'], array_column($c['products'], 'title'));
    }

    public function test_ai_manager_assigns_products_to_lines_within_its_limit(): void
    {
        [$brand] = $this->brand();
        $store = Store::find($this->a['store_id']);
        app(CurrentStore::class)->set($store);
        OperatorSettings::save($store, ['enabled' => true, 'limits' => ['lines_per_day' => 3]]);
        $run = OperatorRun::create(['trigger' => 'manual', 'status' => 'running']);
        $tools = new Tools($store, $run, OperatorSettings::get($store->fresh()));

        $this->assertContains('assign_product_line', array_column($tools->definitions(), 'name'));
        $rows = $tools->call('list_products', [])['products'];
        $this->assertSame('aurora', collect($rows)->firstWhere('id', $this->p['Aurora Ring'])['product_line']);
        $this->assertNull(collect($rows)->firstWhere('id', $this->p['Loose Chain'])['product_line']);
        $this->assertSame('aurora', $tools->call('list_product_lines', [])['lines'][0]['handle']);

        // Existing line by handle: 1 unit
        $r = $tools->call('assign_product_line', ['line' => 'aurora', 'product_ids' => [$this->p['Loose Chain']], 'reason' => '同一品牌']);
        $this->assertSame('ok', $r['status']);
        $this->assertSame($brand['id'], Product::withoutGlobalScopes()->find($this->p['Loose Chain'])->product_line_id);

        // A new line: 2 units (3 - 1 = 2 left → allowed), then the limit holds
        $r = $tools->call('assign_product_line', ['line' => 'Wedding Edit', 'kind' => 'series', 'product_ids' => [$this->p['Classic Band']], 'reason' => '婚礼系列']);
        $this->assertSame('ok', $r['status']);
        $this->assertTrue($r['created']);
        $this->assertSame('wedding-edit', $r['line']);
        $this->assertSame('blocked', $tools->call('assign_product_line', ['line' => 'aurora', 'product_ids' => [$this->p['Classic Band']], 'reason' => 'x'])['status']);
        $this->assertSame(2, OperatorAction::where('tool', 'assign_product_line')->where('status', 'ok')->count());

        // Not enough left to create a line: refused, existing lines still work tomorrow
        OperatorSettings::save($store, ['limits' => ['lines_per_day' => 4]]);
        $tools = new Tools($store, $run, OperatorSettings::get($store->fresh()));
        $this->assertSame('error', $tools->call('assign_product_line', ['line' => 'Another New', 'product_ids' => [$this->p['Classic Band']], 'reason' => 'x'])['status']);
        $this->assertNull(ProductLine::withoutGlobalScopes()->where('title', 'Another New')->first());
    }
}
