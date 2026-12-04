<?php

namespace Tests\Feature;

use App\Models\StoreTheme;
use App\Themes\ThemePresets;
use App\Themes\ThemeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ThemePresetsTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://shop-a.lumee.localhost';

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $res = $this->postJson('/api/admin/auth/register', [
            'name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A',
        ])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
        $this->as()->postJson('/api/admin/products', ['title' => '18K Gold Huggie Hoop Earrings', 'price' => 35, 'inventory' => 9, 'status' => 'active']);
    }

    private function as(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id']]);
    }

    private function shopper(): static
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this;
    }

    public function test_every_preset_is_valid_for_its_layout(): void
    {
        $presets = config('theme_presets.presets');
        $this->assertGreaterThanOrEqual(30, count($presets));
        $schemas = [];
        foreach ($presets as $key => $p) {
            $this->assertArrayHasKey($p['industry'], config('theme_presets.industries'), $key);
            $this->assertTrue(ThemePresets::exists($key), $key);
            $config = app(ThemePresets::class)->config($key);
            $schema = $schemas[$p['theme']] ??= app(ThemeService::class)->schema($p['theme']);

            // Nothing the preset sets is dropped by the schema (unknown block, field, font or option)
            $this->assertCount(count($p['sections']), $config['sections'], "$key: a block was dropped");
            foreach ($p['sections'] as $i => [$type, $values]) {
                $this->assertContains('home', $schema['sections'][$type]['on'], "$key: $type");
                foreach ($values as $field => $value) {
                    $section = $config['sections'][$i];
                    if ($field === 'blocks') {
                        // Phase 3: presets may give a section's blocks directly (Maison's editorial sections): same ids, values kept
                        $this->assertSame(array_column($value, 'id'), array_column($section['blocks'], 'id'), "$key: $type blocks");
                        foreach ($value as $j => $b) {
                            foreach ($b['settings'] as $bk => $bv) {
                                $this->assertSame($bv, $section['blocks'][$j]['settings'][$bk], "$key: $type.blocks.$j.$bk");
                            }
                        }

                        continue;
                    }
                    if (! array_key_exists($field, $section['settings']) && ($target = \App\Themes\SectionBlocks::legacyTarget($schema['sections'][$type], $field))) {
                        // A numbered item field (slide1_heading, q2…): on its block now
                        $block = collect($section['blocks'])->firstWhere('id', $target[0].'-'.$target[1]);
                        $this->assertNotNull($block, "$key: $type.$field (block)");
                        $this->assertSame($value, $block['settings'][$target[2]], "$key: $type.$field");

                        continue;
                    }
                    $this->assertSame($value, $section['settings'][$field], "$key: $type.$field");
                }
            }
            foreach ($p['settings'] as $group => $fields) {
                foreach ($fields as $field => $value) {
                    $this->assertSame($value, $config['settings'][$group][$field], "$key: $group.$field");
                }
            }
        }
    }

    public function test_presets_list_previews_on_own_products_and_installs(): void
    {
        $res = $this->as()->getJson('/api/admin/themes/presets')->assertOk();
        $this->assertSame(count(config('theme_presets.presets')), count($res['data']));
        $this->assertContains('fine_gold', $res['recommended']);   // the gold earrings in the catalogue
        $gold = collect($res['data'])->firstWhere('key', 'fine_gold');
        $this->assertSame('luxe', $gold['theme']);

        // Preview: the preset's look on this store's products, without saving anything
        $before = StoreTheme::withoutGlobalScopes()->count();
        $path = substr($gold['preview_url'], strpos($gold['preview_url'], '/?'));
        $this->shopper()->get(self::HOST.$path)->assertOk()
            ->assertSee('Everyday Gold')->assertSee('family=Bodoni+Moda', false)->assertSee('#C2A36B', false)
            ->assertSee('18K Gold Huggie Hoop Earrings')->assertSee('noindex', false);
        $this->assertSame($before, StoreTheme::withoutGlobalScopes()->count());

        // Each preset renders
        foreach ($res['data'] as $p) {
            $path = substr($p['preview_url'], strpos($p['preview_url'], '/?'));
            $this->shopper()->get(self::HOST.$path)->assertOk();
        }

        // A forged or unknown preset ref is not a preview
        $this->shopper()->get(self::HOST.'/?_preview='.$this->a['store_id'].'.p-nope.'.(time() + 60).'.x')->assertOk()->assertDontSee('Everyday Gold');

        // Live store unchanged until the merchant publishes
        $this->shopper()->get(self::HOST.'/')->assertOk()->assertDontSee('Everyday Gold');

        // Install: becomes an editable library theme
        $row = $this->as()->postJson('/api/admin/themes', ['preset' => 'fine_gold'])->assertCreated()->json('data');
        $this->assertSame('luxe', $row['theme']);
        $this->assertSame('preset', $row['source']);
        $this->as()->postJson('/api/admin/theme/publish', ['id' => $row['id']])->assertOk();
        $this->shopper()->get(self::HOST.'/')->assertOk()->assertSee('Everyday Gold')->assertSee('family=Bodoni+Moda', false);

        $this->as()->postJson('/api/admin/themes', ['preset' => 'nope'])->assertUnprocessable();
    }
}
