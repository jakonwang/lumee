<?php

namespace App\Profit;

use App\Models\Store;

/**
 * The costs an order carries besides the goods (stores.settings['profit']), in the store currency (major units) or %:
 * payment provider fees, what shipping one order really costs the store (supplier freight / parcel), and a reserve for
 * returns and refunds still to come.
 */
class ProfitSettings
{
    public const DEFAULTS = [
        'payment_fee_pct' => 3.5,          // card / PayPal fee on the amount charged
        'payment_fee_fixed' => 0.30,       // per online payment
        'shipping_cost_per_order' => 0.0,  // what the store pays to ship one order (0 = not set yet)
        'return_reserve_pct' => 5.0,       // of net sales, for returns and refunds to come
    ];

    public static function get(Store $store): array
    {
        $s = array_intersect_key((array) ($store->settings['profit'] ?? []), self::DEFAULTS);

        return array_map('floatval', [...self::DEFAULTS, ...$s]);
    }

    public static function save(Store $store, array $data): array
    {
        $next = [...self::get($store), ...array_intersect_key($data, self::DEFAULTS)];
        $next = [
            'payment_fee_pct' => round(max(0, min(20, (float) $next['payment_fee_pct'])), 2),
            'payment_fee_fixed' => round(max(0, min(10, (float) $next['payment_fee_fixed'])), 2),
            'shipping_cost_per_order' => round(max(0, min(1000, (float) $next['shipping_cost_per_order'])), 2),
            'return_reserve_pct' => round(max(0, min(50, (float) $next['return_reserve_pct'])), 2),
        ];
        $settings = $store->settings ?? [];
        $settings['profit'] = $next;
        $store->settings = $settings;
        $store->save();

        return $next;
    }
}
