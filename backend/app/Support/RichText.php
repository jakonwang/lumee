<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Product descriptions as safe HTML for the storefront. Collected and AI-written descriptions are HTML
 * (<p>, <ul>, <h3>, <table>…); only layout tags are kept, every attribute (style, on*, class…) is dropped,
 * links keep a plain http(s) href, and everything else (script, iframe, img, forms) is removed with its content
 * where it can't be shown safely. Plain text (no tags) keeps its line breaks.
 */
class RichText
{
    /** tag => keep children when the tag itself is not allowed */
    private const ALLOWED = ['p', 'br', 'ul', 'ol', 'li', 'strong', 'b', 'em', 'i', 'u', 'h2', 'h3', 'h4', 'h5', 'blockquote',
        'table', 'thead', 'tbody', 'tr', 'th', 'td', 'a', 'span', 'div', 'hr'];

    private const DROP_WITH_CONTENT = ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button', 'select', 'textarea', 'svg', 'math', 'template', 'noscript', 'head', 'title', 'meta', 'link'];

    public static function html(?string $text): string
    {
        $text = trim((string) $text);
        if ($text === '') {
            return '';
        }
        if (! preg_match('/<\s*[a-z][^>]*>/i', $text)) {
            return nl2br(e($text), false);   // plain text
        }

        $doc = new DOMDocument;
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><div id="rt-root">'.$text.'</div>', LIBXML_NONET | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $root = $doc->getElementById('rt-root');
        if (! $root) {
            return nl2br(e(strip_tags($text)), false);
        }
        self::clean($root);

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }

        return trim($out);
    }

    private static function clean(DOMNode $node): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                if (in_array($tag, self::DROP_WITH_CONTENT, true)) {
                    $node->removeChild($child);
                    continue;
                }
                self::clean($child);
                if (! in_array($tag, self::ALLOWED, true)) {
                    // Unknown tag: keep what's inside it
                    while ($child->firstChild) {
                        $node->insertBefore($child->firstChild, $child);
                    }
                    $node->removeChild($child);
                    continue;
                }
                $href = $tag === 'a' ? trim($child->getAttribute('href')) : '';
                foreach (iterator_to_array($child->attributes) as $attr) {
                    $child->removeAttribute($attr->nodeName);
                }
                if ($tag === 'a') {
                    if (preg_match('#^https?://#i', $href)) {
                        $child->setAttribute('href', $href);
                        $child->setAttribute('rel', 'nofollow noopener');
                        $child->setAttribute('target', '_blank');
                    }
                }
            } elseif ($child->nodeType === XML_COMMENT_NODE || $child->nodeType === XML_PI_NODE) {
                $node->removeChild($child);
            }
        }
    }
}
