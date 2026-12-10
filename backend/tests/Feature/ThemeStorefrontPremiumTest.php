<?php

namespace Tests\Feature;

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Storefront visual upgrade: header / footer settings, product cards, hero layouts and the premium jewelry blocks. */
class ThemeStorefrontPremiumTest extends TestCase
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

    /** A product with $n uploaded pictures. */
    private function pictured(string $title, int $n): int
    {
        $ids = [];
        for ($i = 1; $i <= $n; $i++) {
            $ids[] = ['id' => $this->as()->post('/api/admin/uploads/images', ['file' => UploadedFile::fake()->image("p$i.jpg", 800, 1000)])->assertCreated()->json('data.id')];
        }

        return $this->product(['title' => $title, 'images' => $ids]);
    }

    private function editor(): array
    {
        return $this->as()->getJson('/api/admin/theme')->assertOk()->json();
    }

    private function publish(array $d, array $config): void
    {
        $this->as()->putJson('/api/admin/theme', [...$config, 'id' => $d['id']])->assertOk();
        $this->as()->postJson('/api/admin/theme/publish', ['id' => $d['id']])->assertOk();
    }

    private function block(array $d, string $type, array $settings = [], string $id = ''): array
    {
        $values = array_map(fn ($f) => $f['default'] ?? null, $d['schema']['sections'][$type]['fields']);

        return ['id' => $id ?: $type.'-t', 'type' => $type, 'enabled' => true, 'settings' => [...$values, ...$settings]];
    }

    private function home(): string
    {
        return $this->front()->get(self::HOST.'/')->assertOk()->getContent();
    }

    public function test_premium_jewelry_blocks_render_in_english_on_every_theme(): void
    {
        $this->product(['title' => 'Gold Hoops']);
        foreach (['aurora', 'fresh', 'bold', 'luxe'] as $theme) {
            $d = $this->as()->getJson('/api/admin/theme?theme='.$theme)->assertOk()->json();
            $c = $d['config'];
            $c['sections'] = [
                $this->block($d, 'gift_guide', [], 'gg'),
                $this->block($d, 'promo_grid', [], 'pg'),
                $this->block($d, 'materials', ['style' => 'care_list'], 'mt'),
            ];
            $this->as()->putJson('/api/admin/theme', [...$c, 'theme' => $theme])->assertOk();
            $this->as()->postJson('/api/admin/theme/publish', ['theme' => $theme])->assertOk();

            $html = $this->home();
            foreach (['gg', 'pg', 'mt'] as $id) {
                $this->assertStringContainsString('data-section-id="'.$id.'"', $html, "$theme: $id");
            }
            $this->assertStringContainsString('Gifts under $50', $html);
            $this->assertStringContainsString('The Gold Edit', $html);
            $this->assertStringContainsString('925 Sterling Silver', $html);
            $this->assertStringContainsString('18K Gold Plated', $html);
            $this->assertDoesNotMatchRegularExpression('/\p{sc=Han}/u', $html, "$theme storefront shows Chinese");
            // No product photos and no uploads: text tiles, never an empty picture frame for shoppers
            $this->assertStringNotContainsString('class="gg-img gg-ph"', $html);
        }
    }

    public function test_transparent_header_only_over_an_opening_hero_on_the_home_page(): void
    {
        $d = $this->editor();
        $c = $d['config'];
        $c['settings']['header']['transparent_on_home'] = true;
        $c['sections'] = [$this->block($d, 'hero', [], 'h'), $this->block($d, 'rich_text', [], 'rt')];
        $this->publish($d, $c);

        $this->assertMatchesRegularExpression('/<body class="has-overlay-header/', $this->home());
        $this->assertDoesNotMatchRegularExpression('/<body class="has-overlay-header/', $this->front()->get(self::HOST.'/collections/all')->getContent());

        $c['sections'] = array_reverse($c['sections']);
        $this->publish($d, $c);
        $this->assertDoesNotMatchRegularExpression('/<body class="has-overlay-header/', $this->home());

        // Off (older configs): today's header, nothing added
        $c['settings']['header']['transparent_on_home'] = false;
        $c['sections'] = array_reverse($c['sections']);
        $this->publish($d, $c);
        $this->assertStringContainsString('<body>', $this->home());
    }

    public function test_announcements_rotate_and_the_single_announcement_still_works(): void
    {
        $d = $this->editor();
        $c = $d['config'];
        $this->assertStringContainsString('<div class="announce">Free worldwide shipping on orders over $99</div>', $this->home());

        $c['settings']['header']['announcement_messages'] = "Free shipping over \$99\n\n30-day returns\nGift-ready packaging";
        $c['settings']['header']['announcement_style'] = 'ink';
        $this->publish($d, $c);
        $html = $this->home();
        $this->assertSame(3, substr_count($html, 'class="ann-msg"'));
        $this->assertStringContainsString('announce announce-rotator ann-ink', $html);
        $this->assertStringNotContainsString('Free worldwide shipping on orders over $99', $html);   // the list replaces it
    }

    public function test_footer_columns_social_links_newsletter_and_payments(): void
    {
        $this->as()->putJson('/api/admin/menus/footer', ['items' => [
            ['title' => 'Customer care', 'type' => 'url', 'url' => '/pages/care', 'children' => [
                ['title' => 'Shipping policy', 'type' => 'url', 'url' => '/pages/shipping'],
                ['title' => 'Ring sizes', 'type' => 'url', 'url' => '/pages/sizes'],
            ]],
            ['title' => 'Journal', 'type' => 'url', 'url' => '/blogs/news'],
        ]])->assertOk();

        $d = $this->editor();
        $c = $d['config'];
        $c['settings']['footer'] = [...$c['settings']['footer'], 'layout' => 'columns', 'instagram' => 'https://instagram.com/shopa',
            'tiktok' => 'javascript:alert(1)', 'show_newsletter' => true, 'newsletter_heading' => 'Letters from the studio'];
        $this->publish($d, $c);
        $saved = $this->editor()['config']['settings']['footer'];
        $this->assertSame('', $saved['tiktok']);   // url fields drop javascript: and the like

        $html = $this->home();
        $this->assertMatchesRegularExpression('~<summary>Customer care</summary>\s*<ul>\s*<li><a href="/pages/shipping">Shipping policy</a></li>\s*<li><a href="/pages/sizes">Ring sizes</a></li>~', $html);
        $this->assertMatchesRegularExpression('~<summary>Quick links</summary>\s*<ul>\s*<li><a href="/blogs/news">Journal</a></li>~', $html);
        $this->assertStringContainsString('href="https://instagram.com/shopa"', $html);
        $this->assertStringContainsString('aria-label="Instagram"', $html);
        $this->assertStringNotContainsString('aria-label="TikTok"', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringContainsString('Letters from the studio', $html);
        $this->assertStringContainsString('action="/newsletter#footer-newsletter"', $html);
        $this->assertDoesNotMatchRegularExpression('/\p{sc=Han}/u', $html);

        // Default (centred) footer: the flat link row as before
        $c['settings']['footer']['layout'] = 'centered';
        $this->publish($d, $c);
        $html = $this->home();
        $this->assertStringNotContainsString('class="fcol"', $html);
        $this->assertStringContainsString('<nav class="footer-links"', $html);
    }

    public function test_second_picture_on_hover_and_card_badges(): void
    {
        Storage::fake(config('lumee.media_disk'));
        $this->pictured('Two Tone Ring', 2);
        $this->pictured('Single Stud', 1);

        $d = $this->editor();
        $c = $d['config'];
        $c['sections'] = [$this->block($d, 'featured_products', [], 'fp')];
        $this->publish($d, $c);
        $this->assertStringNotContainsString('class="img-alt"', $this->home());   // default: today's zoom

        $c['settings']['cards'] = ['hover' => 'second_image', 'price_color' => 'ink', 'badge_style' => 'outline', 'show_new_badge' => 14];
        $this->publish($d, $c);
        $html = $this->home();
        $this->assertSame(1, substr_count($html, 'class="img-alt"'));   // only the product with two pictures
        $this->assertStringContainsString('hover-second_image price-ink badges-outline', $html);
        $this->assertSame(2, substr_count($html, 'class="badge badge-new"'));

        // Collection pages (not loaded by SectionData) get the second picture too
        $this->assertSame(1, substr_count($this->front()->get(self::HOST.'/collections/all')->getContent(), 'class="img-alt"'));
    }

    public function test_product_pictures_load_in_one_query_however_many_products(): void
    {
        $d = $this->editor();
        $c = $d['config'];
        $c['settings']['cards']['hover'] = 'second_image';
        $c['sections'] = [$this->block($d, 'featured_products', ['limit' => 16], 'fp'), $this->block($d, 'promo_grid', [], 'pg')];
        $this->publish($d, $c);

        $count = function () {
            app()->forgetInstance(\App\Themes\SectionData::class);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->home();
            $n = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], '"product_images"'))->count();
            DB::disableQueryLog();

            return $n;
        };
        $this->product(['title' => 'One']);
        $this->product(['title' => 'Two']);
        $few = $count();
        foreach (range(3, 9) as $i) {
            $this->product(['title' => "Ring $i"]);
        }
        $this->assertSame($few, $count());
        $this->assertGreaterThan(0, $few);
    }

    public function test_hero_layouts_and_old_configs(): void
    {
        $d = $this->editor();
        $c = $d['config'];
        $c['sections'] = [$this->block($d, 'hero', ['layout' => 'split_right', 'button2_label' => 'Gift guide', 'button2_link' => '/pages/gifts', 'height' => 'full'], 'h')];
        $this->publish($d, $c);
        $html = $this->home();
        // No picture and no product photos: shoppers get the centred copy (no empty frame), both buttons
        $this->assertStringNotContainsString('class="hs-ph"', $html);
        $this->assertStringContainsString('href="/pages/gifts"', $html);
        $this->assertStringContainsString('--hero-h: 100svh', $html);

        // The editor preview shows the frame to fill
        parse_str((string) parse_url($this->editor()['preview_url'], PHP_URL_QUERY), $q);
        $this->assertStringContainsString('class="hs-ph"', $this->front()->get(self::HOST.'/?_preview='.$q['_preview'])->assertOk()->getContent());

        // A config saved before these fields existed renders as today
        $old = $this->block($d, 'hero', [], 'h2');
        foreach (['layout', 'content_position', 'text_color', 'mobile_image', 'video_url', 'button2_label', 'button2_link', 'overlay_style'] as $k) {
            unset($old['settings'][$k]);
        }
        $c['sections'] = [$old];
        unset($c['settings']['cards'], $c['settings']['header']['layout'], $c['settings']['header']['sticky']);
        $this->publish($d, $c);
        $html = $this->home();
        $this->assertStringContainsString('<section class="hero"', $html);
        $this->assertStringContainsString('<header class="site" data-section-id="header">', $html);   // no layout / sticky classes
        $this->assertStringNotContainsString('class="hero-actions"', $html);
    }
}
