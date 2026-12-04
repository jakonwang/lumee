<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Link picker of the theme editor: GET /theme/links?q= */
class ThemeLinksTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->register('a@example.com', 'Shop A');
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

    private function links(string $q = '', ?array $m = null): array
    {
        return $this->as($m)->getJson('/api/admin/theme/links?q='.urlencode($q))->assertOk()->json('data');
    }

    public function test_static_links_first_then_store_pages(): void
    {
        $this->getJson('/api/admin/theme/links')->assertUnauthorized();

        $this->as()->postJson('/api/admin/products', ['title' => 'Gold Hoop', 'handle' => 'gold-hoop', 'price' => 40, 'inventory' => 5, 'status' => 'active'])->assertCreated();
        $this->as()->postJson('/api/admin/products', ['title' => 'Gold Draft', 'handle' => 'gold-draft', 'price' => 40, 'inventory' => 5, 'status' => 'draft'])->assertCreated();
        $this->as()->postJson('/api/admin/collections', ['title' => 'Gold Edit', 'handle' => 'gold-edit'])->assertCreated();
        $this->as()->postJson('/api/admin/pages', ['title' => 'Gold Care', 'handle' => 'gold-care', 'body' => 'x', 'published' => true])->assertCreated();
        $this->as()->postJson('/api/admin/pages', ['title' => 'Gold Secret', 'handle' => 'gold-secret', 'body' => 'x', 'published' => false])->assertCreated();

        $all = $this->links();
        $this->assertSame(['/', '/collections/all', '/search', '/cart', '/blog'], array_column(array_slice($all, 0, 5), 'url'));
        $this->assertSame('static', $all[0]['kind']);
        $this->assertLessThanOrEqual(20, count($all));
        $this->assertContains('/products/gold-hoop', array_column($all, 'url'));

        $gold = collect($this->links('gold'));
        $this->assertSame(['product', 'collection', 'page'], $gold->pluck('kind')->unique()->values()->all());
        $this->assertSame(['/products/gold-hoop', '/collections/gold-edit', '/pages/gold-care'], $gold->pluck('url')->all());   // not drafts, not unpublished
        $this->assertTrue($gold->every(fn ($l) => str_starts_with($l['url'], '/')));
        $this->assertSame('Gold Hoop', $gold->first()['title']);
    }

    public function test_wildcards_are_literal_and_other_stores_are_not_searched(): void
    {
        $this->as()->postJson('/api/admin/products', ['title' => 'Ring', 'handle' => 'ring', 'price' => 40, 'inventory' => 5, 'status' => 'active'])->assertCreated();
        $this->as()->postJson('/api/admin/products', ['title' => '100% Silver', 'handle' => 'silver', 'price' => 40, 'inventory' => 5, 'status' => 'active'])->assertCreated();
        $b = $this->register('b@example.com', 'Shop B');
        $this->as($b)->postJson('/api/admin/products', ['title' => 'Ring of B', 'handle' => 'ring-b', 'price' => 40, 'inventory' => 5, 'status' => 'active'])->assertCreated();

        $this->assertSame(['/products/silver'], array_column($this->links('%'), 'url'));   // "%" is not "anything"
        $this->assertSame([], $this->links('_ing'));
        $this->assertSame(['/products/silver'], array_column($this->links('100%'), 'url'));
        $this->assertSame(['/products/ring'], array_column(array_filter($this->links('ring'), fn ($l) => $l['kind'] === 'product'), 'url'));
        $this->as()->getJson('/api/admin/theme/links?q='.str_repeat('x', 101))->assertStatus(422);
    }
}
