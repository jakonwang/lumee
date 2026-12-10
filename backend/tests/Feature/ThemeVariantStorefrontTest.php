<?php

namespace Tests\Feature;

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 3 storefront: alternate templates ("product.gift", "collection.lookbook"). A product / collection assigned to
 * a variant renders that variant's blocks; an unknown variant falls back to the default template; in the editor
 * preview (valid token only) "?_template=" picks the template instead.
 */
class ThemeVariantStorefrontTest extends TestCase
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

    private function page(string $path): string
    {
        $html = $this->front()->get(self::HOST.$path)->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/\p{sc=Han}/u', $html, "Chinese on $path");

        return $html;
    }

    private function product(string $title, ?string $suffix = null): void
    {
        $this->as()->postJson('/api/admin/products', ['title' => $title, 'price' => 50, 'inventory' => 20, 'status' => 'active',
            ...($suffix !== null ? ['template_suffix' => $suffix] : [])])->assertCreated();
    }

    private function note(string $id, string $heading): array
    {
        return ['id' => $id, 'type' => 'rich_text', 'enabled' => true, 'settings' => ['eyebrow' => '', 'heading' => $heading, 'text' => '', 'align' => 'center']];
    }

    /** Draft (and published unless $publish = false) with a "gift" product variant and a "lookbook" collection variant. */
    private function variants(bool $publish = true): array
    {
        $d = $this->as()->getJson('/api/admin/theme')->assertOk()->json();
        $t = $d['config']['templates'];
        $t['product.gift'] = [...$t['product'], $this->note('gift-note', 'Wrapped in our signature box')];
        $t['collection.lookbook'] = [$this->note('look-note', 'The lookbook edit'), ...$t['collection']];
        $this->as()->putJson('/api/admin/theme', [...$d['config'], 'templates' => $t,
            'template_names' => ['product.gift' => 'Gift box', 'collection.lookbook' => 'Lookbook'], 'id' => $d['id']])->assertOk();
        if ($publish) {
            $this->as()->postJson('/api/admin/theme/publish', ['id' => $d['id']])->assertOk();
        }

        return $this->as()->getJson('/api/admin/theme')->assertOk()->json();
    }

    public function test_products_assigned_to_a_variant_render_its_blocks_and_others_the_default(): void
    {
        $this->product('Gift Ring', 'gift');
        $this->product('Plain Ring');
        $this->product('Lost Ring', 'gone');
        $this->variants();

        $gift = $this->page('/products/gift-ring');
        $this->assertStringContainsString('Wrapped in our signature box', $gift);
        $this->assertStringContainsString('data-section-id="gift-note"', $gift);
        $this->assertMatchesRegularExpression('~<div class="wrap pdp[^"]*" data-section-id="[^"]*main~', $gift, 'the product info is still there');

        foreach (['/products/plain-ring', '/products/lost-ring'] as $path) {
            $html = $this->page($path);
            $this->assertStringNotContainsString('Wrapped in our signature box', $html, $path);
            $this->assertMatchesRegularExpression('~<div class="wrap pdp[^"]*" data-section-id="[^"]*main~', $html, $path);
        }
    }

    public function test_collections_assigned_to_a_variant_render_its_blocks(): void
    {
        $this->product('Gift Ring');
        $look = $this->as()->postJson('/api/admin/collections', ['title' => 'Lookbook', 'published' => true, 'template_suffix' => 'lookbook'])->assertCreated()->json('data.id');
        $this->as()->postJson('/api/admin/collections', ['title' => 'Rings', 'published' => true])->assertCreated();
        $this->as()->getJson("/api/admin/collections/$look")->assertOk()->assertJsonPath('data.template_suffix', 'lookbook');
        $this->variants();

        $this->assertStringContainsString('The lookbook edit', $this->page('/collections/lookbook'));
        $this->assertStringNotContainsString('The lookbook edit', $this->page('/collections/rings'));
        $this->assertStringNotContainsString('The lookbook edit', $this->page('/collections/all'));   // the built-in "all" collection
    }

    public function test_the_preview_template_override_needs_a_valid_token(): void
    {
        $this->product('Gift Ring', 'gift');
        $this->product('Plain Ring');
        $d = $this->variants(false);   // draft only: the preview shows it, shoppers don't
        $token = explode('_preview=', $d['preview_url'])[1];

        // Shoppers: the published config has no variant yet
        $this->assertStringNotContainsString('Wrapped in our signature box', $this->page('/products/gift-ring'));

        // Preview: the product's own variant, ?_template=default forces the base template, ?_template=gift the variant
        $this->assertStringContainsString('Wrapped in our signature box', $this->page("/products/gift-ring?_preview=$token"));
        $this->assertStringNotContainsString('Wrapped in our signature box', $this->page("/products/gift-ring?_preview=$token&_template=default"));
        $this->assertStringContainsString('Wrapped in our signature box', $this->page("/products/plain-ring?_preview=$token&_template=gift"));
        $this->assertStringNotContainsString('Wrapped in our signature box', $this->page("/products/plain-ring?_preview=$token&_template=nope-none"));
        $this->assertStringNotContainsString('Wrapped in our signature box', $this->page("/products/plain-ring?_preview=$token&_template=".urlencode('<b>')));
        $this->assertStringContainsString('The lookbook edit', $this->page("/collections/all?_preview=$token&_template=lookbook"));

        // A single block of a variant can be re-rendered alone (the editor keeps _template in the URL)
        $slice = $this->front()->get(self::HOST."/products/plain-ring?_preview=$token&_template=gift&_section=gift-note")->assertOk()->getContent();
        $this->assertStringContainsString('Wrapped in our signature box', $slice);
        $this->assertStringNotContainsString('<html', $slice);

        // Without a valid token, _template is ignored
        $this->publish();
        $this->assertStringNotContainsString('Wrapped in our signature box', $this->page('/products/plain-ring?_preview=nope&_template=gift'));
        $this->assertStringNotContainsString('Wrapped in our signature box', $this->page('/products/plain-ring?_template=gift'));
    }

    private function publish(): void
    {
        // Publishing makes the variant live; _template still needs a preview token
        $d = $this->as()->getJson('/api/admin/theme')->assertOk()->json();
        $this->as()->postJson('/api/admin/theme/publish', ['id' => $d['id']])->assertOk();
    }
}
