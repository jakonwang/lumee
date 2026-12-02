<?php

namespace Tests\Feature;

use App\Models\OperatorRun;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\Store;
use App\Operator\OperatorSettings;
use App\Operator\Tools;
use App\Promotions\Bundles;
use App\Tenancy\CurrentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 组合套装: suggested pairs, the AI manager's bundle tool and the product page's "Complete the set". */
class BundlesTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://shop.lumee.localhost';

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
    }

    private function as(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json']);
    }

    private function store(): Store
    {
        $s = Store::find($this->a['store_id']);
        app(CurrentStore::class)->set($s);

        return $s;
    }

    private function product(string $title, string $type, float $price, ?float $cost): Product
    {
        $id = $this->as()->postJson('/api/admin/products', ['title' => $title, 'product_type' => $type, 'price' => $price, 'inventory' => 5, 'status' => 'active'])->assertCreated()->json('data.id');
        ProductVariant::withoutGlobalScopes()->where('product_id', $id)->update(['cost' => $cost === null ? null : (int) round($cost * 100)]);

        return Product::withoutGlobalScopes()->find($id);
    }

    public function test_suggestions_pair_different_kinds_at_similar_prices_within_the_margin_floor(): void
    {
        $studs = $this->product('Pearl Studs', 'Earrings', 40, 8);
        $chain = $this->product('Pearl Necklace', 'Necklaces', 50, 10);
        $this->product('Gold Hoops', 'Earrings', 45, 9);              // same kind as the studs: not paired with them
        $this->product('Diamond Ring', 'Rings', 500, 100);            // far dearer: not paired
        $this->product('Mystery Bracelet', 'Bracelets', 45, null);   // no cost: can't check the margin
        $thin = $this->product('Thin Margin Anklet', 'Anklets', 42, 26);   // 38% margin: under the 40% floor even before a discount

        $s = app(Bundles::class)->suggest($this->store(), 10);
        $pairs = array_map(fn ($x) => $x['product_ids'], $s);
        $this->assertContains([$studs->id, $chain->id], $pairs);
        $best = $s[0];
        $this->assertSame(15, collect($s)->firstWhere('product_ids', [$studs->id, $chain->id])['percent']);   // 80% margin leaves room for 15%
        $this->assertSame(76.5, collect($s)->firstWhere('product_ids', [$studs->id, $chain->id])['set_price_after']);   // $90 − 15%
        foreach ($s as $x) {
            $this->assertNotContains($thin->id, $x['product_ids']);
            $this->assertGreaterThanOrEqual(40, $x['margin_after_pct']);
        }
        $this->assertNotContains(true, array_map(fn ($x) => count(array_intersect($x['titles'], ['Pearl Studs', 'Gold Hoops'])) === 2, $s));
        $this->assertNotEmpty($best['reason']);
    }

    public function test_the_ai_manager_creates_a_bundle_the_product_page_shows(): void
    {
        $studs = $this->product('Pearl Studs', 'Earrings', 40, 8);
        $chain = $this->product('Pearl Necklace', 'Necklaces', 50, 10);
        $store = $this->store();
        OperatorSettings::save($store, ['areas' => ['promotions' => true], 'permissions' => ['create_bundle' => 'auto']]);
        $tools = new Tools($store->fresh(), OperatorRun::create(['trigger' => 'manual', 'status' => 'running']), OperatorSettings::get($store->fresh()));

        $this->assertSame([$studs->id, $chain->id], $tools->call('suggest_bundles', [])['bundles'][0]['product_ids']);
        $this->assertSame('error', $tools->call('create_bundle', ['product_ids' => [$studs->id, $chain->id], 'percent' => 50, 'reason' => 'x'])['status']);   // over the 30% maximum
        $r = $tools->call('create_bundle', ['product_ids' => [$studs->id, $chain->id], 'percent' => 15, 'title' => 'The Pearl Set', 'reason' => '同系列，提高客单价']);
        $this->assertSame('ok', $r['status']);
        $p = Promotion::where('type', 'bundle')->firstOrFail();
        $this->assertSame([15, [$studs->id, $chain->id]], [(int) $p->config['value'], $p->config['product_ids']]);
        $this->assertTrue($p->ends_at->lte(now()->addDays(Bundles::MAX_DAYS)));
        $this->assertSame('error', $tools->call('create_bundle', ['product_ids' => [$chain->id, $studs->id], 'percent' => 10, 'reason' => 'x'])['status']);   // the same set again

        // The product page leads with the set, says what it saves, and adds both in one click
        $page = $this->get(self::HOST.'/products/'.$studs->handle)->assertOk();
        $page->assertSee('Complete the set')->assertSee('Buy them together and save 15% on the set.')->assertSee('Add the set to bag')->assertSee('Pearl Necklace');
        $html = $page->getContent();
        $this->assertStringContainsString('name="variant_ids[]" value="'.$studs->variants()->value('id').'"', $html);   // this product goes in too
        $this->assertStringContainsString('name="variant_ids[]" value="'.$chain->variants()->value('id').'"', $html);
    }
}
