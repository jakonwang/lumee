<?php

namespace App\Content;

use App\I18n\Localization;
use App\LeadFinder\LeadAi;
use App\Models\Product;
use App\Models\Store;
use App\Models\Translation;

/**
 * Rewrites a product's title, description and SEO text in one language following the brand kit
 * (voice, title pattern and length, detail-page sections, banned words). Returns a suggestion;
 * nothing is saved until the merchant accepts it (ContentVersions::apply).
 */
class ContentAi
{
    private const SECTION_NAMES = [
        'highlights' => 'Highlights (3–5 short benefit bullets)', 'details' => 'Details (what it is, how it is made)',
        'materials' => 'Materials', 'size' => 'Size & fit / dimensions', 'care' => 'Care instructions',
        'shipping' => 'Shipping & returns (only general wording, no promises the source does not make)', 'faq' => 'FAQ (2–3 questions)',
    ];

    /** @return array{title: string, description: string, seo_title: string, seo_description: string, notes: string[]} */
    public function suggest(Store $store, Product $product, string $locale): array
    {
        $k = BrandKit::for($store)->all();
        $language = Localization::languages()[$locale] ?? $locale;
        $current = ContentVersions::current($product, $locale === Localization::storeDefault($store) ? null : $locale);
        // Translating: start from the default-language text
        $source = $current['title'] ? $current : ContentVersions::current($product, null);
        $sections = implode("\n", array_map(fn ($s) => '  - '.self::SECTION_NAMES[$s], $k['sections']));
        $facts = json_encode([
            'title' => $source['title'],
            'description' => mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags(str_replace(['<br>', '</p>', '</li>'], "\n", (string) $source['description'])))), 0, 5000),
            'product_type' => $product->getRawOriginal('product_type'),
            'tags' => $product->tags,
            'options' => $product->options()->get(['name', 'values'])->map->only('name', 'values'),
        ], JSON_UNESCAPED_UNICODE);
        $banned = implode(', ', BrandKit::for($store)->bannedWords());

        $prompt = <<<TXT
        You write product copy for the online store "{$store->name}".
        Brand positioning: {$k['positioning']}
        Audience: {$k['audience']}
        Voice: {$k['voice']}

        Rewrite this product's copy in {$language}.
        - Title: {$k['title_min']}–{$k['title_max']} characters. Pattern to follow if it fits: {$k['title_pattern']}. No words from this list: {$banned}. No ALL CAPS, no emoji, no brand names we don't own.
        - Description: HTML with only <h3>, <p>, <ul>, <li>, <strong>. Use these sections, in this order, with an <h3> heading each (skip a section only when the facts give nothing for it):
        {$sections}
        - Keep every fact and number from the source. Never invent materials, certifications, measurements or claims (e.g. "hypoallergenic", "waterproof") that the source doesn't state.
        - seo_title: up to 60 characters. seo_description: up to 155 characters, a reason to click.
        - notes: things the merchant should check or add (missing facts, risky claims). Empty if none.

        Source (JSON):
        {$facts}
        TXT;

        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['title', 'description_html', 'seo_title', 'seo_description', 'notes'],
            'properties' => ['title' => ['type' => 'string'], 'description_html' => ['type' => 'string'], 'seo_title' => ['type' => 'string'],
                'seo_description' => ['type' => 'string'], 'notes' => ['type' => 'array', 'items' => ['type' => 'string']]]];
        $r = app(LeadAi::class)->json($store, $prompt, $schema, 'medium', 5000, [], null, 'content');

        return [
            'title' => trim((string) $r['title']),
            'description' => self::safeHtml((string) $r['description_html']),
            'seo_title' => mb_substr(trim((string) $r['seo_title']), 0, 70),
            'seo_description' => mb_substr(trim((string) $r['seo_description']), 0, 320),
            'notes' => array_values(array_filter((array) $r['notes'])),
        ];
    }

    /**
     * Read the product's spec values out of its description and the collected supplier page (never invented): one value
     * per attribute of the product's spec template, plus highlights / materials / care / certifications when the source
     * states them. Nothing is saved here (ProductSpecs::setValues does).
     *
     * @return array{specs: array<int, array{attribute_id: int, name: string, value: string}>, highlights: string[], materials: ?string, care: ?string, certifications: string[]}
     */
    public function extractSpecs(Store $store, Product $product): array
    {
        $specs = app(\App\Catalog\ProductSpecs::class);
        $attrs = $specs->template($product->product_line_id);
        $raw = fn (string $f) => $product->getRawOriginal($f);
        $text = fn ($html) => mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags(str_replace(['<br>', '</p>', '</li>', '</tr>'], "\n", (string) $html)))), 0, 6000);
        $collected = \App\Models\CollectedItem::where('product_id', $product->id)->latest('id')->first();
        $source = array_filter([
            'title' => $raw('title'),
            'product_type' => $raw('product_type'),
            'description' => $text($raw('description')),
            'options' => $product->options()->get(['name', 'values'])->map->only('name', 'values')->all(),
            'supplier_page' => $collected ? array_filter([
                'title' => $collected->original['title'] ?? $collected->data['title'] ?? null,
                'description' => $text($collected->original['description'] ?? $collected->data['description'] ?? ''),
                'attributes' => $collected->original['attributes'] ?? $collected->data['attributes'] ?? null,
            ]) : null,
        ]);
        $list = $attrs->map(fn ($a) => array_filter(['id' => $a->id, 'name' => $a->getRawOriginal('name'), 'unit' => $a->unit, 'type' => $a->type,
            'options' => $a->type === 'select' ? array_values((array) $a->options) : null]))->values()->all();
        $codes = implode(', ', array_keys(\App\Catalog\ProductSpecs::CERTIFICATIONS));
        $language = Localization::languages()[Localization::storeDefault($store)] ?? 'English';

        $prompt = "You fill in the structured spec sheet of a product in the online store \"{$store->name}\".\n"
            ."Use ONLY facts the source states. Never guess or invent a value, a certification or a claim; leave a spec out when the source doesn't give it.\n"
            ."- specs: for the attributes listed below, the value from the source. Numbers: just the number in the attribute's unit (convert if the source uses another unit). bool: \"yes\" or \"no\". select: exactly one of the options.\n"
            ."- highlights: up to 6 short benefit bullets in {$language}, only from stated facts.\n"
            ."- materials / care: one short paragraph each in {$language}, or empty when not stated.\n"
            ."- certifications: only ones the source explicitly names; known codes: {$codes}.\n\n"
            .'Attributes (JSON): '.json_encode($list, JSON_UNESCAPED_UNICODE)."\n\nSource (JSON):\n".json_encode($source, JSON_UNESCAPED_UNICODE);
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['specs', 'highlights', 'materials', 'care', 'certifications'],
            'properties' => [
                'specs' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['attribute_id', 'value'],
                    'properties' => ['attribute_id' => ['type' => 'integer'], 'value' => ['type' => 'string']]]],
                'highlights' => ['type' => 'array', 'items' => ['type' => 'string']],
                'materials' => ['type' => 'string'], 'care' => ['type' => 'string'],
                'certifications' => ['type' => 'array', 'items' => ['type' => 'string']],
            ]];
        $r = app(LeadAi::class)->json($store, $prompt, $schema, 'low', 3000, [], null, 'content');

        // Keep only values that fit their attribute (unknown ids, wrong types and options are dropped)
        $byId = $attrs->keyBy('id');
        $out = [];
        foreach ((array) ($r['specs'] ?? []) as $s) {
            $a = $byId[(int) ($s['attribute_id'] ?? 0)] ?? null;
            $norm = $a ? rescue(fn () => $specs->normalise($a, (string) ($s['value'] ?? '')), null, false) : null;
            if ($norm) {
                $out[$a->id] = ['attribute_id' => $a->id, 'name' => (string) $a->getRawOriginal('name'), 'value' => $norm[0]];
            }
        }

        return [
            'specs' => array_values($out),
            'highlights' => (array) (\App\Catalog\ProductSpecs::cleanHighlights($r['highlights'] ?? []) ?? []),
            'materials' => trim((string) ($r['materials'] ?? '')) ?: null,
            'care' => trim((string) ($r['care'] ?? '')) ?: null,
            'certifications' => (array) (\App\Catalog\ProductSpecs::cleanCertifications($r['certifications'] ?? []) ?? []),
        ];
    }

    /**
     * A draft answer to a shopper's product question (商品问答), in the question's language, from the product's own
     * facts only (App\Catalog\ProductQuestions::facts). When the facts don't answer it, says so and suggests contacting
     * the store instead of guessing. Nothing is saved here.
     *
     * @return array{answer: string, confident: bool, notes: string[]}
     */
    public function answerQuestion(Store $store, Product $product, string $question, ?string $locale = null): array
    {
        $k = BrandKit::for($store)->all();
        $language = Localization::languages()[$locale ?: Localization::storeDefault($store)] ?? 'the language of the question';
        $facts = json_encode(\App\Catalog\ProductQuestions::facts($product), JSON_UNESCAPED_UNICODE);
        $banned = implode(', ', BrandKit::for($store)->bannedWords());
        $prompt = <<<TXT
        You answer a shopper's public question on a product page of the online store "{$store->name}".
        Voice: {$k['voice']}
        - Answer in {$language} (the language of the question if it differs), 1–4 short sentences, friendly and specific, signed by nobody.
        - Use ONLY the product facts below. Never invent sizes, materials, certifications, delivery times, stock or promises.
        - If the facts don't answer the question, say honestly that you'll check, and invite them to contact the store; set confident to false.
        - Never promise refunds, discounts or compensation. No words from this list: {$banned}.
        - notes: what the merchant should check before publishing (empty if nothing).

        Question: {$question}

        Product facts (JSON):
        {$facts}
        TXT;
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['answer', 'confident', 'notes'],
            'properties' => ['answer' => ['type' => 'string'], 'confident' => ['type' => 'boolean'], 'notes' => ['type' => 'array', 'items' => ['type' => 'string']]]];
        $r = app(LeadAi::class)->json($store, $prompt, $schema, 'low', 1500, [], null, 'content');

        return [
            'answer' => mb_substr(trim(strip_tags((string) ($r['answer'] ?? ''))), 0, 3000),
            'confident' => (bool) ($r['confident'] ?? false),
            'notes' => array_values(array_filter((array) ($r['notes'] ?? []))),
        ];
    }

    /** Only the formatting the storefront theme styles; no attributes. */
    public static function safeHtml(string $html): string
    {
        $html = strip_tags(preg_replace('#<(script|style)[^>]*>.*?</\1>#is', '', $html), '<h3><h4><p><ul><ol><li><strong><em><br>');

        return trim(preg_replace('#<(h3|h4|p|ul|ol|li|strong|em)\b[^>]*>#i', '<$1>', $html));
    }

    /** Is there a translation row for this product + language? (used by the editor to label the source) */
    public static function translated(Product $product, string $locale): bool
    {
        return Translation::where('type', 'product')->where('resource_id', $product->id)->where('locale', $locale)->exists();
    }
}
