<?php

namespace App\Operator;

use App\Models\Store;

/**
 * The AI store manager's settings (stores.settings['operator']): on/off, the merchant's goals, which kinds of
 * work it may do, and the daily limits it can never go past (enforced in code, not left to the AI).
 */
class OperatorSettings
{
    public const AREAS = ['products', 'seo', 'leads', 'email', 'design'];

    public const DEFAULTS = [
        'enabled' => false,
        'run_hour' => 6,                 // store time zone
        'goals' => '',                   // the merchant's direction, in their own words
        'areas' => ['products' => true, 'seo' => true, 'leads' => true, 'email' => true, 'design' => true],
        'limits' => [
            'publish_per_day' => 5,      // new products put on sale
            'retire_per_day' => 3,       // products moved back to draft (never deleted)
            'collect_per_day' => 15,     // supplier pages read into the review pool
            'seo_pages_per_day' => 3,
            'lead_searches_per_day' => 1,
            'enroll_per_day' => 30,      // people added to outreach sequences
            'campaigns_per_week' => 1,   // marketing emails to subscribers
            'designs_per_week' => 1,     // campaign designs scheduled for shopping events
        ],
        'supplier_sites' => [],          // domains it may collect products from (wholesale suppliers you work with)
        'web_research' => true,          // may search the web for trends
        'max_usd_per_run' => 2.0,        // the manager's own AI spend per day; it stops when reached
    ];

    public static function get(Store $store): array
    {
        $s = (array) ($store->settings['operator'] ?? []);
        $d = self::DEFAULTS;

        return [
            ...$d, ...array_intersect_key($s, $d),
            'areas' => [...$d['areas'], ...array_intersect_key((array) ($s['areas'] ?? []), $d['areas'])],
            'limits' => [...$d['limits'], ...array_intersect_key((array) ($s['limits'] ?? []), $d['limits'])],
            'supplier_sites' => array_values((array) ($s['supplier_sites'] ?? [])),
        ];
    }

    public static function save(Store $store, array $data): array
    {
        $current = self::get($store);
        $next = [...$current, ...array_intersect_key($data, self::DEFAULTS)];
        $next['areas'] = array_map('boolval', [...$current['areas'], ...array_intersect_key((array) ($data['areas'] ?? []), self::DEFAULTS['areas'])]);
        $next['limits'] = array_map('intval', [...$current['limits'], ...array_intersect_key((array) ($data['limits'] ?? []), self::DEFAULTS['limits'])]);
        $next['supplier_sites'] = self::domains((array) ($data['supplier_sites'] ?? $current['supplier_sites']));
        $settings = $store->settings ?? [];
        $settings['operator'] = $next;
        $store->settings = $settings;
        $store->save();

        return $next;
    }

    /** "https://www.Supplier.com/shop" → "supplier.com" */
    public static function domains(array $list): array
    {
        $out = [];
        foreach ($list as $raw) {
            $raw = trim((string) $raw);
            if ($raw === '') {
                continue;
            }
            $host = parse_url(preg_match('#^https?://#i', $raw) ? $raw : 'https://'.$raw, PHP_URL_HOST);
            if ($host && str_contains($host, '.')) {
                $out[] = preg_replace('/^www\./', '', strtolower($host));
            }
        }

        return array_slice(array_values(array_unique($out)), 0, 30);
    }

    public static function supplierAllowed(Store $store, string $url): bool
    {
        $host = preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
        foreach (self::get($store)['supplier_sites'] as $d) {
            if ($host === $d || str_ends_with($host, '.'.$d)) {
                return true;
            }
        }

        return false;
    }
}
