<?php

namespace App\Support;

use Illuminate\Support\Str;

/** Search-engine listing helpers: cleaning merchant input and building page meta. */
final class Seo
{
    /** {title, description} with whitespace collapsed; null when both are empty. */
    public static function clean(?array $seo): ?array
    {
        $title = self::line($seo['title'] ?? null, 70);
        $description = self::line($seo['description'] ?? null, 320);

        return $title === null && $description === null ? null : ['title' => $title, 'description' => $description];
    }

    /** Plain one-line text from HTML/Markdown-ish content, cut at a word boundary. */
    public static function text(?string $content, int $limit = 160): string
    {
        // Paragraphs, list items and line breaks end with a space, so "…outfits.</p><p>Material:" doesn't read "outfits.Material:"
        $content = preg_replace('#<(?:br|/p|/div|/li|/h[1-6]|/tr|/td|/th|/ul|/ol|/blockquote)\b[^>]*>#i', '$0 ', (string) $content);
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5)));

        return Str::limit($text, $limit);
    }

    private const INTRO_BLOCKS = ['hero', 'editorial_hero', 'image_text', 'rich_text', 'brand_story'];

    /**
     * The home page's listing: {title, description, image}. What the merchant wrote in store settings wins; a store
     * that left it empty is listed under its name plus the home page's main heading and its opening text, instead
     * of the bare store name twice (which tells a searcher nothing about what the shop sells).
     *
     * @param  array  $blocks  the home page's blocks, already in the shopper's language (ThemeContext::sections)
     */
    public static function home(string $name, ?array $seo, array $blocks): array
    {
        $lead = null;
        foreach ($blocks as $b) {
            $s = (array) ($b['settings'] ?? []);
            // Blocks that introduce the shop; a sale, a coupon bar or a product row can be hidden or over (flash sale)
            if (in_array($b['type'] ?? null, self::INTRO_BLOCKS, true) && self::line(($s['heading'] ?? '').($s['text'] ?? ''), 200) !== null) {
                $lead = $s;
                break;
            }
        }
        $heading = $lead ? self::text($lead['heading'] ?? null, 200) : '';
        $text = $lead ? self::text($lead['text'] ?? null, 160) : '';
        // "lumee – Gold that glows every day"; a heading that would run past what a results page shows is left out
        $named = $heading !== '' && str_contains(mb_strtolower($heading), mb_strtolower($name));
        $candidate = $heading === '' ? $name : ($named ? $heading : $name.' – '.$heading);
        $title = mb_strlen($candidate) <= 65 ? $candidate : $name;
        $description = $text !== '' ? $text : ($heading !== '' ? $heading.' – '.$name : $name);

        return [
            'title' => self::line($seo['title'] ?? null, 70) ?? $title,
            'description' => self::line($seo['description'] ?? null, 320) ?? $description,
            'image' => $lead['image'] ?? null,   // media id of the lead block's picture, if it has one
        ];
    }

    private static function line(mixed $v, int $max): ?string
    {
        $v = trim(preg_replace('/\s+/u', ' ', (string) $v));

        return $v === '' ? null : mb_substr($v, 0, $max);
    }
}
