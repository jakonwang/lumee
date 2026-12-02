<?php

namespace App\Collect;

use App\Currency\ExchangeRates;
use App\Models\Market;
use App\Models\PricingRule;
use App\Models\Store;
use RuntimeException;

/**
 * Selling prices from collected costs. The cost (source currency) is converted to the store
 * currency with today's rate, then the first matching rule applies:
 *   price = cost × multiplier + add, with a price ending; compare-at = price × compare multiplier.
 * Without a rule, the built-in default markup applies (never the bare cost: a product sold at cost loses money on
 * shipping, fees and ads). Supplier "original" prices are never used as compare-at prices: they are not ours.
 * Markets then convert from the store price.
 */
class Pricing
{
    /** Built-in markup when the store has no rule: cost × 3 + 2.00, ending in .99, no crossed-out price */
    public const DEFAULT_RULE = ['name' => '默认加价', 'scope' => 'all', 'multiplier' => 3.0, 'add_amount' => 200, 'compare_multiplier' => null, 'rounding' => '0.99', 'position' => 0];

    public static function defaultRule(): PricingRule
    {
        return new PricingRule(self::DEFAULT_RULE);
    }

    /** @throws RuntimeException when the source currency has no exchange rate */
    public function apply(Store $store, array $d, ?PricingRule $rule = null): array
    {
        $base = $store->baseCurrency();
        $from = $d['currency'] ?? $base;
        $rate = app(ExchangeRates::class)->rate($from, $base);
        if ($rate === null) {
            throw new RuntimeException("还没有 {$from} 的汇率，无法换算成本（请在「设置 › 多币种」更新汇率）");
        }
        $rule ??= $this->ruleFor($d) ?? self::defaultRule();

        foreach ($d['variants'] as $i => $v) {
            $cost = (int) round(((int) $v['cost']) * $rate);
            $price = Market::round((int) round($cost * $rule->multiplier) + $rule->add_amount, $rule->rounding);
            $compare = $rule->compare_multiplier ? Market::round((int) round($price * $rule->compare_multiplier), $rule->rounding) : null;
            $d['variants'][$i]['price'] = $price;
            $d['variants'][$i]['compare_at_price'] = $compare !== null && $compare > $price ? $compare : null;
        }
        $d['pricing'] = ['rule' => $rule?->name, 'rule_id' => $rule?->id, 'rate' => round($rate, 6)];

        return $d;
    }

    /** First rule (by position) whose scope matches: a product type, a tag, or everything. */
    public function ruleFor(array $d): ?PricingRule
    {
        $tags = array_map('mb_strtolower', (array) ($d['tags'] ?? []));
        $type = mb_strtolower((string) ($d['product_type'] ?? ''));

        return PricingRule::orderBy('position')->orderBy('id')->get()->first(fn (PricingRule $r) => match ($r->scope) {
            'product_type' => $type !== '' && $type === mb_strtolower((string) $r->scope_value),
            'tag' => in_array(mb_strtolower((string) $r->scope_value), $tags, true),
            default => true,
        });
    }
}
