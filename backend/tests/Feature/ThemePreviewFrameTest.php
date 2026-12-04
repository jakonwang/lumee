<?php

namespace Tests\Feature;

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Who may frame storefront pages (the theme editor preview, the theme library thumbnail): the store
 * itself, the admin URL and every extra admin origin in LUMEE_ADMIN_ORIGINS — and nothing else.
 */
class ThemePreviewFrameTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://shop-a.lumee.localhost';

    protected function setUp(): void
    {
        parent::setUp();
        config(['lumee.storefront_scheme' => 'http', 'lumee.storefront_port' => null, 'lumee.page_cache.enabled' => false]);
        $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
    }

    private function csp(string $url): ?string
    {
        return $this->get($url)->headers->get('Content-Security-Policy');
    }

    public function test_storefront_pages_may_be_framed_by_every_admin_origin(): void
    {
        config([
            'lumee.admin_url' => 'https://admin.example.com/login',
            'lumee.admin_origins' => ' https://admin.example.net , http://localhost:5173/ ,https://ADMIN.example.com',
        ]);

        $this->assertSame(
            "frame-ancestors 'self' https://admin.example.com https://admin.example.net http://localhost:5173",
            $this->csp(self::HOST.'/'),
        );
    }

    public function test_without_extra_origins_only_the_admin_url_is_allowed(): void
    {
        config(['lumee.admin_url' => 'http://localhost:5280', 'lumee.admin_origins' => '']);

        $this->assertSame("frame-ancestors 'self' http://localhost:5280", $this->csp(self::HOST.'/'));
    }

    public function test_api_and_platform_pages_are_never_framed(): void
    {
        config(['lumee.admin_url' => 'https://admin.example.com', 'lumee.admin_origins' => 'https://admin.example.net']);

        $this->assertSame("frame-ancestors 'none'", $this->getJson('/api/admin/me')->headers->get('Content-Security-Policy'));
        $this->assertSame("frame-ancestors 'none'", $this->csp('http://lumee.localhost/'));
        // A storefront response that isn't HTML (sitemap) isn't framed either
        $this->assertSame("frame-ancestors 'none'", $this->csp(self::HOST.'/robots.txt'));
    }

    public function test_invalid_admin_origins_are_ignored(): void
    {
        config([
            'lumee.admin_url' => 'https://admin.example.com',
            'lumee.admin_origins' => implode(',', [
                'javascript:alert(1)',
                'https://admin.example.org/path',          // a path: not an origin
                'https://user:pass@admin.example.org',     // credentials
                'ftp://admin.example.org',                 // not http(s)
                "https://evil.example.org; script-src *",  // would end the directive
                '*',
                'https://*.example.org',
                'admin.example.org',                       // no scheme
                'https://ok.example.org:8443',
            ]),
        ]);

        $this->assertSame(['https://admin.example.com', 'https://ok.example.org:8443'], SecurityHeaders::adminOrigins());
        $this->assertSame("frame-ancestors 'self' https://admin.example.com https://ok.example.org:8443", $this->csp(self::HOST.'/'));
    }
}
