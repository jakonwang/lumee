<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Merchant-written HTML for theme sections, cleaned with a strict allowlist (DOMDocument based):
 *  - richText(): formatted text (rich text fields): p, br, strong, b, em, i, u, s, a, ul, ol, li, h2–h4, blockquote.
 *  - customHtml(): the "custom HTML" section: rich text + layout tags, images (https or same-site) and video
 *    iframes from YouTube / Vimeo only; a few harmless global attributes (class, title, aria-label, role).
 * Scripts, styles, frames from anywhere else, SVG, MathML and forms are dropped with their content; any other
 * tag is unwrapped (its text kept). Every attribute not on the list goes (on*, style, id…). Links keep only
 * relative, #anchor, http(s), mailto: and tel: targets; target="_blank" always gets rel="noopener noreferrer".
 * The output is stable: cleaning it again returns the same string.
 */
final class SafeHtml
{
    private const RICH_TAGS = ['p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'a', 'ul', 'ol', 'li', 'h2', 'h3', 'h4', 'blockquote'];

    private const HTML_TAGS = ['div', 'section', 'span', 'h1', 'h5', 'h6', 'img', 'figure', 'figcaption', 'table', 'thead', 'tbody',
        'tr', 'th', 'td', 'hr', 'small', 'sup', 'sub', 'iframe'];

    private const DROP_WITH_CONTENT = ['script', 'style', 'iframe', 'object', 'embed', 'applet', 'form', 'input', 'button', 'select',
        'option', 'textarea', 'svg', 'math', 'template', 'noscript', 'head', 'title', 'meta', 'link', 'base', 'frame', 'frameset',
        'video', 'audio', 'source', 'track', 'canvas', 'portal', 'xmp', 'plaintext', 'noembed', 'noframes'];

    private const GLOBAL_ATTRS = ['class', 'title', 'aria-label', 'role'];

    public const IFRAME_HOSTS = ['https://www.youtube.com/embed/', 'https://www.youtube-nocookie.com/embed/', 'https://player.vimeo.com/video/'];

    public static function richText(string $html): string
    {
        return self::clean($html, false);
    }

    public static function customHtml(string $html): string
    {
        return self::clean($html, true);
    }

    /** Plain text → rich text: escaped, paragraphs on blank lines, <br> on single line breaks. */
    public static function plainToRich(string $text): string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if ($text === '') {
            return '';
        }
        $paras = preg_split('/\n\s*\n/', $text) ?: [$text];

        return implode('', array_map(fn ($p) => '<p>'.str_replace("\n", '<br>', htmlspecialchars(trim($p), ENT_QUOTES | ENT_HTML5, 'UTF-8')).'</p>', $paras));
    }

    /** Clean and keep within $max characters (cut at the end; the markup stays well-formed). */
    public static function limit(string $html, int $max, bool $custom = false): string
    {
        $out = self::clean($html, $custom);
        for ($i = 0; $i < 8 && mb_strlen($out) > $max; $i++) {
            // Closing tags the cut leaves open are added back, so leave a growing margin for them
            $out = self::clean(mb_substr($out, 0, max(0, $max - 24 * $i)), $custom);
        }

        return mb_strlen($out) > $max ? '' : $out;
    }

    private static function clean(string $html, bool $custom): string
    {
        // Control characters (except tab / newline) never belong in markup
        $html = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $html) ?? '');
        if ($html === '') {
            return '';
        }
        if (! $custom && ! preg_match('/<\s*\/?\s*[a-z][^>]*>/i', $html)) {
            return self::plainToRich($html);
        }

        $doc = new DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><div id="lumee-safe-root">'.$html.'</div>', LIBXML_NONET | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $root = null;
        foreach ($doc->getElementsByTagName('div') as $div) {
            if ($div->getAttribute('id') === 'lumee-safe-root') {
                $root = $div;
                break;
            }
        }
        if (! $root) {
            return self::plainToRich(strip_tags($html));
        }
        $allowed = $custom ? [...self::RICH_TAGS, ...self::HTML_TAGS] : self::RICH_TAGS;
        self::walk($root, $allowed, $custom);

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }

        return trim($out);
    }

    private static function walk(DOMNode $node, array $allowed, bool $custom): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                $keepIframe = $custom && $tag === 'iframe' && self::iframeSrc($child->getAttribute('src')) !== null;
                if (in_array($tag, self::DROP_WITH_CONTENT, true) && ! $keepIframe) {
                    $node->removeChild($child);

                    continue;
                }
                if ($tag === 'img' && (! $custom || self::imageSrc($child->getAttribute('src')) === null)) {
                    $node->removeChild($child);

                    continue;
                }
                if (! $keepIframe) {
                    self::walk($child, $allowed, $custom);
                }
                if (! in_array($tag, $allowed, true)) {
                    while ($child->firstChild) {
                        $node->insertBefore($child->firstChild, $child);
                    }
                    $node->removeChild($child);

                    continue;
                }
                self::attributes($child, $tag, $custom);
                if ($keepIframe) {
                    while ($child->firstChild) {
                        $child->removeChild($child->firstChild);
                    }
                }
            } elseif ($child->nodeType !== XML_TEXT_NODE) {
                $node->removeChild($child);   // comments, CDATA, processing instructions
            }
        }
    }

    private static function attributes(DOMElement $el, string $tag, bool $custom): void
    {
        $old = [];
        foreach (iterator_to_array($el->attributes) as $attr) {
            $old[strtolower($attr->nodeName)] = $attr->nodeValue;
        }
        foreach (array_keys($old) as $name) {
            $el->removeAttribute($name);
        }
        $set = [];
        if ($tag === 'a') {
            $href = self::href($old['href'] ?? '');
            if ($href !== null) {
                $set['href'] = $href;
            }
            if (($old['target'] ?? null) === '_blank') {
                $set['target'] = '_blank';
                $set['rel'] = 'noopener noreferrer';
            }
        }
        if ($custom) {
            if ($tag === 'img') {
                $set['src'] = self::imageSrc($old['src'] ?? '');
                $set['alt'] = mb_substr(trim((string) ($old['alt'] ?? '')), 0, 255);
                foreach (['width', 'height'] as $k) {
                    if (preg_match('/^\d{1,4}$/', trim((string) ($old[$k] ?? '')))) {
                        $set[$k] = trim($old[$k]);
                    }
                }
                if (in_array($old['loading'] ?? null, ['lazy', 'eager'], true)) {
                    $set['loading'] = $old['loading'];
                }
            }
            if ($tag === 'iframe') {
                $set['src'] = self::iframeSrc($old['src'] ?? '');
                foreach (['width', 'height'] as $k) {
                    if (preg_match('/^\d{1,4}%?$/', trim((string) ($old[$k] ?? '')))) {
                        $set[$k] = trim($old[$k]);
                    }
                }
                if (isset($old['title'])) {
                    $set['title'] = mb_substr(trim($old['title']), 0, 200);
                }
                if (array_key_exists('allowfullscreen', $old)) {
                    $set['allowfullscreen'] = '';
                }
                if (in_array($old['loading'] ?? null, ['lazy', 'eager'], true)) {
                    $set['loading'] = $old['loading'];
                }
            }
            foreach (self::GLOBAL_ATTRS as $name) {
                if (isset($set[$name]) || ! isset($old[$name])) {
                    continue;
                }
                $v = trim((string) $old[$name]);
                $v = $name === 'class' ? trim(preg_replace('/\s+/', ' ', preg_replace('/[^A-Za-z0-9_\- ]/', '', $v))) : mb_substr($v, 0, 200);
                if ($v !== '') {
                    $set[$name] = $v;
                }
            }
        }
        foreach ($set as $name => $value) {
            if ($value !== null) {
                $el->setAttribute($name, $value);
            }
        }
    }

    /** A link target that can't run script: relative path, #anchor, http(s), mailto:, tel:. */
    public static function href(string $href): ?string
    {
        $href = trim(preg_replace('/[\x00-\x20\x7F]/u', '', $href) ?? '');

        return $href !== '' && mb_strlen($href) <= 500 && preg_match('~^(/(?!/)|#|https?://|mailto:|tel:)~i', $href) && ! preg_match('/["\'<>`]/', $href) ? $href : null;
    }

    private static function imageSrc(string $src): ?string
    {
        $src = trim($src);

        return $src !== '' && mb_strlen($src) <= 1000 && preg_match('~^(https://|/(?!/))~i', $src) && ! preg_match('/[\s"\'<>`]/', $src) ? $src : null;
    }

    private static function iframeSrc(string $src): ?string
    {
        $src = trim($src);
        if ($src === '' || mb_strlen($src) > 500 || preg_match('/[\s"\'<>`\\\\]/', $src)) {
            return null;
        }
        foreach (self::IFRAME_HOSTS as $prefix) {
            if (str_starts_with($src, $prefix) && strlen($src) > strlen($prefix)) {
                return $src;
            }
        }

        return null;
    }
}
