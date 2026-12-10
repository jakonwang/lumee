<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ShippingRate;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Cart drawer (/cart.json, add / update as JSON) and quick add on product cards. */
class StorefrontCartDrawerTest extends TestCase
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

    private function variant(int $product): int
    {
        return Product::withoutGlobalScopes()->findOrFail($product)->variants()->value('id');
    }

    /** Free shipping from $100 (the only free rate). */
    private function freeShippingFrom(int $cents): void
    {
        $any = ShippingRate::withoutGlobalScope('store')->where('store_id', $this->a['store_id'])->firstOrFail();
        ShippingRate::withoutGlobalScope('store')->where('store_id', $this->a['store_id'])->where('price', 0)->delete();
        ShippingRate::withoutGlobalScope('store')->forceCreate(['store_id' => $this->a['store_id'], 'zone_id' => $any->zone_id, 'name' => 'Free', 'price' => 0, 'min_subtotal' => $cents, 'position' => 9]);
    }

    private function settings(array $settings): void
    {
        $d = $this->as()->getJson('/api/admin/theme')->assertOk()->json();
        $c = $d['config'];
        $c['settings'] = array_replace_recursive($c['settings'], $settings);
        $this->as()->putJson('/api/admin/theme', [...$c, 'id' => $d['id']])->assertOk();
        $this->as()->postJson('/api/admin/theme/publish', ['id' => $d['id']])->assertOk();
    }

    public function test_cart_json_add_and_update_answer_json_or_redirect(): void
    {
        $ring = $this->variant($this->product(['title' => 'Rose Ring']));
        $this->freeShippingFrom(10000);

        // An empty bag
        $empty = $this->front()->getJson(self::HOST.'/cart.json')->assertOk()
            ->assertJson(['items' => [], 'count' => 0, 'subtotal_cents' => 0, 'free_shipping' => null, 'checkout_url' => '/checkout']);
        $this->assertStringContainsString('no-store', (string) $empty->headers->get('Cache-Control'));

        // Added as JSON: the bag comes back
        $res = $this->front()->postJson(self::HOST.'/cart/add', ['variant_id' => $ring, 'quantity' => 1])->assertOk()
            ->assertJsonPath('count', 1)->assertJsonPath('items.0.title', 'Rose Ring')->assertJsonPath('items.0.variant_id', $ring)
            ->assertJsonPath('items.0.quantity', 1)->assertJsonPath('items.0.price', '$50.00')->assertJsonPath('items.0.line_total', '$50.00')
            ->assertJsonPath('items.0.url', '/products/rose-ring')->assertJsonPath('subtotal', '$50.00')->assertJsonPath('subtotal_cents', 5000)
            ->assertJsonPath('free_shipping.threshold', '$100.00')->assertJsonPath('free_shipping.remaining', '$50.00')->assertJsonPath('free_shipping.progress', 50)
            ->assertJsonPath('added.id', $ring);
        $this->assertSame(['items', 'count', 'subtotal', 'subtotal_cents', 'free_shipping', 'checkout_url'], array_slice(array_keys($res->json()), 0, 6));
        $this->assertSame(['id', 'variant_id', 'title', 'variant_title', 'image', 'quantity', 'price', 'line_total', 'url'], array_keys($res->json('items.0')));
        $cart = $res->getCookie('lumee_cart', false)->getValue();

        $json = $this->front()->withCredentials()->withUnencryptedCookie('lumee_cart', $cart)->getJson(self::HOST.'/cart.json')->assertOk()->assertJsonPath('count', 1)->json();
        $item = $json['items'][0]['id'];

        // Quantity up as JSON: free shipping unlocked
        $this->front()->withCredentials()->withUnencryptedCookie('lumee_cart', $cart)->postJson(self::HOST."/cart/items/$item", ['quantity' => 2])->assertOk()
            ->assertJsonPath('count', 2)->assertJsonPath('subtotal', '$100.00')->assertJsonPath('free_shipping.progress', 100)
            ->assertJsonPath('free_shipping.unlocked', true)->assertJsonPath('free_shipping.remaining', null);
        // Validation errors are JSON too
        $this->front()->withCredentials()->withUnencryptedCookie('lumee_cart', $cart)->postJson(self::HOST."/cart/items/$item", ['quantity' => -1])->assertStatus(422)->assertJsonValidationErrors('quantity');
        $this->front()->withCredentials()->withUnencryptedCookie('lumee_cart', $cart)->postJson(self::HOST.'/cart/add', [])->assertStatus(422)->assertJsonValidationErrors('variant_id');
        // Remove
        $this->front()->withCredentials()->withUnencryptedCookie('lumee_cart', $cart)->postJson(self::HOST."/cart/items/$item", ['quantity' => 0])->assertOk()->assertJsonPath('count', 0)->assertJsonPath('items', []);

        // A normal form post still redirects to the bag
        $this->front()->withUnencryptedCookie('lumee_cart', $cart)->post(self::HOST.'/cart/add', ['variant_id' => $ring, 'quantity' => 1])->assertRedirect('/cart');
        $item = $this->front()->withCredentials()->withUnencryptedCookie('lumee_cart', $cart)->getJson(self::HOST.'/cart.json')->json('items.0.id');
        $this->front()->withUnencryptedCookie('lumee_cart', $cart)->post(self::HOST."/cart/items/$item", ['quantity' => 3])->assertRedirect('/cart');
    }

    public function test_drawer_markup_only_when_the_cart_type_is_drawer(): void
    {
        $this->product(['title' => 'Rose Ring']);
        $html = $this->front()->get(self::HOST.'/')->assertOk()->getContent();
        $this->assertStringNotContainsString('id="cart-drawer"', $html);
        $this->assertStringNotContainsString('data-cart-open', $html);

        $this->settings(['cart' => ['type' => 'drawer', 'free_shipping_bar' => true]]);
        $html = $this->front()->get(self::HOST.'/')->assertOk()->getContent();
        $this->assertStringContainsString('<aside class="cart-drawer" id="cart-drawer" role="dialog" aria-modal="true" aria-labelledby="cd-title" hidden', $html);
        $this->assertStringContainsString('data-url="/cart.json"', $html);
        $this->assertMatchesRegularExpression('~<a class="bag" href="/cart" data-bag aria-label="[^"]+" data-cart-open aria-controls="cart-drawer">~', $html);   // still a link without JS
        $this->assertDoesNotMatchRegularExpression('/\p{sc=Han}/u', $html);
        // The cart page itself is unchanged
        $this->front()->get(self::HOST.'/cart')->assertOk()->assertSee('Your bag');
    }

    public function test_quick_add_buttons_and_the_option_picker_fragment(): void
    {
        $this->product(['title' => 'Rose Ring']);
        $this->product(['title' => 'Sold Out Studs', 'inventory' => 0]);
        $this->as()->postJson('/api/admin/products', [
            'title' => 'Butterfly Necklace', 'status' => 'active',
            'options' => [['name' => 'Material', 'values' => ['Gold', 'Silver']]],
            'variants' => [['options' => ['Material' => 'Gold'], 'price' => 129, 'inventory' => 0], ['options' => ['Material' => 'Silver'], 'price' => 99, 'inventory' => 3]],
        ])->assertCreated();

        $grid = fn () => $this->front()->get(self::HOST.'/collections/all')->assertOk()->getContent();
        $this->assertStringNotContainsString('qa-btn', $grid());   // off by default

        $this->settings(['cards' => ['quick_add' => true]]);
        $html = $grid();
        $this->assertMatchesRegularExpression('~<button type="button" class="qa-btn\s*" data-qa-variant="\d+" aria-label="Add Rose Ring to bag">Quick add</button>~', $html);
        $this->assertStringContainsString('data-qa-url="/products/butterfly-necklace/quick-add" aria-haspopup="dialog"', $html);
        $this->assertStringNotContainsString('Add Sold Out Studs to bag', $html);   // nothing to add
        $this->assertSame(2, substr_count($html, 'class="qa-btn'));

        $res = $this->front()->get(self::HOST.'/products/butterfly-necklace/quick-add')->assertOk();
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        $this->assertStringStartsWith('text/html', (string) $res->headers->get('Content-Type'));
        $frag = $res->getContent();
        $this->assertStringNotContainsString('<html', $frag);
        $this->assertStringContainsString('<h2 class="display qa-title" id="qa-title">Butterfly Necklace</h2>', $frag);
        $this->assertStringContainsString('<form method="post" action="/cart/add" class="qa-form" data-no-drawer>', $frag);
        $this->assertMatchesRegularExpression('~name="variant_id" value="\d+" data-price="\$129.00"\s+disabled~', $frag);   // gold is sold out
        $this->assertMatchesRegularExpression('~name="variant_id" value="\d+" data-price="\$99.00"\s+checked~', $frag);
        $this->assertStringContainsString('<div class="qa-price" data-qa-price>$99.00</div>', $frag);
        $this->assertDoesNotMatchRegularExpression('/\p{sc=Han}/u', $frag);
        $this->front()->get(self::HOST.'/products/nope/quick-add')->assertNotFound();

    }
}
