<?php

namespace App\Operator\Toolkit;

use App\Content\ContentAi;
use App\Content\ContentScorer;
use App\Content\ContentVersions;
use App\I18n\Localization;
use App\Markets\TranslateMarketProducts;
use App\Models\Market;
use App\Models\OperatorAction;
use App\Models\Product;
use App\Models\ProductContentVersion;
use App\Models\Translation;
use App\Operator\Tools;
use App\Storefront\PageCache;
use RuntimeException;

/**
 * Product copy (商品文案改写与多市场翻译): the weakest product pages by content score, AI rewrites in the brand's voice
 * (App\Content\ContentAi) saved as a new version (App\Content\ContentVersions keeps the previous one, so undo restores
 * it) and translations for each country site's languages (App\Markets\TranslateMarketProducts).
 */
class Content extends ToolkitGroup
{
    public const FOCUS = ['title', 'description', 'seo', 'all'];

    public const SYNC_PRODUCTS = 5;   // translate_products with product_ids: done right away; else queued

    public static function meta(): array
    {
        return [
            'list_weak_content' => ['area' => 'content', 'risk' => 'read', 'label' => '查看待优化文案'],
            'rewrite_product_content' => ['area' => 'content', 'limit' => 'rewrites_per_day', 'period' => 'day', 'risk' => 'low', 'default' => 'auto', 'undo' => true, 'label' => '改写商品文案'],
            'translate_products' => ['area' => 'content', 'limit' => 'translation_batches_per_day', 'period' => 'day', 'risk' => 'low', 'default' => 'auto', 'undo' => false, 'label' => '翻译商品到市场语言'],
        ];
    }

    public function definitions(Tools $ctx, array $settings): array
    {
        return [
            self::def($ctx, 'list_weak_content', 'Products on sale with the weakest pages (content score 0–100 with what is missing: title, images, description, specs, translations, SEO), plus per country-site language the products still without a translation.', [
                'limit' => ['type' => 'integer', 'description' => '1–30'],
            ]),
            self::def($ctx, 'rewrite_product_content', 'Rewrite one product\'s title, description and/or SEO text with AI in the brand\'s voice, in the default language or a market\'s language (market_id). Facts are kept, nothing is invented; the previous version is saved (undo). Returns the content score before and after.', [
                'product_id' => ['type' => 'integer'],
                'focus' => ['type' => 'string', 'enum' => self::FOCUS],
                'market_id' => ['type' => ['integer', 'null'], 'description' => 'null = the store\'s default language'],
                'reason' => self::reason(),
            ], ['product_id', 'focus']),
            self::def($ctx, 'translate_products', 'Translate products into a country site\'s languages (title, description, SEO) with AI. With product_ids (up to '.self::SYNC_PRODUCTS.') it is done now; without, every missing product of the site is queued in the background. Existing translations are kept.', [
                'market_id' => ['type' => 'integer'],
                'product_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                'reason' => self::reason(),
            ], ['market_id']),
        ];
    }

    public function act(string $name, array $in, int $remaining): array
    {
        return match ($name) {
            'list_weak_content' => [$this->weak(max(1, min(30, (int) ($in['limit'] ?? 15))))],
            'rewrite_product_content' => $this->rewrite($in),
            'translate_products' => $this->translate($in),
        };
    }

    public function undo(OperatorAction $a): void
    {
        $u = (array) $a->undo;
        $product = Product::find((int) ($u['product_id'] ?? 0)) ?? throw new RuntimeException('商品已经不存在了');
        if (! empty($u['version_id'])) {
            $v = ProductContentVersion::where('product_id', $product->id)->find((int) $u['version_id']) ?? throw new RuntimeException('找不到之前的版本');
            app(ContentVersions::class)->restore($product, $v);
        } else {   // a translation that didn't exist before: remove what the AI wrote
            Translation::where('type', 'product')->where('resource_id', $product->id)->where('locale', (string) $u['locale'])
                ->whereIn('field', ['title', 'description', 'seo_title', 'seo_description'])->delete();
        }
        app(ContentScorer::class)->rescore($this->store(), $product->fresh());
    }

    private function weak(int $limit): array
    {
        $scorer = app(ContentScorer::class);
        $store = $this->store();
        $products = Product::where('status', 'active')->orderByRaw('content_score IS NULL DESC')->orderBy('content_score')->limit($limit)->get();
        $missing = collect(TranslateMarketProducts::todo($store, 30))->groupBy(fn ($pair) => $pair[1])
            ->map(fn ($g) => ['products' => $g->count(), 'product_ids' => $g->map(fn ($p) => $p[0]->id)->values()->all()]);

        return [
            'products' => $products->map(function (Product $p) use ($scorer, $store) {
                $s = $scorer->score($store, $p);

                return ['product_id' => $p->id, 'title' => $p->getRawOriginal('title'), 'score' => $s['score'],
                    'missing' => array_values(array_filter(array_column($s['checks'], 'message')))];
            })->sortBy('score')->values()->all(),
            'missing_translations' => $missing->all(),
            'markets' => Market::where('enabled', true)->get()->map(fn ($m) => ['market_id' => $m->id, 'name' => $m->name, 'languages' => $m->languages()])->all(),
        ];
    }

    /** null = the store's default language */
    private function locale(mixed $marketId): ?string
    {
        if (! $marketId) {
            return null;
        }
        $m = Market::find((int) $marketId) ?? throw new RuntimeException('找不到这个市场');
        $locale = $m->default_locale;

        return $locale === Localization::storeDefault($this->store()) ? null : $locale;
    }

    private function rewrite(array $in): array
    {
        $store = $this->store();
        $product = Product::find((int) ($in['product_id'] ?? 0)) ?? throw new RuntimeException('找不到这个商品');
        $focus = in_array($in['focus'] ?? 'all', self::FOCUS, true) ? $in['focus'] ?? 'all' : 'all';
        $locale = $this->locale($in['market_id'] ?? null);
        $scorer = app(ContentScorer::class);
        $before = $scorer->score($store, $product)['score'];

        $s = app(ContentAi::class)->suggest($store, $product, $locale ?? Localization::storeDefault($store));
        $fields = array_filter([
            'title' => in_array($focus, ['title', 'all'], true) ? $s['title'] : null,
            'description' => in_array($focus, ['description', 'all'], true) ? $s['description'] : null,
            'seo_title' => in_array($focus, ['seo', 'all'], true) ? $s['seo_title'] : null,
            'seo_description' => in_array($focus, ['seo', 'all'], true) ? $s['seo_description'] : null,
        ], fn ($v) => $v !== null && trim($v) !== '');
        if (! $fields) {
            throw new RuntimeException('AI 没有写出可用的内容');
        }
        $last = (int) ProductContentVersion::where('product_id', $product->id)->max('id');
        app(ContentVersions::class)->apply($product, $locale, $fields, 'before_ai');
        $version = ProductContentVersion::where('product_id', $product->id)->where('id', '>', $last)->latest('id')->value('id');
        $after = $scorer->rescore($store, $product->fresh());
        PageCache::bump($store->id);

        return [['product_id' => $product->id, 'language' => $locale ?? Localization::storeDefault($store), 'focus' => $focus, 'title' => $fields['title'] ?? $product->getRawOriginal('title'),
            'score_before' => $before, 'score_after' => $after, 'notes' => array_slice($s['notes'], 0, 5)],
            ['product', $product->id], ['product_id' => $product->id, 'locale' => $locale, 'version_id' => $version]];
    }

    private function translate(array $in): array
    {
        $store = $this->store();
        $market = Market::find((int) ($in['market_id'] ?? 0)) ?? throw new RuntimeException('找不到这个市场');
        $languages = array_values(array_diff($market->languages(), [Localization::storeDefault($store)]));
        if (! $languages) {
            throw new RuntimeException('这个市场用的是店铺默认语言，不需要翻译');
        }
        $ids = array_slice(array_map('intval', (array) ($in['product_ids'] ?? [])), 0, self::SYNC_PRODUCTS);
        if (! $ids) {
            TranslateMarketProducts::dispatch($store->id);

            return [['market' => $market->name, 'languages' => $languages, 'queued' => true, 'missing' => count(TranslateMarketProducts::todo($store, 1000)),
                'note' => '已在后台排队翻译，已有的翻译会保留']];
        }
        $ai = app(ContentAi::class);
        $versions = app(ContentVersions::class);
        $done = [];
        foreach (Product::whereIn('id', $ids)->where('status', 'active')->get() as $p) {
            foreach ($languages as $locale) {
                if (Translation::where('type', 'product')->where('resource_id', $p->id)->where('locale', $locale)->where('field', 'title')->exists()) {
                    continue;   // keep what is there (rewrite_product_content improves it)
                }
                $s = $ai->suggest($store, $p, $locale);
                $versions->apply($p, $locale, ['title' => $s['title'], 'description' => $s['description'], 'seo_title' => $s['seo_title'], 'seo_description' => $s['seo_description']], 'before_ai');
                $done[] = ['product_id' => $p->id, 'language' => $locale, 'title' => $s['title']];
            }
        }
        PageCache::bump($store->id);

        return [['market' => $market->name, 'translated' => $done, 'note' => $done ? null : '这些商品已经有翻译了']];
    }
}
