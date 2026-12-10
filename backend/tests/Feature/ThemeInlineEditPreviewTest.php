<?php

namespace Tests\Feature;

use App\Models\StoreMedia;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 3 inline text editing (contract K5): in the editor preview, elements whose whole text is a plain text field
 * carry data-lumee-edit="field" (data-lumee-multiline for textareas) and the preview script handles
 * lumee:inline-edit-enable / posts lumee:inline-edit. Shoppers get neither.
 */
class ThemeInlineEditPreviewTest extends TestCase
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

        return $html;
    }

    private function sec(array $d, string $type, string $id, array $settings = [], array $blocks = []): array
    {
        $def = $d['schema']['sections'][$type];
        $values = array_map(fn ($f) => $f['default'] ?? null, array_filter($def['fields'], fn ($f) => ! in_array($f['type'], ['header', 'paragraph'], true)));

        return ['id' => $id, 'type' => $type, 'enabled' => true, 'settings' => [...$values, ...$settings],
            'blocks' => array_map(fn ($b) => ['id' => $b[2], 'type' => $b[0], 'enabled' => true, 'settings' => $b[1]], $blocks)];
    }

    /** Publishes a home page with plain text fields everywhere; returns the preview token. */
    private function setUpHome(): string
    {
        $img = StoreMedia::withoutGlobalScope('store')->forceCreate([
            'store_id' => $this->a['store_id'], 'disk' => 'public', 'path' => "stores/{$this->a['store_id']}/theme/pic.jpg", 'width' => 1600, 'height' => 1000, 'size' => 1000,
        ])->id;
        $d = $this->as()->getJson('/api/admin/theme')->assertOk()->json();
        $sections = [
            $this->sec($d, 'hero', 'hero', ['eyebrow' => 'New in', 'heading' => 'Hello gold', 'text' => 'Line one', 'button_label' => 'Shop']),
            $this->sec($d, 'rich_text', 'rt', ['eyebrow' => 'Our story', 'heading' => 'Made slowly', 'text' => 'Plain words']),
            $this->sec($d, 'features', 'ft', ['heading' => 'Why us'], [['feature', ['title' => 'Free shipping', 'text' => 'Always'], 'f1']]),
            $this->sec($d, 'faq', 'fq', ['heading' => 'Questions'], [['question', ['question' => 'Real silver?', 'answer' => 'Yes, 925.'], 'q1']]),
            $this->sec($d, 'slideshow', 'ss', [], [['slide', ['image' => $img, 'heading' => 'Summer', 'text' => 'Light', 'button' => 'Go', 'link' => '/collections/all'], 's1']]),
            $this->sec($d, 'editorial_hero', 'eh', ['image' => $img]),
            $this->sec($d, 'offset_collage', 'oc', [], [['tile', ['image' => $img, 'heading' => 'Necklaces', 'caption' => 'Layer them'], 't1'], ['tile', ['image' => $img, 'heading' => 'Rings'], 't2']]),
            $this->sec($d, 'editorial_slideshow', 'es', [], [['slide', ['image' => $img, 'eyebrow' => 'New', 'heading' => 'The Gold Edit', 'text' => 'Warm', 'button_label' => 'Shop now', 'button_link' => '/collections/all'], 'e1']]),
        ];
        $this->as()->putJson('/api/admin/theme', [...$d['config'], 'sections' => $sections, 'id' => $d['id']])->assertOk();
        $this->as()->postJson('/api/admin/theme/publish', ['id' => $d['id']])->assertOk();

        return explode('_preview=', $this->as()->getJson('/api/admin/theme')->assertOk()->json('preview_url'))[1];
    }

    public function test_preview_marks_plain_text_fields_and_shoppers_get_no_markers(): void
    {
        $token = $this->setUpHome();
        $preview = $this->page("/?_preview=$token");

        // Section fields
        $this->assertStringContainsString('<div class="eyebrow" data-lumee-edit="eyebrow">New in</div>', $preview);
        $this->assertMatchesRegularExpression('~<h1 class="display" data-lumee-edit="heading">Hello gold</h1>~', $preview);
        $this->assertStringContainsString('<p data-lumee-edit="text" data-lumee-multiline>Line one</p>', $preview);
        $this->assertStringContainsString('data-lumee-edit="button_label">Shop</a>', $preview);
        $this->assertStringContainsString('<h2 class="display" data-lumee-edit="heading">Made slowly</h2>', $preview);
        $this->assertStringContainsString('<div class="prose" data-lumee-edit="text" data-lumee-multiline>Plain words</div>', $preview);

        // Block fields sit inside their block's element
        $this->assertMatchesRegularExpression('~data-block-id="f1">\s*<span class="dot"[^>]*></span>\s*<h3 data-lumee-edit="title">Free shipping</h3>\s*<p data-lumee-edit="text">Always</p>~', $preview);
        $this->assertMatchesRegularExpression('~data-block-id="q1"[^>]*>\s*<summary data-lumee-edit="question">Real silver\?~', $preview);
        $this->assertStringContainsString('<div class="prose" data-lumee-edit="answer" data-lumee-multiline>Yes, 925.</div>', $preview);
        $this->assertStringContainsString('<h2 class="display" data-lumee-edit="heading">Summer</h2>', $preview);
        $this->assertStringContainsString('<span class="oc-title" data-lumee-edit="heading">Necklaces</span>', $preview);
        $this->assertStringContainsString('<span class="oc-caption" data-lumee-edit="caption">Layer them</span>', $preview);
        $this->assertStringContainsString('<p class="eds-text" data-lumee-edit="text" data-lumee-multiline>Warm</p>', $preview);
        $this->assertStringContainsString('<a class="eds-link" href="/collections/all" data-lumee-edit="button_label">Shop now</a>', $preview);
        $this->assertStringContainsString('<h2 class="display edh-heading" data-lumee-edit="heading">Made to be treasured</h2>', $preview);

        // Nothing is editable until the editor says so: the attribute is added by the script, not the HTML
        $this->assertDoesNotMatchRegularExpression('~<[a-z0-9]+[^>]*\scontenteditable~i', $preview);

        // Shoppers: no markers, no script
        $shop = $this->page('/');
        $this->assertStringNotContainsString('data-lumee-edit', $shop);
        $this->assertStringNotContainsString('data-lumee-multiline', $shop);
        $this->assertStringNotContainsString('contenteditable', $shop);
        $this->assertStringNotContainsString('lumee:inline-edit', $shop);
        $this->assertStringContainsString('<div class="eyebrow">New in</div>', $shop);
        $this->assertStringContainsString('<h3>Free shipping</h3>', $shop);

        // An invalid preview token renders the shopper page
        $this->assertStringNotContainsString('data-lumee-edit', $this->page('/?_preview=nope'));
    }

    public function test_the_preview_script_handles_inline_editing(): void
    {
        $token = $this->setUpHome();
        $preview = $this->page("/?_preview=$token");

        $this->assertStringContainsString("'lumee:inline-edit-enable'", $preview);
        $this->assertStringContainsString("type: 'lumee:inline-edit'", $preview);
        $this->assertStringContainsString("'plaintext-only'", $preview);
        $this->assertStringContainsString("setAttribute('spellcheck', 'false')", $preview);
        $this->assertStringContainsString('data-lumee-multiline', $preview);
        $this->assertStringContainsString('}, 300));', $preview);   // debounced
        $this->assertStringContainsString("'text/plain'", $preview);   // paste as plain text
        $this->assertStringContainsString("lumee:section-load", $preview);
        $this->assertStringContainsString('[data-lumee-edit].lumee-editable:hover', $preview);

        // A single-section refresh keeps the markers
        $slice = $this->get(self::HOST."/?_preview=$token&_section=fq")->assertOk()->getContent();
        $this->assertStringContainsString('data-lumee-edit="question"', $slice);
    }
}
