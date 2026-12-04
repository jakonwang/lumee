<?php

namespace Tests\Feature;

use App\Themes\SectionSlicer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Theme editor: one section of a preview page (?_preview=…&_section=id), for swapping it in place. */
class ThemeSectionSliceTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://shop-a.lumee.localhost';

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        config(['lumee.storefront_scheme' => 'http', 'lumee.storefront_port' => null, 'lumee.default_theme' => 'aurora']);
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
    }

    private function editor(): array
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id']])
            ->getJson('/api/admin/theme')->assertOk()->json();
    }

    private function front(string $url)
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->get($url);
    }

    public function test_slicer_returns_only_what_is_between_the_markers(): void
    {
        $html = '<html><!--lumee:section:header--><header>H</header><!--/lumee:section:header-->'
            .'<!--lumee:section:hero-1--><div>Hero <!--lumee:section:inner--><p>in</p><!--/lumee:section:inner--></div><!--/lumee:section:hero-1-->'
            .'<!--lumee:section:open--><p>never closed</p></html>';

        $this->assertSame('<header>H</header>', SectionSlicer::slice($html, 'header'));
        $this->assertSame('<div>Hero <!--lumee:section:inner--><p>in</p><!--/lumee:section:inner--></div>', SectionSlicer::slice($html, 'hero-1'));
        $this->assertSame('<p>in</p>', SectionSlicer::slice($html, 'inner'));
        $this->assertNull(SectionSlicer::slice($html, 'open'));        // missing end marker
        $this->assertNull(SectionSlicer::slice($html, 'hero'));        // "hero" is not "hero-1"
        $this->assertNull(SectionSlicer::slice($html, 'missing'));
        $this->assertNull(SectionSlicer::slice($html, 'Bad id'));
        $this->assertSame('', SectionSlicer::slice('<!--lumee:section:e--><!--/lumee:section:e-->', 'e'));
    }

    public function test_section_param_needs_a_valid_preview_token(): void
    {
        $d = $this->editor();
        $token = explode('_preview=', $d['preview_url'])[1];
        $first = $d['config']['sections'][0]['id'];

        // Without a token (or with a bad one) _section is ignored: the normal page
        $plain = $this->front(self::HOST."/?_section=$first")->assertOk();
        $this->assertStringContainsString('<html', $plain->getContent());
        $this->assertNull($plain->headers->get('X-Lumee-Section'));
        $this->front(self::HOST."/?_preview=nope&_section=$first")->assertOk()->assertSee('<html', false);

        // With the token: an unknown or malformed id → 404, empty
        $missing = $this->front(self::HOST."/?_preview=$token&_section=no-such-section")->assertNotFound();
        $this->assertSame('', $missing->getContent());
        $this->assertSame('no-such-section', $missing->headers->get('X-Lumee-Section'));
        $this->assertStringContainsString('no-store', $missing->headers->get('Cache-Control'));
        $this->front(self::HOST."/?_preview=$token&_section=".urlencode('<bad>'))->assertOk()->assertSee('<html', false);   // not an id: ignored

        // A section on the page: only its markup (the storefront marks sections in preview)
        $page = $this->front(self::HOST."/?_preview=$token")->assertOk()->getContent();
        $this->assertStringContainsString("<!--lumee:section:$first-->", $page);
        $slice = $this->front(self::HOST."/?_preview=$token&_section=$first")->assertOk();
        $this->assertSame($first, $slice->headers->get('X-Lumee-Section'));
        $this->assertStringContainsString('text/html', $slice->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', $slice->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('<html', $slice->getContent());
        $this->assertStringContainsString('data-section-id="'.$first.'"', $slice->getContent());
        $this->assertSame(SectionSlicer::slice($page, $first), $slice->getContent());
        $this->assertStringNotContainsString('<!--lumee:section', $this->front(self::HOST.'/')->getContent());   // never outside the preview
    }
}
