<?php

namespace Tests\Feature;

use App\Collect\Item;
use App\Collect\Publisher;
use App\Content\BrandKit;
use App\Goals\BrandHealth;
use App\LeadFinder\LeadAi;
use App\Models\CollectedItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Operator\Operator;
use App\Operator\OperatorSettings;
use App\Tenancy\CurrentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 品牌化: focus categories and price band, the AI brand draft, outreach identity and brand health. */
class BrandFocusTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Aurora'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
    }

    private function as(): static
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json']);
    }

    private function store(): Store
    {
        $s = Store::find($this->a['store_id']);
        app(CurrentStore::class)->set($s);

        return $s;
    }

    private function publish(string $title, ?string $type, int $price): Product
    {
        static $n = 0;
        $n++;
        $item = CollectedItem::withoutGlobalScope('store')->forceCreate([
            'store_id' => $this->a['store_id'], 'url' => "https://x.example.com/p/{$n}", 'url_hash' => sha1("x{$n}"), 'platform' => 'page', 'status' => 'ready',
            'data' => Item::normalize(['title' => $title, 'product_type' => $type, 'currency' => 'USD', 'variants' => [['options' => [], 'cost' => (int) ($price * 0.25), 'price' => $price]]]),
        ]);

        return app(Publisher::class)->publish($item, ['status' => 'active'])->fresh();
    }

    public function test_products_outside_the_focus_categories_or_price_band_are_kept_as_drafts(): void
    {
        $store = $this->store();
        $this->as()->getJson('/api/admin/content/brand-kit')->assertOk()->assertJsonPath('data.categories', []);
        $kit = $this->as()->getJson('/api/admin/content/brand-kit')->json('data');
        $this->as()->putJson('/api/admin/content/brand-kit', [...$kit, 'categories' => ['necklace', 'earring'], 'price_min' => 25, 'price_max' => 70])
            ->assertOk()->assertJsonPath('data.categories', ['necklace', 'earring'])->assertJsonPath('data.price_max', 70);
        $store->refresh();

        $this->assertSame('active', $this->publish('Freshwater Pearl Necklace', null, 3999)->status);           // title matches
        $this->assertSame('active', $this->publish('Gold Hoops', 'Earrings', 2999)->status);                    // product type matches
        $this->assertSame('draft', $this->publish('Phone Case', 'Accessories', 2999)->status);                 // another category
        $this->assertStringContainsString('necklace', (string) CollectedItem::withoutGlobalScope('store')->latest('id')->value('error'));
        $this->assertSame('draft', $this->publish('Tiny Necklace', null, 999)->status);                        // under the price band
        $this->assertStringContainsString('9.99', (string) CollectedItem::withoutGlobalScope('store')->latest('id')->value('error'));

        // The AI manager knows the focus
        $facts = app(Operator::class)->snapshot($store, OperatorSettings::get($store));
        $this->assertStringContainsString('"brand_focus"', $facts);
        $this->assertStringContainsString('necklace', $facts);

        // Brand health: both products on sale fit the focus (the misfits stayed drafts)
        $focus = app(BrandHealth::class)->measure($store)['focus'];
        $this->assertSame(100.0, $focus['value']);
        $this->assertTrue($focus['ok']);
    }

    public function test_ai_brand_draft_fills_the_form_without_saving_and_outreach_never_claims_a_factory(): void
    {
        $store = $this->store();
        $this->as()->postJson('/api/admin/content/brand-kit/draft')->assertJsonValidationErrors('ai');   // no AI key

        $seen = [];
        $this->app->instance(LeadAi::class, new class($seen) extends LeadAi
        {
            public function __construct(public array &$seen) {}

            public function json(Store $store, string $prompt, array $schema, string $effort, int $maxTokens, array $images = [], ?string $model = null, string $feature = 'other'): array
            {
                $this->seen[] = [$prompt, $feature];

                return ['positioning' => '给都市女性的日常叠戴银饰', 'audience' => '25–40 岁女性', 'voice' => '温暖、简洁', 'banned_words' => ['cheap', 'wholesale', 'cheap'],
                    'title_pattern' => '[Series] [Item] – [Material]', 'categories' => ['Necklace', 'earring', 'ring'], 'price_min' => 69, 'price_max' => 29, 'why' => '项链和耳饰毛利高、运费低。'];
            }
        });
        config(['services.anthropic.key' => 'test-key']);
        $d = $this->as()->postJson('/api/admin/content/brand-kit/draft')->assertOk()->json('data');
        $this->assertSame(['necklace', 'earring'], $d['categories']);   // at most two, lowercase
        $this->assertSame([29.0, 69.0], [(float) $d['price_min'], (float) $d['price_max']]);   // a reversed band is put right
        $this->assertSame(['cheap', 'wholesale'], $d['banned_words']);
        $this->assertSame('brand_kit', $seen[0][1]);
        $this->assertSame('', BrandKit::for($store->fresh())->all()['positioning']);   // a proposal only

        // Outreach speaks as the brand, never as a factory
        BrandKit::for($store)->save(['positioning' => '给都市女性的日常叠戴银饰']);
        $who = LeadAi::identity($store->fresh(), ['company' => 'Aurora Jewelry']);
        $this->assertSame('We are Aurora Jewelry (给都市女性的日常叠戴银饰)', $who);
        $this->assertStringNotContainsStringIgnoringCase('manufacturer', $who);
    }

    public function test_brand_health_counts_repeat_orders_and_organic_visits(): void
    {
        $store = $this->store();
        $customer = DB::table('customers')->insertGetId(['store_id' => $store->id, 'email' => 'c@x.test', 'created_at' => now(), 'updated_at' => now()]);
        for ($i = 0; $i < 20; $i++) {
            Order::withoutGlobalScope('store')->forceCreate(['store_id' => $store->id, 'number' => 3000 + $i, 'token' => bin2hex(random_bytes(16)), 'email' => "o{$i}@x.test",
                'customer_id' => $i < 5 ? $customer : null, 'shipping_address' => ['country' => 'US'], 'payment_gateway' => 'manual', 'currency' => 'USD',
                'subtotal' => 1000, 'total' => 1000, 'financial_status' => 'paid', 'fulfillment_status' => 'unfulfilled']);
        }
        // 15 more first-time customers so there are 20 orders with a customer
        for ($i = 0; $i < 15; $i++) {
            $c = DB::table('customers')->insertGetId(['store_id' => $store->id, 'email' => "n{$i}@x.test", 'created_at' => now(), 'updated_at' => now()]);
            Order::withoutGlobalScope('store')->where('number', 3005 + $i)->update(['customer_id' => $c]);
        }
        $rows = [];
        for ($i = 0; $i < 100; $i++) {
            $rows[] = ['store_id' => $store->id, 'token' => sprintf('%036d', $i), 'visitor' => sprintf('%036d', $i), 'source' => $i < 30 ? 'paid' : 'search',
                'started_at' => now(), 'last_seen_at' => now()];
        }
        DB::table('analytics_sessions')->insert($rows);

        $m = app(BrandHealth::class)->measure($store);
        $this->assertSame(20.0, $m['repeat']['value']);   // 4 of 20 orders came from a returning customer
        $this->assertTrue($m['repeat']['ok']);
        $this->assertSame(70.0, $m['organic']['value']);
        $this->assertNull($m['rating']['value']);        // no reviews yet
        $this->assertFalse($m['focus']['set']);
        $this->assertContains('focus', array_column(app(BrandHealth::class)->advice($m), 'code'));
    }
}
