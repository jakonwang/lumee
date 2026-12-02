<?php

namespace Tests\Unit;

use App\Support\RichText;
use Tests\TestCase;

/** Product descriptions on the storefront: layout HTML kept, anything unsafe removed, plain text keeps its lines. */
class RichTextTest extends TestCase
{
    public function test_layout_tags_are_kept_and_attributes_dropped(): void
    {
        $html = RichText::html('<h3>Lo más destacado</h3><ul><li>Aros <strong>huggie</strong></li></ul><p onclick="x()" style="color:red">Hola</p><table><tr><th>材质</th><td>仿珍珠</td></tr></table>');
        $this->assertSame('<h3>Lo más destacado</h3><ul><li>Aros <strong>huggie</strong></li></ul><p>Hola</p><table><tr><th>材质</th><td>仿珍珠</td></tr></table>', $html);
    }

    public function test_unsafe_content_is_removed(): void
    {
        $html = RichText::html('<script>alert(1)</script><p>ok</p><img src=x onerror=alert(1)><iframe src="https://evil.test"></iframe><a href="javascript:alert(1)">x</a><a href="https://a.test/p">y</a><font color="red">keep</font>');
        $this->assertStringNotContainsString('script', $html);
        $this->assertStringNotContainsString('onerror', $html);
        $this->assertStringNotContainsString('iframe', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringContainsString('<a href="https://a.test/p" rel="nofollow noopener" target="_blank">y</a>', $html);
        $this->assertStringContainsString('keep', $html);
        $this->assertStringNotContainsString('<font', $html);
    }

    public function test_plain_text_keeps_line_breaks_and_is_escaped(): void
    {
        $this->assertSame("line 1<br>\nline &lt;2", RichText::html("line 1\nline <2"));
        $this->assertSame('', RichText::html(null));
    }
}
