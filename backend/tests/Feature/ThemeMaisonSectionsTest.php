<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\StoreMedia;
use App\Models\StoreTheme;
use App\Themes\ThemeService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 3 storefront: the editorial sections (editorial hero, offset collage, image band, editorial slideshow) on every
 * theme, block skipping without pictures, the preview placeholders, single-section slices and Maison's editorial
 * product page.
 */
class ThemeMaisonSectionsTest extends TestCase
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

    private function media(string $name): int
    {
        return StoreMedia::withoutGlobalScope('store')->forceCreate([
            'store_id' => $this->a['store_id'], 'disk' => 'public', 'path' => "stores/{$this->a['store_id']}/theme/$name.jpg", 'width' => 1600, 'height' => 1000, 'size' => 1000,
        ])->id;
    }

    /** Make $theme the live theme with $config (raw, as saved) as both draft and published. */
    private function useTheme(string $theme, ?array $config = null): void
    {
        $this->as()->getJson('/api/admin/theme')->assertOk();
        $store = Store::findOrFail($this->a['store_id']);
        $row = app(ThemeService::class)->liveRow($store);
        $config ??= app(ThemeService::class)->defaults($theme);
        $row->forceFill(['published' => $config, 'draft' => $config, 'published_at' => now(), 'theme' => $theme])->save();
        StoreTheme::withoutGlobalScopes()->where('store_id', $this->a['store_id'])->update(['theme' => $theme]);
        Store::whereKey($this->a['store_id'])->update(['theme' => $theme]);
    }

    private function editor(): array
    {
        return $this->as()->getJson('/api/admin/theme')->assertOk()->json();
    }

    private function save(array $d, array $config): void
    {
        $this->as()->putJson('/api/admin/theme', [...$config, 'id' => $d['id']])->assertOk();
    }

    private function saveAndPublish(array $d, array $config): void
    {
        $this->save($d, $config);
        $this->as()->postJson('/api/admin/theme/publish', ['id' => $d['id']])->assertOk();
    }

    /** A section with its field defaults; $blocks = [[type, settings, id], …]. */
    private function section(array $d, string $type, string $id, array $settings = [], array $blocks = []): array
    {
        $def = $d['schema']['sections'][$type];
        $values = array_map(fn ($f) => $f['default'] ?? null, array_filter($def['fields'], fn ($f) => ! in_array($f['type'], ['header', 'paragraph'], true)));

        return ['id' => $id, 'type' => $type, 'enabled' => true, 'settings' => [...$values, ...$settings],
            'blocks' => array_map(fn ($b) => ['id' => $b[2], 'type' => $b[0], 'enabled' => true, 'settings' => $b[1]], $blocks)];
    }

    /** The four sections; $img = a media id for every picture (null = none). */
    private function editorialSections(array $d, ?int $img, ?int $img2 = null): array
    {
        return [
            $this->section($d, 'editorial_hero', 'eh', ['image' => $img, 'image_secondary' => $img2, 'caption' => 'Atelier 1924']),
            $this->section($d, 'offset_collage', 'oc', [], [
                ['tile', ['image' => $img, 'heading' => 'Necklaces', 'caption' => 'Layer them', 'link' => '/collections/all', 'size' => 'tall'], 'oc1'],
                ['tile', ['image' => $img, 'heading' => 'Earrings', 'size' => 'square'], 'oc2'],
                ['tile', ['image' => null, 'heading' => 'No picture', 'size' => 'wide'], 'oc3'],
            ]),
            $this->section($d, 'image_band', 'ib', [], [
                ['image', ['image' => $img, 'caption' => 'Layered'], 'ib1'],
                ['image', ['image' => $img, 'caption' => 'Stacked', 'link' => '/collections/all'], 'ib2'],
                ['image', ['image' => null, 'caption' => 'Empty frame'], 'ib3'],
            ]),
            $this->section($d, 'editorial_slideshow', 'es', [], [
                ['slide', ['image' => $img, 'heading' => 'The Gold Edit', 'text' => 'Warm light', 'button_label' => 'Shop now', 'button_link' => '/collections/all'], 'es1'],
                ['slide', ['image' => $img, 'heading' => 'Pearls, reimagined', 'text_position' => 'middle_center', 'text_color' => 'dark'], 'es2'],
                ['slide', ['image' => null, 'heading' => 'No picture slide'], 'es3'],
            ]),
        ];
    }

    private function assertNoHan(string $html, string $where): void
    {
        $this->assertDoesNotMatchRegularExpression('/\p{sc=Han}/u', $html, "Chinese in $where");
    }

    public function test_the_four_sections_render_on_every_theme_and_skip_blocks_without_pictures(): void
    {
        foreach (['aurora', 'fresh', 'bold', 'luxe', 'maison'] as $theme) {
            $this->useTheme($theme);
            $d = $this->editor();
            $this->assertSame($theme, $d['theme'] ?? $theme);
            foreach (['editorial_hero', 'offset_collage', 'image_band', 'editorial_slideshow'] as $type) {
                $this->assertArrayHasKey($type, $d['schema']['sections'], "$type on $theme");
            }
            $img = $this->media("pic-$theme");
            $img2 = $this->media("pic2-$theme");
            $this->saveAndPublish($d, [...$d['config'], 'sections' => $this->editorialSections($d, $img, $img2)]);
            $html = $this->front()->get(self::HOST.'/')->assertOk()->getContent();

            // Editorial hero: classes, picture (eager, high priority), offset second picture, vertical caption
            $this->assertMatchesRegularExpression('~<section class="section edh l-image_right h-large hs-xl has-second" data-section-id="eh">~', $html, $theme);
            $this->assertStringContainsString('class="edh-second"', $html);
            $this->assertStringContainsString('<p class="edh-caption">Atelier 1924</p>', $html);
            $this->assertMatchesRegularExpression('~<h1 class="display edh-heading">Made to be treasured</h1>~', $html, "$theme: first block carries the h1");
            $this->assertStringContainsString('class="edh-link" href="/collections/all">Discover</a>', $html);

            // Collage: tiles with pictures only, sizes and link
            $this->assertStringContainsString('class="oc-grid oc-staggered gap-m n-2"', $html);
            $this->assertMatchesRegularExpression('~<a class="oc-tile s-tall" +href="/collections/all" +data-block-id="oc1">~', $html);
            $this->assertMatchesRegularExpression('~<div class="oc-tile s-square" +data-block-id="oc2">~', $html);
            $this->assertStringNotContainsString('data-block-id="oc3"', $html);
            $this->assertStringNotContainsString('No picture', $html);

            // Image band: arrows, focusable labelled track, captions, no empty frame
            $this->assertStringContainsString('class="section ib tw-narrow ih-l" data-section-id="ib"', $html);
            $this->assertStringContainsString('aria-label="Scroll left"', $html);
            $this->assertStringContainsString('aria-label="Scroll right"', $html);
            $this->assertMatchesRegularExpression('~<div class="ib-track" tabindex="0" +role="region" aria-labelledby="ib-h-ib" *>~', $html);
            $this->assertStringContainsString('<figcaption class="ib-cap">Layered</figcaption>', $html);
            $this->assertStringNotContainsString('data-block-id="ib3"', $html);
            $this->assertStringNotContainsString('Empty frame', $html);

            // Slideshow: counter, progress bar, pause button; the slide without a picture is left out
            $this->assertStringContainsString('class="section eds h-full tr-fade" data-section-id="es" data-interval="6"', $html);
            $this->assertStringContainsString('<span class="eds-cur">01</span><span class="eds-sep">/</span>02', $html);
            $this->assertStringContainsString('Slide 1 of 2', $html);
            $this->assertStringContainsString('<div class="eds-progress" aria-hidden="true"><span class="eds-fill"', $html);
            $this->assertStringContainsString('aria-label="Pause"', $html);
            $this->assertStringContainsString('data-play="Play"', $html);
            $this->assertStringContainsString('class="eds-slide pos-middle_center tc-dark"', $html);
            $this->assertStringNotContainsString('data-block-id="es3"', $html);
            $this->assertSame(1, preg_match_all('~<img [^>]*fetchpriority="high"~', $this->between($html, 'data-section-id="es"', '</section>')), 'only the first slide is eager');

            // Shoppers: no editing markers, no Chinese
            $this->assertStringNotContainsString('data-lumee-edit', $html);
            $this->assertStringNotContainsString('contenteditable', $html);
            $this->assertNoHan($html, "$theme home");
        }
    }

    private function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        $this->assertNotFalse($start, "$from missing");

        return substr($html, $start, strpos($html, $to, $start) - $start);
    }

    public function test_without_pictures_shoppers_get_no_empty_frames_and_the_preview_shows_placeholders(): void
    {
        $this->useTheme('maison');
        $d = $this->editor();
        $this->saveAndPublish($d, [...$d['config'], 'sections' => $this->editorialSections($d, null)]);
        $html = $this->front()->get(self::HOST.'/')->assertOk()->getContent();

        foreach (['oc', 'ib', 'es'] as $id) {
            $this->assertStringNotContainsString('data-section-id="'.$id.'"', $html, "$id is left out");
        }
        // The hero keeps its copy, without a picture frame
        $this->assertStringContainsString('class="section edh l-image_right h-large hs-xl no-media"', $html);
        $this->assertStringNotContainsString('class="edh-main"', $html);
        $this->assertStringNotContainsString('class="edh-ph"', $html);
        $this->assertNoHan($html, 'home without pictures');

        // The editor preview shows the theme's placeholder instead
        $token = explode('_preview=', $this->editor()['preview_url'])[1];
        $preview = $this->front()->get(self::HOST.'/?_preview='.$token)->assertOk()->getContent();
        foreach (['edh-ph', 'oc-ph', 'ib-ph', 'eds-ph'] as $class) {
            $this->assertStringContainsString('class="'.$class.'"', $preview);
        }
        $this->assertStringContainsString('data-block-id="oc3"', $preview);
        $this->assertStringContainsString('data-block-id="ib3"', $preview);
        $this->assertStringContainsString('data-block-id="es3"', $preview);
        $this->assertNoHan($preview, 'preview without pictures');
    }

    public function test_a_single_new_section_can_be_rendered_alone_in_the_preview(): void
    {
        $this->useTheme('aurora');
        $d = $this->editor();
        $img = $this->media('pic');
        $this->save($d, [...$d['config'], 'sections' => $this->editorialSections($d, $img)]);
        $token = explode('_preview=', $this->editor()['preview_url'])[1];

        foreach (['eh' => 'edh', 'oc' => 'oc', 'ib' => 'ib', 'es' => 'eds'] as $id => $class) {
            $slice = $this->front()->get(self::HOST."/?_preview=$token&_section=$id")->assertOk()->getContent();
            $this->assertStringNotContainsString('<html', $slice);
            $this->assertMatchesRegularExpression('~<section class="section '.$class.'[ "][^>]*data-section-id="'.$id.'"~', $slice, $id);
            $this->assertNoHan($slice, "slice $id");
        }
    }

    public function test_layout_options_render_their_classes(): void
    {
        $this->useTheme('aurora');
        $d = $this->editor();
        $img = $this->media('pic');
        $sections = $this->editorialSections($d, $img);
        $sections[0]['settings'] = [...$sections[0]['settings'], 'layout' => 'overlap', 'height' => 'full', 'heading_size' => 'l'];
        $sections[1]['settings'] = [...$sections[1]['settings'], 'layout' => 'offset_right', 'gap' => 'l'];
        $sections[2]['settings'] = [...$sections[2]['settings'], 'tile_width' => 'wide', 'image_height' => 'xl', 'show_arrows' => false, 'show_captions' => false];
        $sections[3]['settings'] = [...$sections[3]['settings'], 'transition' => 'slide', 'height' => 'l', 'autoplay' => false, 'show_counter' => false];
        $this->saveAndPublish($d, [...$d['config'], 'sections' => $sections]);
        $html = $this->front()->get(self::HOST.'/')->assertOk()->getContent();

        $this->assertStringContainsString('class="section edh l-overlap h-full hs-l"', $html);
        $this->assertStringContainsString('class="oc-grid oc-offset_right gap-l n-2"', $html);
        $this->assertStringContainsString('class="section ib tw-wide ih-xl"', $html);
        $this->assertStringNotContainsString('class="ib-arrow', $html);
        $this->assertStringNotContainsString('class="ib-cap"', $html);
        $this->assertStringContainsString('class="section eds h-l tr-slide" data-section-id="es" data-interval="0"', $html);
        $this->assertStringNotContainsString('class="eds-counter"', $html);
        $this->assertStringNotContainsString('eds-btn eds-toggle', $html);
        $this->assertStringContainsString('class="eds-progress"', $html);
    }

    public function test_maison_new_configs_get_the_editorial_product_page_and_saved_ones_keep_theirs(): void
    {
        $this->as()->postJson('/api/admin/products', ['title' => 'Rose Ring', 'price' => 50, 'inventory' => 20, 'status' => 'active'])->assertCreated();

        // A new Maison config: main_product's page_layout comes from new_default (editorial)
        $config = app(ThemeService::class)->defaults('maison');
        $this->assertSame('editorial', $config['templates']['product'][0]['settings']['page_layout'] ?? null);
        $this->useTheme('maison', $config);
        $html = $this->front()->get(self::HOST.'/products/rose-ring')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~<div class="wrap pdp[^"]* pdp-editorial" data-section-id~', $html);
        $this->assertStringContainsString('.pdp.pdp-editorial', $html);
        $this->assertNoHan($html, 'editorial product page');

        // A config saved before the field existed renders the standard page
        unset($config['templates']['product'][0]['settings']['page_layout']);
        $this->useTheme('maison', $config);
        $html = $this->front()->get(self::HOST.'/products/rose-ring')->assertOk()->getContent();
        $this->assertStringNotContainsString(' pdp-editorial"', $html);

        // Aurora's new configs stay standard
        $this->useTheme('aurora');
        $this->assertStringNotContainsString(' pdp-editorial"', $this->front()->get(self::HOST.'/products/rose-ring')->assertOk()->getContent());
    }
}
