<?php

namespace Tests\Feature;

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 3 end to end, across the packages: Maison presets installed and published render for shoppers (no
 * placeholders, no editing markers, no Chinese); a product on a deleted template variant falls back to the default
 * template; a saved library section inserted the way the editor does it (new ids) saves and renders; the old CSS
 * variable names still resolve next to the neutral ones.
 */
class ThemePhase3IntegrationTest extends TestCase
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

    private function page(string $path): string
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $html = $this->get(self::HOST.$path)->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/\p{sc=Han}/u', $html, "Chinese on $path");
        $this->assertStringNotContainsString('data-lumee-edit', $html, "editing marker on $path");

        return $html;
    }

    private function product(string $title, ?string $suffix = null): string
    {
        return $this->as()->postJson('/api/admin/products', ['title' => $title, 'price' => 50, 'inventory' => 20, 'status' => 'active',
            ...($suffix !== null ? ['template_suffix' => $suffix] : [])])->assertCreated()->json('data.handle');
    }

    public function test_maison_presets_render_for_shoppers_without_empty_frames(): void
    {
        $handle = $this->product('Gold Huggie Hoops');
        $presets = collect($this->as()->getJson('/api/admin/themes/presets')->assertOk()->json('data'))->where('theme', 'maison');
        $this->assertCount(4, $presets);
        foreach ($presets as $p) {
            $this->assertIsArray($p['wireframe']);
            $row = $this->as()->postJson('/api/admin/themes', ['preset' => $p['key']])->assertCreated()->json('data');
            $this->as()->postJson('/api/admin/theme/publish', ['id' => $row['id']])->assertOk();
            $home = $this->page('/');
            foreach (['class="edh-ph"', 'class="oc-ph"', 'class="ib-ph"', 'class="eds-ph"'] as $ph) {   // section placeholders are preview-only (product cards keep their own)
                $this->assertStringNotContainsString($ph, $home, "{$p['key']}: preview placeholder for shoppers");
            }
            $this->assertStringContainsString('pdp-editorial', $this->page("/products/$handle"), "{$p['key']}: new Maison configs get the editorial product page");
            $this->page('/collections/all');
        }
    }

    public function test_a_product_on_a_deleted_variant_falls_back_to_the_default_template(): void
    {
        $handle = $this->product('Pearl Drops', 'gift');
        $d = $this->as()->getJson('/api/admin/theme')->assertOk()->json();
        $t = $d['config']['templates'];
        $t['product.gift'] = [...$t['product'], ['id' => 'gift-note', 'type' => 'rich_text', 'enabled' => true, 'settings' => ['heading' => 'Wrapped in our signature box']]];
        $this->as()->putJson('/api/admin/theme', [...$d['config'], 'templates' => $t, 'template_names' => ['product.gift' => 'Gift box'], 'id' => $d['id']])->assertOk();
        $this->as()->postJson('/api/admin/theme/publish', ['id' => $d['id']])->assertOk();
        $this->assertStringContainsString('Wrapped in our signature box', $this->page("/products/$handle"));
        $v = $this->as()->getJson('/api/admin/theme/template-variants')->assertOk()->json('data.product.0');
        $this->assertSame(['suffix' => 'gift', 'name' => 'Gift box', 'published' => true, 'count' => 1], $v);

        // Delete the variant (both keys), as the editor does
        $d = $this->as()->getJson('/api/admin/theme')->assertOk()->json();
        $t = $d['config']['templates'];
        unset($t['product.gift']);
        $this->as()->putJson('/api/admin/theme', [...$d['config'], 'templates' => $t, 'template_names' => (object) [], 'id' => $d['id']])->assertOk();
        $this->as()->postJson('/api/admin/theme/publish', ['id' => $d['id']])->assertOk();
        $d = $this->as()->getJson('/api/admin/theme')->assertOk()->json();
        $this->assertArrayNotHasKey('product.gift', $d['config']['templates']);
        $this->assertEquals([], (array) $d['config']['template_names']);
        $this->assertStringNotContainsString('Wrapped in our signature box', $this->page("/products/$handle"));
        $this->assertSame([], $this->as()->getJson('/api/admin/theme/template-variants')->assertOk()->json('data.product'));
    }

    public function test_a_saved_section_inserted_with_new_ids_saves_and_renders(): void
    {
        $d = $this->as()->getJson('/api/admin/theme')->assertOk()->json();
        $src = $d['config']['sections'][0];
        $src['settings']['heading'] = 'From the library <script>x</script>';
        $saved = $this->as()->postJson('/api/admin/theme/saved-sections', ['name' => 'Spring hero', 'theme' => $d['theme'], 'section' => $src])->assertCreated()->json('data');
        $this->assertSame($src['type'], $saved['section']['type']);
        $this->assertArrayNotHasKey('id', $saved['section']);

        // The editor's insert: deep copy, new section / block ids, enabled
        $copy = $saved['section'];
        $copy['id'] = 'lib-copy-1';
        $copy['enabled'] = true;
        $copy['blocks'] = array_map(fn ($b, $i) => [...$b, 'id' => "lib-b$i"], $copy['blocks'], array_keys($copy['blocks']));
        $config = $d['config'];
        array_splice($config['sections'], 1, 0, [$copy]);
        $this->as()->putJson('/api/admin/theme', [...$config, 'id' => $d['id']])->assertOk();
        $this->as()->postJson('/api/admin/theme/publish', ['id' => $d['id']])->assertOk();
        $after = $this->as()->getJson('/api/admin/theme')->assertOk()->json('config.sections');
        $this->assertSame('lib-copy-1', $after[1]['id']);
        $home = $this->page('/');
        $this->assertStringNotContainsString('<script>x</script>', $home);
        $this->assertStringContainsString('data-section-id="lib-copy-1"', $home);
    }

    /**
     * Every data-lumee-edit marker the preview prints must be one the editor accepts (K5): a text / textarea field of
     * the section, or of the block whose [data-block-id] holds it; data-lumee-multiline exactly on textareas.
     */
    public function test_every_inline_edit_marker_matches_a_text_field_of_its_section_or_block(): void
    {
        $this->product('Gold Huggie Hoops');
        $themes = app(\App\Themes\ThemeService::class);
        $presets = app(\App\Themes\ThemePresets::class);
        $checked = 0;
        foreach ($this->as()->getJson('/api/admin/themes/presets')->assertOk()->json('data') as $p) {
            $config = $presets->config($p['key']);
            $schema = $themes->schema($p['theme']);
            $byId = collect(\App\Themes\ThemeService::allSections($config))->keyBy('id');
            $this->flushHeaders();
            $this->app['auth']->forgetGuards();
            $html = $this->get(self::HOST.substr($p['preview_url'], strpos($p['preview_url'], '/?')))->assertOk()->getContent();
            $dom = new \DOMDocument;
            @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
            foreach ((new \DOMXPath($dom))->query('//*[@data-lumee-edit]') as $el) {
                $field = $el->getAttribute('data-lumee-edit');
                $sectionEl = $blockEl = null;
                for ($n = $el; $n instanceof \DOMElement; $n = $n->parentNode) {
                    if (! $blockEl && $n->hasAttribute('data-block-id') && ! $sectionEl) {
                        $blockEl = $n;
                    }
                    if ($n->hasAttribute('data-section-id')) {
                        $sectionEl = $n;
                        break;
                    }
                }
                $this->assertNotNull($sectionEl, "{$p['key']}: marker $field outside a section");
                $section = $byId->get($sectionEl->getAttribute('data-section-id'));
                $this->assertNotNull($section, "{$p['key']}: unknown section ".$sectionEl->getAttribute('data-section-id'));
                $def = $schema['sections'][$section['type']];
                if ($blockEl) {
                    $block = collect($section['blocks'] ?? [])->firstWhere('id', $blockEl->getAttribute('data-block-id'));
                    $this->assertNotNull($block, "{$p['key']}: {$section['type']} block marker outside a known block");
                    $f = $def['blocks'][$block['type']]['fields'][$field] ?? null;
                    $where = "{$section['type']}.{$block['type']}.$field";
                } else {
                    $f = $def['fields'][$field] ?? null;
                    $where = "{$section['type']}.$field";
                }
                $this->assertNotNull($f, "{$p['key']}: $where is not a field");
                $this->assertContains($f['type'], ['text', 'textarea'], "{$p['key']}: $where");
                $this->assertSame($f['type'] === 'textarea', $el->hasAttribute('data-lumee-multiline'), "{$p['key']}: multiline on $where");
                $checked++;
            }
        }
        $this->assertGreaterThan(50, $checked);
    }

    public function test_old_css_variable_names_still_resolve(): void
    {
        $home = $this->page('/');
        foreach (['ivory' => 'color-bg', 'ink' => 'color-text', 'rose-gold-500' => 'color-primary', 'font-display' => 'font-heading'] as $old => $new) {
            $this->assertMatchesRegularExpression('/--'.preg_quote($old, '/').':\s*([^;]+);/', $home);
            preg_match('/--'.preg_quote($old, '/').':\s*([^;]+);/', $home, $o);
            preg_match('/--'.preg_quote($new, '/').':\s*([^;]+);/', $home, $n);
            $this->assertSame(trim($o[1]), trim($n[1] ?? ''), "--$new = --$old");
        }
    }
}
