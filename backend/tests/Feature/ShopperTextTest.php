<?php

namespace Tests\Feature;

use App\I18n\ShopperText;
use App\LeadFinder\LeadAi;
use App\Models\Page;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Ops\Doctor;
use App\Tenancy\CurrentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Tests\TestCase;

/** Storefronts never show Chinese: what merchants type or collect is translated into the store's language after saving. */
class ShopperTextTest extends TestCase
{
    use RefreshDatabase;

    private const DICT = [
        '复古珍珠耳环' => 'Vintage Pearl Earrings', '<p>精致手工打造</p>' => '<p>Finely handmade</p>',
        '颜色' => 'Color', '红色' => 'Red', '白色' => 'White', '尺码' => 'Size', '均码' => 'One size',
        '红色 / 均码' => 'Red / One size', '白色 / 均码' => 'White / One size', '关于我们' => 'About us', '我们的故事' => 'Our story',
    ];

    private array $a;

    public int $aiCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
    }

    private function as(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json']);
    }

    /** Claude answers from DICT, by index, as the real call does. */
    private function fakeAi(): void
    {
        config(['services.anthropic.key' => 'test-key']);
        $this->mock(LeadAi::class, fn ($m) => $m->shouldReceive('json')->andReturnUsing(function (Store $store, string $prompt) {
            $this->aiCalls++;
            $this->assertStringContainsString('into English', $prompt);
            $items = json_decode(substr($prompt, strrpos($prompt, "\n[") + 1), true);

            return ['items' => array_map(fn ($i) => ['i' => $i['i'], 'text' => self::DICT[$i['text']] ?? 'EN '.$i['i']], $items)];
        }));
    }

    private function chineseProduct(): int
    {
        return $this->as()->postJson('/api/admin/products', [
            'title' => '复古珍珠耳环', 'description' => '<p>精致手工打造</p>', 'status' => 'active',
            'options' => [['name' => '颜色', 'values' => ['红色', '白色']], ['name' => '尺码', 'values' => ['均码']]],
            'variants' => [['options' => ['颜色' => '红色', '尺码' => '均码'], 'price' => 20], ['options' => ['颜色' => '白色', '尺码' => '均码'], 'price' => 20]],
        ])->assertCreated()->json('data.id');
    }

    public function test_a_chinese_product_is_translated_with_its_options_and_variants(): void
    {
        $this->fakeAi();
        $id = $this->chineseProduct();

        $p = Product::withoutGlobalScope('store')->with('options', 'variants')->find($id);
        $this->assertSame('Vintage Pearl Earrings', $p->title);
        $this->assertSame('<p>Finely handmade</p>', $p->description);
        $this->assertSame(['Color', 'Size'], $p->options->pluck('name')->all());
        $this->assertSame(['Red', 'White'], $p->options[0]->values);
        $this->assertSame(['Color' => 'Red', 'Size' => 'One size'], $p->variants[0]->options);
        $this->assertSame('White / One size', $p->variants[1]->title);
        $this->assertGreaterThan(0, $this->aiCalls);

        // Saving it again (now Chinese-free) costs nothing
        $calls = $this->aiCalls;
        $this->as()->putJson("/api/admin/products/{$id}", ['title' => 'Vintage Pearl Earrings – Gold'])->assertOk();
        $this->assertSame($calls, $this->aiCalls);

        // The storefront shows the English product
        $this->get('http://shop-a.lumee.localhost/products/'.$p->handle)
            ->assertOk()->assertDontSee('耳环')->assertSee('Vintage Pearl Earrings');
    }

    public function test_pages_are_translated_too(): void
    {
        $this->fakeAi();
        $store = Store::find($this->a['store_id']);
        app(CurrentStore::class)->set($store);
        $page = Page::create(['title' => '关于我们', 'handle' => 'about', 'body' => '我们的故事', 'published' => true]);
        app(ShopperText::class)->fix($store, 'page', $page->id);

        $page->refresh();
        $this->assertSame('About us', $page->title);
        $this->assertSame('Our story', $page->body);
    }

    public function test_without_ai_nothing_changes_and_the_self_check_says_so(): void
    {
        config(['services.anthropic.key' => null]);
        $id = $this->chineseProduct();
        $this->assertSame('复古珍珠耳环', Product::withoutGlobalScope('store')->find($id)->title);

        $store = Store::find($this->a['store_id']);
        app(CurrentStore::class)->set($store);
        $issue = collect(app(Doctor::class)->run($store)['issues'])->firstWhere('code', 'chinese_text');
        $this->assertSame('critical', $issue['level']);
    }

    public function test_japanese_text_is_not_mistaken_for_chinese(): void
    {
        $this->assertFalse(ShopperText::needs('真珠のイヤリング', 'ja'));
        $this->assertTrue(ShopperText::needs('珍珠耳环', 'ja'));
        $this->assertTrue(ShopperText::needs(['seo' => ['title' => '耳环']], 'en'));
        $this->assertFalse(ShopperText::needs('Pearl earrings', 'en'));
    }

    public function test_storefront_messages_without_a_line_in_the_shoppers_language_fall_back_to_english(): void
    {
        App::setLocale('de');
        $this->assertSame('Request failed, please try again', __('请求失败，请稍后再试'));
        App::setLocale('zh_CN');
        $this->assertSame('请求失败，请稍后再试', __('请求失败，请稍后再试'));
    }

    public function test_variant_options_follow_option_values_that_translate_alike(): void
    {
        $this->fakeAi();
        $this->mock(LeadAi::class, fn ($m) => $m->shouldReceive('json')->andReturnUsing(function (Store $s, string $prompt) {
            $items = json_decode(substr($prompt, strrpos($prompt, "\n[") + 1), true);

            return ['items' => array_map(fn ($i) => ['i' => $i['i'], 'text' => ['颜色' => 'Color', '红色' => 'Red', '大红' => 'Red'][$i['text']] ?? 'Red'], $items)];
        }));
        $id = $this->as()->postJson('/api/admin/products', [
            'title' => 'Scarf', 'status' => 'active',
            'options' => [['name' => '颜色', 'values' => ['红色', '大红']]],
            'variants' => [['options' => ['颜色' => '红色'], 'price' => 10], ['options' => ['颜色' => '大红'], 'price' => 10]],
        ])->assertCreated()->json('data.id');

        $variants = ProductVariant::withoutGlobalScope('store')->where('product_id', $id)->orderBy('id')->get();
        $values = $variants->map(fn ($v) => $v->options['Color'])->all();
        $this->assertCount(2, array_unique($values));   // still two distinct variants
    }
}
