<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Themes\ThemeContext;
use App\Themes\ThemeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Neutral CSS variable names (phase 3, K7) next to the old ones, with the same literal values. */
class ThemeNeutralCssVarsTest extends TestCase
{
    use RefreshDatabase;

    private function context(string $theme, array $settings): ThemeContext
    {
        $config = app(ThemeService::class)->sanitize($theme, ['settings' => $settings], checkMedia: false);

        $store = (new Store(['name' => 'Shop']))->forceFill(['id' => 1]);

        return new ThemeContext($store, $config, [], false, $theme);
    }

    /** "--name: value;" pairs of a declaration list. */
    private static function vars(string $css): array
    {
        preg_match_all('/(--[a-z0-9-]+):\s*([^;]+);/', $css, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as [, $k, $v]) {
            $out[$k] = trim($v);
        }

        return $out;
    }

    public function test_root_variables_carry_both_names(): void
    {
        foreach (['aurora', 'maison', 'bold'] as $theme) {
            $vars = self::vars($this->context($theme, ['colors' => ['primary' => '#7A4B3A', 'accent' => '#F2B5BC']])->cssVariables());
            foreach (ThemeContext::NEUTRAL_VARS as $new => $old) {
                $this->assertArrayHasKey($new, $vars, "$theme $new");
                $this->assertSame($vars[$old], $vars[$new], "$theme $new = $old");
                $this->assertStringNotContainsString('var(', $vars[$new]);
            }
        }
        $vars = self::vars($this->context('aurora', ['colors' => ['primary' => '#7A4B3A', 'background' => '#FDFBF9']])->cssVariables());
        $this->assertSame('#7A4B3A', $vars['--color-primary']);
        $this->assertSame('#FDFBF9', $vars['--color-bg']);
        $this->assertStringStartsWith("'Cormorant Garamond'", $vars['--font-heading']);
    }

    public function test_scheme_rules_carry_both_names_and_the_surface(): void
    {
        $css = $this->context('aurora', ['schemes' => ['s3_background' => '#101820', 's3_text' => '#F2EEE8', 's3_button' => '#D8BF8F', 's3_button_text' => '#101820']])->styleCss();
        $this->assertSame(1, preg_match('/\.blk\.scheme-s3 \{([^}]*)\}/', $css, $m));
        $vars = self::vars($m[1]);
        $this->assertSame('#101820', $vars['--color-bg']);
        $this->assertSame('#101820', $vars['--ivory']);
        $this->assertSame('#101820', $vars['--color-surface']);
        $this->assertSame('#F2EEE8', $vars['--color-text']);
        $this->assertSame('#D8BF8F', $vars['--color-primary']);
        foreach (ThemeContext::NEUTRAL_VARS as $new => $old) {
            if (isset($vars[$old])) {
                $this->assertSame($vars[$old], $vars[$new], "scheme $new = $old");
            }
        }
        $this->assertStringContainsString('--color-bg', $css);
    }

    public function test_preview_css_endpoint_returns_the_neutral_names(): void
    {
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->withHeaders(['Authorization' => 'Bearer '.$res['token'], 'X-Store-Id' => (string) $res['stores'][0]['id'], 'Accept' => 'application/json'])
            ->postJson('/api/admin/theme/preview-css', ['settings' => ['colors' => ['background' => '#FAFAFA']]])->assertOk()
            ->assertSee('--color-bg: #FAFAFA;', false)->assertSee('--ivory: #FAFAFA;', false);
    }
}
