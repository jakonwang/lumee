<?php

namespace Tests\Feature;

use App\Models\StoreTheme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Live preview of colors / fonts / style in the theme editor: POST /theme/preview-css. */
class ThemePreviewCssTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        config(['lumee.default_theme' => 'aurora']);
        $this->a = $this->register('a@example.com', 'Shop A');
    }

    private function register(string $email, string $store): array
    {
        $res = $this->postJson('/api/admin/auth/register', [
            'name' => 'M', 'email' => $email, 'password' => 'secret-pass', 'store_name' => $store,
        ])->assertCreated();

        return ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
    }

    private function as(array $m): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$m['token'], 'X-Store-Id' => (string) $m['store_id']]);
    }

    private function settings(array $m): array
    {
        return $this->as($m)->getJson('/api/admin/theme')->assertOk()->json('config.settings');
    }

    public function test_returns_css_for_the_sent_settings_without_saving(): void
    {
        $theme = $this->as($this->a)->getJson('/api/admin/theme')->assertOk();
        $settings = $theme->json('config.settings');
        $settings['colors']['primary'] = '#336699';
        $settings['typography']['heading_font'] = $theme->json('schema.settings.typography.fields.heading_font.default');
        $settings['style']['buttons'] = 'square';

        $res = $this->as($this->a)->postJson('/api/admin/theme/preview-css', ['id' => $theme->json('id'), 'settings' => $settings])->assertOk();

        $this->assertStringContainsString('--rose-gold-500: #336699;', $res->json('css'));
        $this->assertStringStartsWith(':root{', $res->json('css'));
        $this->assertStringContainsString('.btn { border-radius: 0; }', $res->json('css'));
        $this->assertStringContainsString('--rose-gold-500: #336699;', $res->json('variables'));
        $this->assertStringContainsString('.btn { border-radius: 0; }', $res->json('style'));
        $this->assertStringNotContainsString('--rose-gold-500: #336699;', $res->json('style'));
        $this->assertStringStartsWith('https://fonts.googleapis.com/css2?', $res->json('fonts_url'));

        // Nothing was saved
        $this->assertSame('#B08A78', $this->settings($this->a)['colors']['primary']);
        $this->as($this->a)->getJson('/api/admin/theme')->assertJsonPath('has_unpublished_changes', false);
    }

    public function test_invalid_values_fall_back_to_defaults_and_never_reach_the_css(): void
    {
        $settings = $this->settings($this->a);
        $settings['colors']['primary'] = 'red; } body { display:none';
        $settings['colors']['text'] = '#12345G';
        $settings['typography']['heading_font'] = "Comic Sans'; } body{";
        $settings['style']['buttons'] = '} * { display:none } .x {';
        $settings['style']['radius'] = '999';

        $css = $this->as($this->a)->postJson('/api/admin/theme/preview-css', ['settings' => $settings])->assertOk()->json('css');

        $this->assertStringContainsString('--rose-gold-500: #B08A78;', $css);
        $this->assertStringNotContainsString('body { display:none', $css);
        $this->assertStringNotContainsString('* { display:none }', $css);
        $this->assertStringNotContainsString('Comic Sans', $css);
        $this->assertStringNotContainsString('#12345G', $css);
        $this->assertStringNotContainsString('999px', $css);
        $this->assertStringNotContainsString('.btn { border-radius', $css);   // default buttons: no rule
    }

    public function test_preview_page_carries_the_live_css_helper_and_no_chinese(): void
    {
        $url = $this->as($this->a)->getJson('/api/admin/theme')->assertOk()->json('preview_url');
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        $html = $this->get($url)->assertOk()->getContent();
        $this->assertStringContainsString('lumee-section-bar', $html);
        $this->assertStringContainsString('lumee:section-action', $html);
        $this->assertDoesNotMatchRegularExpression('/\p{sc=Han}/u', $html);
    }

    public function test_returns_the_cleaned_theme_custom_css(): void
    {
        $settings = $this->settings($this->a);
        $this->assertSame('', $settings['custom']['css']);
        $this->assertSame('', $this->as($this->a)->postJson('/api/admin/theme/preview-css', ['settings' => $settings])->assertOk()->json('custom_css'));

        $settings['custom']['css'] = ".hero { color: #123456 } </style><script>alert(1)</script> @import url(https://evil.example/x.css); .x { background: url(javascript:alert(1)); width: expression(alert(1)) } .y { color: red";
        $css = $this->as($this->a)->postJson('/api/admin/theme/preview-css', ['settings' => $settings])->assertOk()->json('custom_css');

        $this->assertStringContainsString('.hero { color: #123456 }', $css);
        $this->assertStringNotContainsString('<', $css);
        $this->assertStringNotContainsString('@import', $css);
        $this->assertStringNotContainsString('javascript', $css);
        $this->assertStringNotContainsString('expression(', $css);
        $this->assertStringNotContainsString('.y', $css);   // an unfinished rule is left out
        // Nothing was saved
        $this->assertSame('', $this->settings($this->a)['custom']['css']);
    }

    public function test_requires_login_settings_and_own_theme(): void
    {
        $this->postJson('/api/admin/theme/preview-css', ['settings' => []])->assertUnauthorized();

        $this->as($this->a)->postJson('/api/admin/theme/preview-css', [])->assertUnprocessable();

        // Another store's library theme: not found
        $b = $this->register('b@example.com', 'Shop B');
        $bTheme = $this->as($b)->getJson('/api/admin/theme')->assertOk()->json('id');
        $this->assertNotNull(StoreTheme::withoutGlobalScope('store')->find($bTheme));
        $this->as($this->a)->postJson('/api/admin/theme/preview-css', ['id' => $bTheme, 'settings' => $this->settings($this->a)])->assertNotFound();
    }
}
