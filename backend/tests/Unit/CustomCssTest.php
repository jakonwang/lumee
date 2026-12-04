<?php

namespace Tests\Unit;

use App\Themes\CustomCss;
use PHPUnit\Framework\TestCase;

/** Merchant CSS: can't break out of <style>, load other sites' CSS or run script; section CSS stays in its section. */
class CustomCssTest extends TestCase
{
    public function test_break_out_and_script_attempts_are_removed(): void
    {
        $in = ".a { color: red } </style><script>alert(1)</script> .b { content: '\\3c /style\\3e' }"
            ."\n@import url(http://evil.test/x.css);\n@import 'https://evil.test/y.css';\n@charset \"utf-8\";"
            ."\n.c { width: expression(alert(1)); background: url(javascript:alert(1)); behavior: url(x.htc); -moz-binding: url(x.xml#y) }"
            ."\n.d { background: url('https://cdn.test/ok.png') } .e { background: url(/local.png) } .f { background: url(data:image/png;base64,xx) } .g { background: url(//evil.test/x.png) }"
            ."\n.h { color: blue } /* </style> */ .i { x: jajavascript:vascript:1 }";
        $out = CustomCss::clean($in, 5000);

        foreach (['<', '\\', '@import', '@charset', 'expression(', 'javascript:', 'behavior:', '-moz-binding', 'data:', '//evil', 'evil.test'] as $bad) {
            $this->assertStringNotContainsString($bad, $out, $bad);
        }
        $this->assertStringContainsString('.a { color: red }', $out);
        $this->assertStringContainsString('url("https://cdn.test/ok.png")', $out);
        $this->assertStringContainsString('url("/local.png")', $out);
        $this->assertStringContainsString('.h { color: blue }', $out);
        $this->assertSame($out, CustomCss::clean($out, 5000));   // stable
    }

    public function test_length_limit_and_control_characters(): void
    {
        $this->assertSame('.a{b:c}', CustomCss::clean(".a{b:c}\x00\x07", 100));
        $long = str_repeat('.a { color: red } ', 100);
        $out = CustomCss::clean($long, 50);
        $this->assertLessThanOrEqual(50, mb_strlen($out));
        $this->assertStringEndsWith('}', $out);
    }

    public function test_scope_prefixes_every_selector_including_media_and_root(): void
    {
        $s = '[data-section-id="faq-1"]';
        $out = CustomCss::scope(":root { --x: 1 } body .t, h2 > a:hover { color: red } html body p { margin: 0 }\n"
            ."@media (max-width: 720px) { .a, .b { display: none } }\n@supports (display:grid) { .g { display: grid } }\n"
            ."@keyframes pulse { from { opacity: 0 } to { opacity: 1 } }\n@font-face { font-family: X; src: url(https://f.test/x.woff) }\n@page { margin: 0 }\n@layer base { .l { color: red } }\n"
            .'[title="a,b"] , :is(.x, .y) .z { color: blue }', $s);

        $this->assertStringContainsString("$s { --x: 1 }", $out);
        $this->assertStringContainsString("$s .t, $s h2 > a:hover { color: red }", $out);
        $this->assertStringContainsString("$s p { margin: 0 }", $out);
        $this->assertStringContainsString("@media (max-width: 720px) {\n$s .a, $s .b { display: none }\n}", $out);
        $this->assertStringContainsString("$s .g { display: grid }", $out);
        $this->assertStringContainsString('@keyframes pulse { from { opacity: 0 } to { opacity: 1 } }', $out);
        $this->assertStringContainsString("$s [title=\"a,b\"], $s :is(.x, .y) .z { color: blue }", $out);
        $this->assertStringNotContainsString('@font-face', $out);
        $this->assertStringNotContainsString('@page', $out);
        $this->assertStringNotContainsString('@layer', $out);
        $this->assertStringNotContainsString('.l {', $out);
    }

    public function test_broken_rules_are_dropped(): void
    {
        $s = '[data-section-id="x"]';
        $this->assertSame("$s .a { color: red }", CustomCss::scope('.a { color: red } .b { color: blue', $s));
        $this->assertSame("$s .a { color: red }", CustomCss::scope('.a { color: red } @media (min-width: 1px) { .c { x: y }', $s));
        $this->assertSame("$s .a { color: red }", CustomCss::scope('} } .a { color: red } color: blue;', $s));
        $this->assertSame('', CustomCss::scope('', $s));
        $this->assertSame('.a { color: red }', CustomCss::normalize('.a{color: red} .b {'));
    }
}
