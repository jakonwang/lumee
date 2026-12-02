<?php

namespace App\Content;

use App\Goals\GoalPlanner;
use App\LeadFinder\LeadAi;
use App\Models\Product;
use App\Models\Store;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Brand draft (AI 生成品牌资料): from the store's name, the merchant's focus and what it already sells (and sells
 * best), Claude proposes the brand kit: positioning, audience, voice, words to avoid, a title pattern, the 1–2 categories
 * to focus on and a price band. Only a proposal: the merchant reviews it in the form and saves.
 */
class BrandDraft
{
    public function propose(Store $store): array
    {
        $kit = BrandKit::for($store)->all();
        $focus = GoalPlanner::settings($store)['focus'];
        $products = Product::where('status', 'active')->with('variants:id,product_id,price')->latest('id')->limit(40)->get(['id', 'title', 'product_type']);
        $sold = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')->where('orders.store_id', $store->id)
            ->whereIn('orders.financial_status', ['paid', 'partially_refunded'])->where('orders.created_at', '>=', now()->subDays(90))
            ->groupBy('order_items.title')->orderByRaw('SUM(order_items.quantity) DESC')->limit(10)->pluck('order_items.title');
        $lines = $products->map(fn (Product $p) => '- '.$p->title.($p->product_type ? " [{$p->product_type}]" : '')
            .' '.Money::format((int) $p->variants->min(fn ($v) => $v->getAttributes()['price'])))->implode("\n");
        $current = collect(['Positioning' => $kit['positioning'], 'Audience' => $kit['audience'], 'Voice' => $kit['voice']])->filter()->map(fn ($v, $k) => "$k: $v")->implode("\n");

        $prompt = "You are a brand strategist for a small cross-border online store. Propose its brand kit.\n\n"
            ."Store name: {$store->name}\nCurrency: {$store->baseCurrency()}\n"
            .($focus !== '' ? "The owner's focus (their words): {$focus}\n" : '')
            .($current !== '' ? "What the owner wrote so far (keep what is good):\n{$current}\n" : '')
            ."\nProducts on sale (title [type] lowest price):\n".($lines ?: '(none yet)')."\n"
            ."\nBest sellers in the last 90 days: ".($sold->isNotEmpty() ? $sold->implode('; ') : '(no sales yet)')."\n\n"
            .'A dropshipping store becomes a brand by focusing: pick 1–2 product categories it can own (from what it sells and the '
            .'owner focus; jewelry stores: e.g. everyday necklaces and earrings) and one price band that leaves room for margin. '
            .'Return JSON, all text in Simplified Chinese except categories: '
            .'positioning (one sentence: what, for whom, why choose it; max 120 chars), audience (who buys and why, max 120 chars), '
            .'voice (3–5 words or a short phrase on tone, max 80 chars), banned_words (8–15 words or claims this brand never uses, '
            .'e.g. cheap, wholesale, factory, medical claims, other brands\' names; English and Chinese), '
            .'title_pattern (a product title pattern like "[Series] [Item] – [Material] | [Style]"), '
            .'categories (1–2 category keywords in English as they appear in product types or titles, lowercase, e.g. "necklace"), '
            .'price_min and price_max (the selling price band in the store currency, numbers), '
            .'why (2–3 sentences in Simplified Chinese explaining the choice of focus and price band). Base everything on the information given.';

        $data = app(LeadAi::class)->json($store, $prompt, [
            'type' => 'object',
            'properties' => [
                'positioning' => ['type' => 'string'], 'audience' => ['type' => 'string'], 'voice' => ['type' => 'string'],
                'banned_words' => ['type' => 'array', 'items' => ['type' => 'string']], 'title_pattern' => ['type' => 'string'],
                'categories' => ['type' => 'array', 'items' => ['type' => 'string']], 'price_min' => ['type' => 'number'], 'price_max' => ['type' => 'number'],
                'why' => ['type' => 'string'],
            ],
            'required' => ['positioning', 'audience', 'voice', 'banned_words', 'title_pattern', 'categories', 'price_min', 'price_max', 'why'],
            'additionalProperties' => false,
        ], 'medium', 4000, [], null, 'brand_kit');

        $cut = fn ($v, int $n) => mb_substr(trim((string) $v), 0, $n);
        $min = max(0, round((float) $data['price_min'], 2));
        $max = max(0, round((float) $data['price_max'], 2));

        return [
            'positioning' => $cut($data['positioning'], 300), 'audience' => $cut($data['audience'], 300), 'voice' => $cut($data['voice'], 300),
            'banned_words' => array_slice(array_values(array_unique(array_filter(array_map(fn ($w) => $cut($w, 60), (array) $data['banned_words'])))), 0, 30),
            'title_pattern' => $cut($data['title_pattern'], 200),
            'categories' => array_slice(array_values(array_unique(array_filter(array_map(fn ($c) => mb_strtolower($cut($c, 60)), (array) $data['categories'])))), 0, 2),
            'price_min' => min($min, $max ?: $min), 'price_max' => max($min, $max),
            'why' => $cut($data['why'], 500),
        ];
    }
}
