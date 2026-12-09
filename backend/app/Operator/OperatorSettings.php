<?php

namespace App\Operator;

use App\Models\Store;

/**
 * The AI store manager's settings (stores.settings['operator']): on/off, the merchant's goals, which kinds of
 * work it may do, per tool whether it acts on its own / asks first / never, the daily limits it can never go
 * past (enforced in code, not left to the AI), when it runs and how much it may spend.
 */
class OperatorSettings
{
    public const AREAS = ['products', 'seo', 'leads', 'email', 'design', 'inventory', 'pricing', 'promotions', 'content', 'service', 'orders', 'ads', 'testing', 'tasks', 'social'];

    public const DEFAULTS = [
        'enabled' => false,
        'run_hour' => 6,                 // read alias of schedule.daily_hour (older settings)
        'goals' => '',                   // the merchant's direction, in their own words
        'areas' => ['products' => true, 'seo' => true, 'leads' => true, 'email' => true, 'design' => true, 'inventory' => true,
            'pricing' => false, 'promotions' => true, 'content' => true, 'service' => true, 'orders' => true, 'ads' => false, 'testing' => true, 'tasks' => true,
            'social' => false],   // social videos cost Klipmill points: off until the merchant switches it on
        'permissions' => [],             // tool => auto | approve | off (missing = ToolRegistry default)
        'schedule' => ['hourly' => true, 'daily_hour' => 6, 'weekly_day' => 1, 'weekly_hour' => 8],   // store time zone; weekly_day 1 = Monday
        'limits' => [
            'publish_per_day' => 5,      // new products put on sale
            'retire_per_day' => 3,       // products moved back to draft (never deleted)
            'collect_per_day' => 15,     // supplier pages read into the review pool
            'sourcing_searches_per_day' => 3,   // product searches handed to the browser extension's autopilot (1688, Temu, SHEIN…)
            'seo_pages_per_day' => 3,
            'lead_searches_per_day' => 1,
            'enroll_per_day' => 30,      // people added to outreach sequences
            'campaigns_per_week' => 1,   // marketing emails to subscribers
            'designs_per_week' => 1,     // campaign designs scheduled for shopping events
            'lines_per_day' => 10,       // product line changes: products sorted into a line (a new line counts twice)
            'specs_per_day' => 20,       // products whose spec sheet the AI fills in from their description / supplier page
            'transfers_per_week' => 2,   // stock transfer drafts between locations (never shipped by the AI)
            // the store-wide toolkit (App\Operator\Toolkit)
            'price_changes_per_day' => 10,       // market prices set (pricing)
            'min_margin_pct' => 40,              // guardrail: no price or sale may take a variant's margin below this
            'max_price_change_pct' => 15,        // guardrail: one price step at most this far from the current price
            'purchase_orders_per_day' => 3,      // purchase order drafts (and, separately, sends)
            'po_max_amount' => 2000,             // guardrail: one purchase order's cost, store currency (major units)
            'promotions_per_week' => 2,          // sales and discount codes
            'max_discount_pct' => 30,            // guardrail: deepest sale / discount code
            'image_tidies_per_day' => 10,         // products whose photos the AI re-orders (best photo first)
            'rewrites_per_day' => 10,            // product copy rewritten by AI (a version is kept)
            'translation_batches_per_day' => 2,
            'review_replies_per_day' => 20,      // replies to reviews (and, separately, moderation)
            'customer_messages_per_day' => 10,   // drafts to customers (always sent only after approval)
            'answers_per_day' => 20,             // product Q&A answers (each question counts once)
            'order_actions_per_day' => 20,       // holds, releases and payment reminders
            'ship_sla_days' => 3,                // paid orders not shipped after this many days count as delayed
            'ad_recommendations_per_day' => 5,
            'experiments_per_week' => 3,         // A/B tests started or finished
            'tasks_per_day' => 10,               // to-dos for the merchant / shop staff
            'social_videos_per_day' => 1,        // social videos made (each shot is one paid Klipmill generation)
            'social_posts_per_day' => 3,         // social posts (one per account)
        ],
        'supplier_sites' => [],          // domains it may collect products from (wholesale suppliers you work with)
        'web_research' => true,          // may search the web for trends
        'max_usd_per_run' => 2.0,        // the manager's own AI spend per run; it stops when reached
        'max_usd_per_month' => 40.0,     // all AI this month together: the manager's runs and every other AI feature
        'ai_model' => 'quality',         // quality = Claude Opus for everything; economy = routine work on Claude Sonnet (App\Ai\AiModels)
        'approval_expires_hours' => 48,  // requests nobody approved are dropped after this
    ];

    public static function get(Store $store): array
    {
        $s = (array) ($store->settings['operator'] ?? []);
        $d = self::DEFAULTS;
        $schedule = [...$d['schedule'], ...array_intersect_key((array) ($s['schedule'] ?? []), $d['schedule'])];
        if (! isset($s['schedule']) && isset($s['run_hour'])) {
            $schedule['daily_hour'] = (int) $s['run_hour'];   // saved before there was a schedule
        }

        return [
            ...$d, ...array_intersect_key($s, $d),
            'areas' => [...$d['areas'], ...array_intersect_key((array) ($s['areas'] ?? []), $d['areas'])],
            'limits' => [...$d['limits'], ...array_intersect_key((array) ($s['limits'] ?? []), $d['limits'])],
            'supplier_sites' => array_values((array) ($s['supplier_sites'] ?? [])),
            'permissions' => array_filter((array) ($s['permissions'] ?? []), fn ($v) => in_array($v, ToolRegistry::MODES, true)),
            'schedule' => $schedule,
            'run_hour' => (int) $schedule['daily_hour'],
        ];
    }

    public static function save(Store $store, array $data): array
    {
        $current = self::get($store);
        $next = [...$current, ...array_intersect_key($data, self::DEFAULTS)];
        $next['areas'] = array_map('boolval', [...$current['areas'], ...array_intersect_key((array) ($data['areas'] ?? []), self::DEFAULTS['areas'])]);
        $next['limits'] = array_map('intval', [...$current['limits'], ...array_intersect_key((array) ($data['limits'] ?? []), self::DEFAULTS['limits'])]);
        $next['supplier_sites'] = self::domains((array) ($data['supplier_sites'] ?? $current['supplier_sites']));

        $permissions = $current['permissions'];
        foreach ((array) ($data['permissions'] ?? []) as $tool => $mode) {
            if (in_array($tool, ToolRegistry::names(), true) && in_array($mode, ToolRegistry::MODES, true)) {
                $permissions[$tool] = $mode;
            }
        }
        $next['permissions'] = $permissions;

        $schedule = [...$current['schedule'], ...array_intersect_key((array) ($data['schedule'] ?? []), self::DEFAULTS['schedule'])];
        if (! isset($data['schedule']['daily_hour']) && isset($data['run_hour'])) {
            $schedule['daily_hour'] = $data['run_hour'];
        }
        $next['schedule'] = ['hourly' => (bool) $schedule['hourly'], 'daily_hour' => max(0, min(23, (int) $schedule['daily_hour'])),
            'weekly_day' => max(1, min(7, (int) $schedule['weekly_day'])), 'weekly_hour' => max(0, min(23, (int) $schedule['weekly_hour']))];
        $next['run_hour'] = $next['schedule']['daily_hour'];
        $next['max_usd_per_month'] = round(max(0, (float) $next['max_usd_per_month']), 2);
        $next['approval_expires_hours'] = max(1, (int) $next['approval_expires_hours']);
        $next['ai_model'] = in_array($next['ai_model'], \App\Ai\AiModels::LEVELS, true) ? $next['ai_model'] : 'quality';

        $settings = $store->settings ?? [];
        $settings['operator'] = $next;
        $store->settings = $settings;
        $store->save();

        return $next;
    }

    /** auto | approve | off: what the merchant chose for this tool, or the tool's default */
    public static function permission(Store|array $settings, string $tool): string
    {
        $s = $settings instanceof Store ? self::get($settings) : $settings;
        $mode = $s['permissions'][$tool] ?? null;

        $mode = in_array($mode, ToolRegistry::MODES, true) ? $mode : (ToolRegistry::get($tool)['default'] ?? 'auto');

        return $mode === 'auto' && (ToolRegistry::get($tool)['locked'] ?? false) ? 'approve' : $mode;   // e.g. messages to customers: always asks first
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
