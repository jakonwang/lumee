<?php

namespace Tests\Unit;

use App\Support\SafeHtml;
use PHPUnit\Framework\TestCase;

/** Rich text and custom HTML of theme sections: strict allowlists, stable output. */
class SafeHtmlTest extends TestCase
{
    public function test_rich_text_keeps_formatting_and_drops_everything_else(): void
    {
        $out = SafeHtml::richText('<h2 style="color:red">Title</h2><p onclick="x()">Hi <strong>bold</strong> <em>it</em> <s>old</s> <u>u</u></p>'
            .'<ul><li>One</li></ul><blockquote>Q</blockquote><script>alert(1)</script><style>p{}</style><iframe src="https://www.youtube.com/embed/x"></iframe>'
            .'<svg><script>alert(2)</script></svg><div>unwrapped <span>text</span></div><img src="https://x/y.png" onerror="alert(3)">');

        $this->assertSame('<h2>Title</h2><p>Hi <strong>bold</strong> <em>it</em> <s>old</s> <u>u</u></p><ul><li>One</li></ul><blockquote>Q</blockquote>unwrapped text', $out);
    }

    public function test_links_keep_safe_targets_only_and_blank_gets_rel(): void
    {
        $out = SafeHtml::richText('<p><a href="javascript:alert(1)">a</a> <a href=" jav&#x61;script:alert(1)">b</a> <a href="data:text/html,x">c</a>'
            .' <a href="/collections/all" target="_blank" rel="opener">d</a> <a href="https://x.test/p" target="_top">e</a> <a href="mailto:a@b.c">f</a> <a href="tel:+123">g</a> <a href="#faq">h</a> <a href="//evil.test">i</a></p>');

        $this->assertStringNotContainsString('javascript', $out);
        $this->assertStringNotContainsString('data:', $out);
        $this->assertStringNotContainsString('//evil', $out);
        $this->assertStringContainsString('<a href="/collections/all" target="_blank" rel="noopener noreferrer">d</a>', $out);
        $this->assertStringContainsString('<a href="https://x.test/p">e</a>', $out);
        $this->assertStringContainsString('<a href="mailto:a@b.c">f</a>', $out);
        $this->assertStringContainsString('<a href="tel:+123">g</a>', $out);
        $this->assertStringContainsString('<a href="#faq">h</a>', $out);
    }

    public function test_plain_text_becomes_paragraphs_and_output_is_stable(): void
    {
        $this->assertSame('<p>Line 1<br>Line 2</p><p>Tom &amp; Jerry &lt;3</p>', SafeHtml::richText("Line 1\nLine 2\n\nTom & Jerry <3"));
        $this->assertSame('', SafeHtml::richText("  \n "));
        foreach (['<p>Héllo &amp; “quotes” 中文</p>', '<p><a href="/x" target="_blank">x</a></p>', 'Plain & simple', '<ul><li>a<li>b</ul><p>open'] as $in) {
            $once = SafeHtml::richText($in);
            $this->assertSame($once, SafeHtml::richText($once), $in);
        }
        $this->assertSame('<p>a</p>', SafeHtml::plainToRich('a'));
    }

    public function test_custom_html_allows_layout_images_and_video_iframes_only(): void
    {
        $out = SafeHtml::customHtml('<section class="promo big" id="x" style="color:red" data-x="1" role="region" aria-label="Promo">'
            .'<h1>Big</h1><img src="https://cdn.test/a.jpg" alt="A" width="300" height="200" loading="lazy" onerror="x"><img src="http://cdn.test/b.jpg"><img src="javascript:x">'
            .'<iframe src="https://www.youtube.com/embed/abc" width="560" height="315" allowfullscreen onload="x" title="Video"></iframe>'
            .'<iframe src="https://player.vimeo.com/video/123"></iframe><iframe src="https://evil.test/embed"></iframe><iframe src="https://www.youtube.com/embedx"></iframe>'
            .'<table><tr><td>cell</td></tr></table><form><input name="q"></form><object data="x"></object><a href="https://ok.test" class="btn">go</a></section>');

        $this->assertStringContainsString('<section class="promo big" aria-label="Promo" role="region">', $out);
        $this->assertStringContainsString('<img src="https://cdn.test/a.jpg" alt="A" width="300" height="200" loading="lazy">', $out);
        $this->assertStringContainsString('<iframe src="https://www.youtube.com/embed/abc" width="560" height="315" title="Video" allowfullscreen', $out);
        $this->assertStringContainsString('<iframe src="https://player.vimeo.com/video/123"></iframe>', $out);
        $this->assertStringContainsString('<td>cell</td>', $out);
        $this->assertStringContainsString('<a href="https://ok.test" class="btn">go</a>', $out);
        foreach (['http://cdn', 'javascript', 'evil.test', 'embedx', 'onerror', 'onload', 'style=', 'data-x', 'id="x"', '<form', '<input', '<object'] as $bad) {
            $this->assertStringNotContainsString($bad, $out, $bad);
        }
        $this->assertSame($out, SafeHtml::customHtml($out));
    }

    public function test_limit_keeps_markup_well_formed(): void
    {
        $html = '<p>'.str_repeat('word ', 300).'</p><p><strong>end</strong></p>';
        $out = SafeHtml::limit($html, 200);
        $this->assertLessThanOrEqual(200, mb_strlen($out));
        $this->assertStringStartsWith('<p>word', $out);
        $this->assertStringEndsWith('</p>', $out);
    }
}
