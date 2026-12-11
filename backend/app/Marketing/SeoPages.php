<?php

namespace App\Marketing;

use App\I18n\Localization;
use App\LeadFinder\LeadAi;
use App\Markets\MarketFit;
use App\Models\Market;
use App\Models\Product;
use App\Models\ProductMarketFit;
use App\Models\ProductOpportunity;
use App\Models\SeoPage;
use App\Models\Store;
use App\Themes\SectionData;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * SEO landing pages (SEO 落地页): a page per market and keyword people search there, in the market's
 * language, with the store's matching products (best market fit first), a short local-language intro
 * and FAQ. Built from research-radar ideas (local search demand), so each country gets pages for what
 * its shoppers actually search. Claude writes the copy when the store has a key; otherwise a plain template.
 *
 * A page with fewer than MIN_PRODUCTS matching products stays a draft: thin pages hurt search ranking.
 *
 * "Alternative to {brand}" pages (a competitor is given) target people searching for another brand's alternatives:
 * the page's keyword is "{brand} alternative" in its language and the products are matched by what the store sells
 * (match_keyword). The other brand is only ever named — nothing is said about its products, prices or service, the
 * store is never called better or cheaper, and the page says it is not affiliated with that brand.
 */
class SeoPages
{
    public const MIN_PRODUCTS = 2;

    public const MAX_PRODUCTS = 24;

    /**
     * Keyword → page, for a market (null = the default site). Existing pages for the same market + keyword are refreshed, not duplicated.
     * With a competitor: an "alternative to {competitor}" page whose products are matched by $keyword.
     */
    public function generate(Store $store, ?Market $market, string $keyword, bool $withAi, ?ProductOpportunity $idea = null, ?string $competitor = null): SeoPage
    {
        $keyword = Str::limit(trim(preg_replace('/\s+/u', ' ', mb_strtolower($keyword))), 120, '');
        $locale = $market?->default_locale ?? Localization::storeDefault($store);
        $competitor = Str::limit(trim(preg_replace('/\s+/u', ' ', strip_tags((string) $competitor))), 80, '') ?: null;
        $match = $competitor ? $keyword : null;
        if ($competitor) {
            $keyword = Str::limit(mb_strtolower(sprintf(self::alternative($locale)[0], $competitor)), 120, '');
        }
        $page = SeoPage::where('market_id', $market?->id)->where('keyword', $keyword)->first()
            ?? new SeoPage(['market_id' => $market?->id, 'keyword' => $keyword, 'slug' => $this->slug($keyword, $market), 'status' => 'draft']);
        $products = $this->products($page->fill(['locale' => $locale, 'competitor' => $competitor, 'match_keyword' => $match]), $idea);

        $copy = null;
        if ($withAi && LeadAi::ready($store)) {
            $copy = $this->write($store, $market, $locale, $keyword, $products, $idea, $competitor, $match);
        }
        $copy ??= $competitor ? self::alternativeTemplate($store, $locale, $competitor, $match) : self::template($store, $market, $locale, $keyword);
        $page->fill([
            'title' => Str::limit($copy['title'], 160, ''), 'meta_description' => Str::limit($copy['meta_description'], 300, ''),
            'heading' => Str::limit($copy['heading'], 160, ''), 'intro' => self::clean($copy['intro']),
            'faq' => array_slice(array_values(array_filter($copy['faq'], fn ($f) => trim($f['q'] ?? '') !== '' && trim($f['a'] ?? '') !== '')), 0, 6),
            'ai' => $copy['ai'] ?? false, 'opportunity_id' => $idea?->id ?? $page->opportunity_id,
        ])->save();

        return $page;
    }

    /**
     * The products the page shows: pinned ones in order, else those whose title, type or tags match the
     * keyword (or the idea's local keywords), the best fit for the page's market first.
     *
     * @return Collection<int, Product>
     */
    public function products(SeoPage $page, ?ProductOpportunity $idea = null): Collection
    {
        if ($page->product_ids) {
            $ids = array_map('intval', $page->product_ids);

            return Product::active()->with(SectionData::VARIANTS)->whereIn('id', $ids)->get()->sortBy(fn ($p) => array_search($p->id, $ids))->values();
        }
        $idea ??= $page->opportunity_id ? ProductOpportunity::find($page->opportunity_id) : null;
        // An "alternative to {brand}" page shows what the store sells (match_keyword), not products named after the other brand
        $keywords = array_values(array_unique(array_filter([$page->match_keyword ?: $page->keyword, ...(array) ($idea?->ai['local_keywords'] ?? [])])));
        $fits = $page->market_id ? ProductMarketFit::where('market_id', $page->market_id)->pluck('score', 'product_id') : collect();
        $scored = [];
        foreach (Product::active()->with(SectionData::VARIANTS)->latest('id')->limit(2000)->get() as $p) {
            $text = mb_strtolower(implode(' ', [$p->title, $p->product_type, implode(' ', (array) $p->tags)]));
            $cover = max(array_map(fn ($k) => MarketFit::covers($k, $text), $keywords) ?: [0]);
            if ($cover > 0) {
                $scored[] = [$p, $cover * 100 + (int) ($fits->get($p->id) ?? 50)];
            }
        }
        usort($scored, fn ($a, $b) => $b[1] <=> $a[1]);

        return collect(array_slice(array_column($scored, 0), 0, self::MAX_PRODUCTS));
    }

    public function publish(SeoPage $page): ?string
    {
        if ($this->products($page)->count() < self::MIN_PRODUCTS) {
            return __('只有 :n 个匹配的商品，至少需要 :min 个才能发布（内容太少的页面会影响搜索排名）', ['n' => $this->products($page)->count(), 'min' => self::MIN_PRODUCTS]);
        }
        $page->forceFill(['status' => 'published', 'published_at' => $page->published_at ?? now()])->save();

        return null;
    }

    /** Full URL of a page on its site: "https://shop…/es-mx/s/fundas-de-silicona-mx". */
    public static function url(Store $store, SeoPage $page): string
    {
        $market = $page->market_id ? Market::find($page->market_id) : null;
        $prefix = $market ? $market->prefix($page->locale) : ($page->locale === Localization::storeDefault($store) ? '' : '/'.$page->locale);

        return $store->storefrontUrl().$prefix.'/s/'.rawurlencode($page->slug);
    }

    private function slug(string $keyword, ?Market $market): string
    {
        $base = Str::limit(Str::slug($keyword) ?: 'page', 110, '').($market ? '-'.$market->handle : '');
        $slug = $base;
        for ($n = 2; SeoPage::where('slug', $slug)->exists(); $n++) {
            $slug = $base.'-'.$n;
        }

        return $slug;
    }

    /** Only simple formatting survives: p, ul, ol, li, strong, em, h2, h3 — no attributes, links or scripts. */
    public static function clean(?string $html): ?string
    {
        if ($html === null || trim($html) === '') {
            return null;
        }
        $html = preg_replace('#<(script|style)[^>]*>.*?</\1>#is', '', $html);
        $html = strip_tags($html, '<p><ul><ol><li><strong><em><h2><h3><br>');

        return trim(preg_replace('#<(\w+)\s[^>]*>#', '<$1>', $html));
    }

    /** @return array{title: string, meta_description: string, heading: string, intro: string, faq: array, ai: bool} */
    private function write(Store $store, ?Market $market, string $locale, string $keyword, Collection $products, ?ProductOpportunity $idea, ?string $competitor = null, ?string $match = null): ?array
    {
        $language = Localization::languages()[$locale] ?? $locale;
        $where = $market ? $market->name.' ('.implode(', ', (array) $market->countries).')' : 'worldwide';
        $kit = \App\Content\BrandKit::for($store)->all();
        $items = $products->take(12)->map(fn ($p) => $p->title)->implode('; ');
        $hints = $idea?->ai ? json_encode(array_intersect_key($idea->ai, array_flip(['summary', 'local_keywords', 'season', 'price_band'])), JSON_UNESCAPED_UNICODE) : '';
        $rules = $competitor ? <<<TXT

        This page is for people searching for an alternative to the brand "{$competitor}". The store sells: {$match}.
        Strict rules for naming "{$competitor}":
        - Name it only to say who the page is for: in the title, the heading and at most once in the intro and once in the FAQ.
        - Say nothing about "{$competitor}" itself: not its products, prices, quality, materials, shipping, service or reputation, and no reasons people leave it.
        - Never call this store better, cheaper, the best or the top alternative, and never suggest any link or partnership with "{$competitor}".
        - Everything else is about what this store offers and neutral advice on how to compare options when choosing {$match}.

        TXT : '';
        $prompt = <<<TXT
        Write an SEO landing page for the online store "{$store->name}" (positioning: {$kit['positioning']}).
        Target search keyword: "{$keyword}". Shoppers in: {$where}. Write everything in {$language}, for local shoppers, naturally (not keyword-stuffed).
        Products on the page: {$items}
        Market notes (may be empty): {$hints}
        {$rules}
        Return:
        - title: the HTML title, 50–60 characters, starting with the keyword, ending with " | {$store->name}"
        - meta_description: 140–155 characters, what the shopper finds here and why buy here
        - heading: the H1, short, contains the keyword
        - intro: 2 short paragraphs of HTML (<p> only, <strong> allowed) about choosing these products, useful to a shopper; no invented facts, prices, certifications or shipping promises
        - faq: 3–4 questions local shoppers ask about this kind of product, each answered in 1–2 sentences, general advice only (no claims about this store's policies)
        TXT;
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['title', 'meta_description', 'heading', 'intro', 'faq'], 'properties' => [
            'title' => ['type' => 'string'], 'meta_description' => ['type' => 'string'], 'heading' => ['type' => 'string'], 'intro' => ['type' => 'string'],
            'faq' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['q', 'a'],
                'properties' => ['q' => ['type' => 'string'], 'a' => ['type' => 'string']]]],
        ]];
        try {
            $r = app(LeadAi::class)->json($store, $prompt, $schema, 'low', 3000, [], null, 'seo_pages');
        } catch (\RuntimeException $e) {
            report($e);

            return null;   // the template still makes a usable page
        }

        return ['title' => (string) $r['title'], 'meta_description' => (string) $r['meta_description'], 'heading' => (string) $r['heading'],
            'intro' => (string) $r['intro'], 'faq' => (array) $r['faq'], 'ai' => true];
    }

    /** "{brand} alternative" (the keyword), the opening line, and the not-affiliated note, in the page's language (English when we have none). */
    private static function alternative(string $locale): array
    {
        return [
            'es' => ['alternativa a %s', '¿Buscas una alternativa a %s? Descubre %s en %s, con precios en tu moneda.', '%1$s es una marca de su respectivo titular. %2$s no está afiliada ni respaldada por %1$s.'],
            'pt' => ['alternativa a %s', 'Procurando uma alternativa a %s? Veja %s na %s, com preços na sua moeda.', '%1$s é uma marca do seu respectivo titular. %2$s não é afiliada nem endossada por %1$s.'],
            'fr' => ['alternative à %s', 'Vous cherchez une alternative à %s ? Découvrez %s chez %s, avec les prix dans votre devise.', '%1$s est une marque de son propriétaire respectif. %2$s n’est ni affiliée à %1$s ni approuvée par elle.'],
            'de' => ['%s Alternative', 'Auf der Suche nach einer Alternative zu %s? Entdecken Sie %s bei %s, mit Preisen in Ihrer Währung.', '%1$s ist eine Marke des jeweiligen Inhabers. %2$s steht in keiner Verbindung zu %1$s und wird nicht von %1$s unterstützt.'],
            'it' => ['alternativa a %s', 'Cerchi un’alternativa a %s? Scopri %s su %s, con prezzi nella tua valuta.', '%1$s è un marchio del rispettivo titolare. %2$s non è affiliata né approvata da %1$s.'],
        ][$locale] ?? ['%s alternative', 'Looking for an alternative to %s? See %s at %s, with prices in your currency.', '%1$s is a trademark of its owner. %2$s is not affiliated with or endorsed by %1$s.'];
    }

    /** The note under an "alternative to" page: whose trademark it is and that the store has nothing to do with it. Null for other pages. */
    public static function disclaimer(Store $store, SeoPage $page): ?string
    {
        return $page->competitor ? sprintf(self::alternative($page->locale)[2], $page->competitor, $store->name) : null;
    }

    /** No AI: the plain "alternative to {brand}" page. It names the brand and says nothing else about it. */
    public static function alternativeTemplate(Store $store, string $locale, string $competitor, string $match): array
    {
        $t = self::alternative($locale);
        $heading = Str::ucfirst(sprintf($t[0], $competitor));
        $line = sprintf($t[1], $competitor, $match, $store->name);

        return ['title' => $heading.': '.Str::ucfirst($match).' | '.$store->name, 'meta_description' => $line, 'heading' => $heading,
            'intro' => '<p>'.e($line).'</p>', 'faq' => [], 'ai' => false];
    }

    /** No AI: a short, honest page in the market's language (English for languages we have no template for). */
    public static function template(Store $store, ?Market $market, string $locale, string $keyword): array
    {
        $k = Str::ucfirst($keyword);
        $t = [
            'en' => ['%s | %s', 'Shop %s at %s: our current selection, with prices in your currency.', '<p>Browse our selection of %s, chosen for shoppers in %s.</p>', 'your country'],
            'es' => ['%s | %s', 'Compra %s en %s: nuestra selección actual, con precios en tu moneda.', '<p>Descubre nuestra selección de %s, elegida para compradores de %s.</p>', 'tu país'],
            'pt' => ['%s | %s', 'Compre %s na %s: nossa seleção atual, com preços na sua moeda.', '<p>Veja nossa seleção de %s, escolhida para compradores de %s.</p>', 'seu país'],
            'fr' => ['%s | %s', 'Achetez %s chez %s : notre sélection actuelle, avec les prix dans votre devise.', '<p>Découvrez notre sélection de %s, choisie pour les acheteurs de %s.</p>', 'votre pays'],
            'de' => ['%s | %s', '%s bei %s kaufen: unsere aktuelle Auswahl, mit Preisen in Ihrer Währung.', '<p>Entdecken Sie unsere Auswahl an %s, ausgewählt für Kunden in %s.</p>', 'Ihrem Land'],
            'it' => ['%s | %s', 'Acquista %s su %s: la nostra selezione attuale, con prezzi nella tua valuta.', '<p>Scopri la nostra selezione di %s, scelta per gli acquirenti in %s.</p>', 'il tuo paese'],
        ][$locale] ?? null;
        $t ??= ['%s | %s', 'Shop %s at %s: our current selection, with prices in your currency.', '<p>Browse our selection of %s, chosen for shoppers in %s.</p>', 'your country'];

        return [
            'title' => sprintf($t[0], $k, $store->name),
            'meta_description' => sprintf($t[1], $keyword, $store->name),
            'heading' => $k,
            'intro' => sprintf($t[2], e($keyword), e($market?->name ?? $t[3])),
            'faq' => [],
            'ai' => false,
        ];
    }
}
