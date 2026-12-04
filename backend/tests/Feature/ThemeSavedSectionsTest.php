<?php

namespace Tests\Feature;

use App\Models\StoreMedia;
use App\Models\ThemeSavedSection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Saved sections library (phase 3, K4): store-scoped CRUD, sanitized against the theme's schema. */
class ThemeSavedSectionsTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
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

    public function test_save_list_rename_and_delete(): void
    {
        $mine = StoreMedia::withoutGlobalScope('store')->forceCreate(['store_id' => $this->a['store_id'], 'disk' => 'public', 'path' => 'a.png'])->id;
        $theirs = StoreMedia::withoutGlobalScope('store')->forceCreate(['store_id' => $this->b['store_id'], 'disk' => 'public', 'path' => 'b.png'])->id;

        $saved = $this->as()->postJson('/api/admin/theme/saved-sections', ['name' => ' <b>Gold</b> band ', 'theme' => 'maison', 'section' => [
            'id' => 'ignored', 'enabled' => false, 'type' => 'offset_collage',
            'settings' => ['heading' => 'Styled <script>x</script>', 'layout' => 'nope', 'unknown' => 1, 'gap' => 'l'],
            'blocks' => [
                ['id' => 'tile-a', 'type' => 'tile', 'settings' => ['image' => $mine, 'heading' => 'Mine', 'link' => 'javascript:alert(1)']],
                ['id' => 'tile-b', 'type' => 'tile', 'settings' => ['image' => $theirs, 'heading' => 'Theirs']],
                ['id' => 'x', 'type' => 'nope', 'settings' => []],
            ],
        ]])->assertCreated()->json('data');

        $this->assertSame(['Gold band', 'offset_collage', 'maison'], [$saved['name'], $saved['type'], $saved['theme']]);
        $this->assertSame(['type', 'settings', 'blocks'], array_keys($saved['section']));
        $s = $saved['section'];
        $this->assertSame('staggered', $s['settings']['layout']);
        $this->assertSame('l', $s['settings']['gap']);
        $this->assertArrayNotHasKey('unknown', $s['settings']);
        $this->assertSame(['tile-a', 'tile-b'], array_column($s['blocks'], 'id'));
        $this->assertSame($mine, $s['blocks'][0]['settings']['image']);
        $this->assertNull($s['blocks'][1]['settings']['image']);   // another store's image
        $this->assertSame('', $s['blocks'][0]['settings']['link']);
        $this->assertArrayHasKey('created_at', $saved);

        // Without blocks: the type's default blocks
        $plain = $this->as()->postJson('/api/admin/theme/saved-sections', ['name' => 'Band', 'theme' => 'aurora', 'section' => ['type' => 'image_band']])
            ->assertCreated()->json('data.section');
        $this->assertSame(['Layered', 'Stacked', 'Gifted', 'Everyday'], array_column(array_column($plain['blocks'], 'settings'), 'caption'));

        $list = $this->as()->getJson('/api/admin/theme/saved-sections')->assertOk()->json('data');
        $this->assertSame(['Band', 'Gold band'], array_column($list, 'name'));   // newest first
        $this->assertSame([], $this->as($this->b)->getJson('/api/admin/theme/saved-sections')->assertOk()->json('data'));

        $this->as()->patchJson('/api/admin/theme/saved-sections/'.$saved['id'], ['name' => 'Renamed'])->assertOk()->assertJsonPath('data.name', 'Renamed');
        $this->as($this->b)->patchJson('/api/admin/theme/saved-sections/'.$saved['id'], ['name' => 'Hijack'])->assertNotFound();
        $this->as($this->b)->deleteJson('/api/admin/theme/saved-sections/'.$saved['id'])->assertNotFound();
        $this->as()->patchJson('/api/admin/theme/saved-sections/'.$saved['id'], ['name' => ''])->assertStatus(422);
        $this->as()->deleteJson('/api/admin/theme/saved-sections/'.$saved['id'])->assertNoContent();
        $this->assertSame(1, ThemeSavedSection::withoutGlobalScopes()->count());
    }

    public function test_rejects_fixed_and_unknown_types_and_a_full_library(): void
    {
        foreach (['main_product', 'collection_grid', 'cart_main', 'nope'] as $type) {
            $this->as()->postJson('/api/admin/theme/saved-sections', ['name' => 'X', 'theme' => 'aurora', 'section' => ['type' => $type, 'settings' => []]])
                ->assertStatus(422)->assertJsonValidationErrors('section.type');
        }
        $this->as()->postJson('/api/admin/theme/saved-sections', ['name' => 'X', 'theme' => 'nope', 'section' => ['type' => 'hero']])->assertStatus(422);
        $this->as()->postJson('/api/admin/theme/saved-sections', ['name' => str_repeat('n', 81), 'theme' => 'aurora', 'section' => ['type' => 'hero']])->assertStatus(422);

        for ($i = 0; $i < ThemeSavedSection::MAX; $i++) {
            ThemeSavedSection::withoutGlobalScope('store')->forceCreate(['store_id' => $this->a['store_id'], 'name' => "S$i", 'type' => 'hero', 'theme' => 'aurora', 'section' => ['type' => 'hero', 'settings' => [], 'blocks' => []]]);
        }
        $this->as()->postJson('/api/admin/theme/saved-sections', ['name' => 'One more', 'theme' => 'aurora', 'section' => ['type' => 'hero']])
            ->assertStatus(422)->assertJsonValidationErrors('section');
        $this->as($this->b)->postJson('/api/admin/theme/saved-sections', ['name' => 'Other store', 'theme' => 'aurora', 'section' => ['type' => 'hero']])->assertCreated();
        $this->assertCount(ThemeSavedSection::MAX, $this->as()->getJson('/api/admin/theme/saved-sections')->json('data'));
    }
}
