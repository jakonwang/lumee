<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Themes\ThemeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/** Alternate templates (phase 3, K3): "product.gift" / "collection.bridal", their names, places, assignment and selection. */
class ThemeTemplateVariantsTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        config(['lumee.default_theme' => 'aurora']);
        $this->a = $this->register('a@example.com', 'Shop A');
        $this->b = $this->register('b@example.com', 'Shop B');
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

    private function themes(): ThemeService
    {
        return app(ThemeService::class);
    }

    private static function sec(string $id, string $type, array $settings = []): array
    {
        return ['id' => $id, 'type' => $type, 'enabled' => true, 'settings' => $settings];
    }

    public function test_variant_key_rules(): void
    {
        $this->assertSame(['product', 'gift'], ThemeService::variantKey('product.gift'));
        $this->assertSame(['collection', 'bridal-2027_x'], ThemeService::variantKey('collection.bridal-2027_x'));
        foreach (['product', 'product.', 'product.default', 'product.Gift', 'cart.x', 'page.x', 'product.-x', 'product.'.str_repeat('a', 31), 'product.a.b'] as $bad) {
            $this->assertNull(ThemeService::variantKey($bad), $bad);
        }
        $this->assertNotNull(ThemeService::variantKey('product.'.str_repeat('a', 30)));
    }

    public function test_sanitize_keeps_valid_variants_with_names_and_unique_ids(): void
    {
        $templates = [
            'product' => [self::sec('main', 'main_product')],
            'product.gift' => [self::sec('main', 'main_product'), self::sec('rt', 'rich_text', ['heading' => 'Gift note'])],
            'product.Gift' => [self::sec('x1', 'rich_text')],
            'cart.x' => [self::sec('x2', 'rich_text')],
            'product.default' => [self::sec('x3', 'rich_text')],
            'collection.bridal' => [self::sec('hero-in-collection', 'hero'), self::sec('cb', 'collection_banner')],
        ];
        for ($i = 1; $i <= 21; $i++) {
            $templates["product.v$i"] = [];
        }
        $clean = $this->themes()->sanitize('aurora', ['settings' => [], 'sections' => [self::sec('rt', 'rich_text')], 'templates' => $templates,
            'template_names' => ['product.gift' => ' <b>Gift</b> box ', 'collection.bridal' => str_repeat('n', 80), 'product.ghost' => 'No list']], checkMedia: false);

        $keys = array_keys($clean['templates']);
        $this->assertContains('product.gift', $keys);
        $this->assertContains('collection.bridal', $keys);
        foreach (['product.Gift', 'cart.x', 'product.default', 'product.v20', 'product.v21'] as $gone) {
            $this->assertNotContains($gone, $keys, $gone);   // gift + v1…v19 = 20 product variants
        }
        $this->assertContains('product.v19', $keys);

        // Same rules as the base: the fixed product info is there, a hero can't go on a collection page
        $gift = $clean['templates']['product.gift'];
        $this->assertSame(['main_product', 'rich_text'], array_column($gift, 'type'));
        $this->assertSame('main_product', $clean['templates']['product.v1'][0]['type']);
        $this->assertSame(['collection_grid', 'collection_banner'], array_column($clean['templates']['collection.bridal'], 'type'));

        // Block ids are unique across the whole config
        $ids = array_column(ThemeService::allSections($clean), 'id');
        $this->assertSame(count($ids), count(array_unique($ids)));
        $this->assertNotSame('main', $gift[0]['id']);
        $this->assertNotSame('rt', $gift[1]['id']);

        // Names: plain text, max 60, the suffix when missing, none without a list
        $names = (array) $clean['template_names'];
        $this->assertSame('Gift box', $names['product.gift']);
        $this->assertSame(str_repeat('n', 60), $names['collection.bridal']);
        $this->assertSame('v3', $names['product.v3']);
        $this->assertArrayNotHasKey('product.ghost', $names);
        $this->assertSame(json_encode($clean), json_encode($this->themes()->sanitize('aurora', json_decode(json_encode($clean), true), checkMedia: false)));   // idempotent

        // A config without variants: template_names is an empty object
        $plain = $this->themes()->sanitize('aurora', ['settings' => [], 'sections' => []], checkMedia: false);
        $this->assertSame('{}', json_encode($plain['template_names']));
        $this->assertSame('{}', json_encode($this->themes()->defaults('maison')['template_names']));
    }

    public function test_put_and_get_round_trip_with_places_and_preview_links(): void
    {
        $this->as()->postJson('/api/admin/products', ['title' => 'Plain Ring', 'price' => 10, 'inventory' => 5, 'status' => 'active'])->assertCreated();
        $giftId = $this->as()->postJson('/api/admin/products', ['title' => 'Gift Box Set', 'price' => 20, 'inventory' => 5, 'status' => 'active', 'template_suffix' => 'gift'])
            ->assertCreated()->json('data.id');
        $d = $this->as()->getJson('/api/admin/theme')->assertOk()->json();
        $c = $d['config'];
        $c['templates']['product.gift'] = [self::sec('gift-note', 'rich_text', ['heading' => 'Wrapped by hand'])];
        $c['templates']['product.default'] = [self::sec('nope', 'rich_text')];
        $c['template_names'] = ['product.gift' => 'Gift box'];
        $res = $this->as()->putJson('/api/admin/theme', $c)->assertOk()->json();

        $this->assertSame(['main_product', 'rich_text'], array_column($res['config']['templates']['product.gift'], 'type'));
        $this->assertArrayNotHasKey('product.default', $res['config']['templates']);
        $this->assertSame(['product.gift' => 'Gift box'], $res['config']['template_names']);

        // A save without template_names keeps the draft's
        unset($c['template_names']);
        $again = $this->as()->putJson('/api/admin/theme', $c)->assertOk()->json();
        $this->assertSame(['product.gift' => 'Gift box'], $again['config']['template_names']);

        $places = collect($again['places'])->keyBy('key');
        $this->assertNull($places['home']['variant']);
        $this->assertStringEndsWith('&_template=default', $places['product']['preview_url']);
        $this->assertStringEndsWith('&_template=default', $places['collection']['preview_url']);
        $v = $places['product.gift'];
        $this->assertSame(['base' => 'product', 'suffix' => 'gift', 'name' => 'Gift box'], $v['variant']);
        $this->assertSame('product', $v['place']);
        $this->assertSame('商品页 · Gift box', $v['label']);   // admin language (en.json has "Product page · :name")
        $handle = \App\Models\Product::withoutGlobalScopes()->find($giftId)->handle;
        $this->assertStringContainsString('/products/'.$handle.'?_preview=', $v['preview_url']);
        $this->assertStringEndsWith('&_template=gift', $v['preview_url']);
        $keys = $places->keys()->all();
        $this->assertSame(array_search('product', $keys) + 1, array_search('product.gift', $keys));   // right after its base

        // The design check reads the variant (its blocks are named with it)
        $this->as()->getJson('/api/admin/theme/check')->assertOk();
        $this->assertSame('商品页 · Gift box', \App\Themes\DesignCheck::variantLabel(['product', 'gift'], $again['config']));
        $this->assertSame('分类页 · bridal', \App\Themes\DesignCheck::variantLabel(['collection', 'bridal'], $again['config']));

        // Deleting the variant: both keys go
        unset($c['templates']['product.gift']);
        $c['template_names'] = ['product.gift' => 'Gift box'];
        $gone = $this->as()->putJson('/api/admin/theme', $c)->assertOk()->json();
        $this->assertArrayNotHasKey('product.gift', $gone['config']['templates']);
        $this->assertSame([], (array) $gone['config']['template_names']);
    }

    public function test_template_variants_endpoint_lists_draft_and_published_with_counts(): void
    {
        $d = $this->as()->getJson('/api/admin/theme')->assertOk()->json();
        $c = $d['config'];
        $c['templates']['product.gift'] = [];
        $c['template_names'] = ['product.gift' => 'Gift box'];
        $this->as()->putJson('/api/admin/theme', $c)->assertOk();
        $this->as()->postJson('/api/admin/theme/publish')->assertOk();
        $c['templates']['collection.bridal'] = [];
        $this->as()->putJson('/api/admin/theme', $c)->assertOk();

        $this->as()->postJson('/api/admin/products', ['title' => 'A', 'price' => 10, 'template_suffix' => 'gift'])->assertCreated();
        $this->as()->postJson('/api/admin/products', ['title' => 'B', 'price' => 10, 'template_suffix' => 'gift'])->assertCreated();
        $this->as()->postJson('/api/admin/collections', ['title' => 'Bridal', 'template_suffix' => 'bridal'])->assertCreated();
        $this->as($this->b)->postJson('/api/admin/products', ['title' => 'Other store', 'price' => 10, 'template_suffix' => 'gift'])->assertCreated();

        $data = $this->as()->getJson('/api/admin/theme/template-variants')->assertOk()->json('data');
        $this->assertSame([['suffix' => 'gift', 'name' => 'Gift box', 'published' => true, 'count' => 2]], $data['product']);
        $this->assertSame([['suffix' => 'bridal', 'name' => 'bridal', 'published' => false, 'count' => 1]], $data['collection']);
        $this->assertSame(['product' => [], 'collection' => []], $this->as($this->b)->getJson('/api/admin/theme/template-variants')->assertOk()->json('data'));
    }

    public function test_products_and_collections_read_and_write_template_suffix(): void
    {
        $id = $this->as()->postJson('/api/admin/products', ['title' => 'Ring', 'price' => 10, 'template_suffix' => 'gift'])->assertCreated()->json('data.id');
        $this->assertSame('gift', $this->as()->getJson("/api/admin/products/$id")->assertOk()->json('data.template_suffix'));
        $this->as()->putJson("/api/admin/products/$id", ['template_suffix' => null])->assertOk();
        $this->assertNull($this->as()->getJson("/api/admin/products/$id")->json('data.template_suffix'));
        foreach (['Gift', 'default', '-x', str_repeat('a', 31), 'a b', 5] as $bad) {
            $this->as()->putJson("/api/admin/products/$id", ['template_suffix' => $bad])->assertStatus(422);
        }

        $cid = $this->as()->postJson('/api/admin/collections', ['title' => 'Bridal', 'template_suffix' => 'bridal'])->assertCreated()->json('data.id');
        $this->assertSame('bridal', $this->as()->getJson("/api/admin/collections/$cid")->assertOk()->json('data.template_suffix'));
        $this->as()->putJson("/api/admin/collections/$cid", ['title' => 'Bridal', 'template_suffix' => 'default'])->assertStatus(422);
        $this->as()->putJson("/api/admin/collections/$cid", ['title' => 'Bridal', 'template_suffix' => null])->assertOk();
        $this->assertNull($this->as()->getJson("/api/admin/collections/$cid")->json('data.template_suffix'));
    }

    public function test_context_picks_the_variant_with_fallback_and_preview_override(): void
    {
        $this->as()->getJson('/api/admin/theme')->assertOk();
        $store = Store::findOrFail($this->a['store_id']);
        $row = $this->themes()->liveRow($store);
        $config = $this->themes()->defaults('aurora');
        $config['templates']['product.gift'] = [self::sec('gift-main', 'main_product'), self::sec('gift-note', 'rich_text', ['heading' => 'Wrapped'])];
        $config['template_names'] = ['product.gift' => 'Gift box'];
        $row->forceFill(['draft' => $config, 'published' => $config, 'published_at' => now()])->save();

        $types = fn (array $list) => array_column($list, 'type');
        $base = $types($this->themes()->defaults('aurora')['templates']['product']);

        $live = $this->themes()->resolve($store);
        $this->assertSame(['main_product', 'rich_text'], $types($live->templateSections('product', 'gift')));
        $this->assertSame($base, $types($live->templateSections('product', 'missing')));   // not in the theme: the base template
        $this->assertSame($base, $types($live->templateSections('product')));
        $this->assertSame($base, $types($live->templateSections('product', 'Bad.Key')));

        // Shoppers can't pick a template with the query
        $this->app->instance('request', Request::create('/products/x?_template=gift'));
        $this->assertSame($base, $types($this->themes()->resolve($store)->templateSections('product')));

        // The editor preview can: a suffix shows that variant, "default" the base
        $preview = $this->themes()->resolve($store, preview: true);
        $this->assertSame(['main_product', 'rich_text'], $types($preview->templateSections('product')));
        $this->app->instance('request', Request::create('/products/x?_template=default'));
        $this->assertSame($base, $types($preview->templateSections('product', 'gift')));
        $this->app->instance('request', Request::create('/products/x?_template=../etc'));
        $this->assertSame(['main_product', 'rich_text'], $types($preview->templateSections('product', 'gift')));
    }

    public function test_variants_survive_export_and_import_and_markets_keep_base_names(): void
    {
        $d = $this->as()->getJson('/api/admin/theme')->assertOk()->json();
        $c = $d['config'];
        $c['templates']['collection.bridal'] = [self::sec('bridal-banner', 'collection_banner')];
        $c['template_names'] = ['collection.bridal' => 'Bridal'];
        $this->as()->putJson('/api/admin/theme', $c)->assertOk();

        $store = Store::findOrFail($this->a['store_id']);
        $row = $this->themes()->liveRow($store);
        $markets = app(\App\Themes\MarketThemes::class);
        $applied = $markets->apply($markets->base($row, true), ['settings' => [], 'section_overrides' => ['bridal-banner' => ['enabled' => false]], 'sections' => null]);
        $this->assertSame(['collection.bridal' => 'Bridal'], (array) $applied['template_names']);
        $this->assertFalse(collect($applied['templates']['collection.bridal'])->firstWhere('id', 'bridal-banner')['enabled']);

        app(\App\Tenancy\CurrentStore::class)->set($store);
        $path = app(\App\Themes\ThemePackage::class)->export($row);
        $zip = new \ZipArchive;
        $zip->open($path);
        $pkg = json_decode($zip->getFromName('theme.json'), true);
        $zip->close();
        $this->assertSame(['collection.bridal' => 'Bridal'], $pkg['config']['template_names']);
        $this->assertArrayHasKey('collection.bridal', $pkg['config']['templates']);
        @unlink($path);
    }
}
