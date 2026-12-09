<?php

namespace App\Operator;

use App\Models\OperatorAction;
use InvalidArgumentException;

/**
 * Every tool the AI store manager can use that changes something, in one place: its area (switch in the
 * settings), the limit it counts against, how risky it is, whether it runs on its own or waits for the
 * merchant's approval by default, and whether it can be undone.
 *
 * More tools come in groups: ToolRegistry::register(Group::class), where Group extends App\Operator\ToolGroup:
 *   static meta(): array                                   tool => the same fields as BUILTIN (risk 'read' = not logged or limited)
 *   definitions(Tools $ctx, array $settings): array        Messages API tool definitions (Tools::def() helps)
 *   act(string $name, array $in, int $remaining): array    [result, [type, id]|null, undo payload|null]
 *   undo(OperatorAction $a): void                          reverse one action (throw RuntimeException to refuse)
 * A group is made per call with the run's Tools as its context (new Group($tools)).
 */
class ToolRegistry
{
    public const MODES = ['auto', 'approve', 'off'];

    /** tool => [area, limit key|null, period day|week, risk read|low|high, default auto|approve|off, undo, label] */
    private const BUILTIN = [
        'refresh_product_ideas' => ['area' => 'products', 'limit' => null, 'period' => 'day', 'risk' => 'low', 'default' => 'auto', 'undo' => false, 'label' => '更新选品机会'],
        'collect_supplier_product' => ['area' => 'products', 'limit' => 'collect_per_day', 'period' => 'day', 'risk' => 'low', 'default' => 'auto', 'undo' => false, 'label' => '采集供应商商品'],
        'publish_product' => ['area' => 'products', 'limit' => 'publish_per_day', 'period' => 'day', 'risk' => 'low', 'default' => 'auto', 'undo' => true, 'label' => '上架商品'],
        'retire_product' => ['area' => 'products', 'limit' => 'retire_per_day', 'period' => 'day', 'risk' => 'low', 'default' => 'auto', 'undo' => true, 'label' => '下架滞销品'],
        'fill_specs' => ['area' => 'products', 'limit' => 'specs_per_day', 'period' => 'day', 'risk' => 'low', 'default' => 'auto', 'undo' => true, 'label' => '补全规格参数'],
        'assign_product_line' => ['area' => 'products', 'limit' => 'lines_per_day', 'period' => 'day', 'risk' => 'low', 'default' => 'auto', 'undo' => false, 'label' => '整理产品线'],
        'create_stock_transfer' => ['area' => 'inventory', 'limit' => 'transfers_per_week', 'period' => 'week', 'risk' => 'low', 'default' => 'auto', 'undo' => true, 'label' => '起草库存调拨'],
        'create_seo_page' => ['area' => 'seo', 'limit' => 'seo_pages_per_day', 'period' => 'day', 'risk' => 'low', 'default' => 'auto', 'undo' => true, 'label' => '发布 SEO 页面'],
        'start_lead_search' => ['area' => 'leads', 'limit' => 'lead_searches_per_day', 'period' => 'day', 'risk' => 'low', 'default' => 'auto', 'undo' => false, 'label' => '开始获客搜索'],
        'enroll_leads' => ['area' => 'leads', 'limit' => 'enroll_per_day', 'period' => 'day', 'risk' => 'high', 'default' => 'approve', 'undo' => false, 'label' => '加入开发信'],
        'schedule_email_campaign' => ['area' => 'email', 'limit' => 'campaigns_per_week', 'period' => 'week', 'risk' => 'high', 'default' => 'approve', 'undo' => true, 'label' => '安排营销邮件'],
        'schedule_campaign_design' => ['area' => 'design', 'limit' => 'designs_per_week', 'period' => 'week', 'risk' => 'low', 'default' => 'auto', 'undo' => true, 'label' => '安排活动装修'],
    ];

    /** @var array<int, class-string> the store-wide toolkit (App\Operator\Toolkit), then groups added with register() */
    private static array $groups = [
        Toolkit\Pricing::class, Toolkit\Inventory::class, Toolkit\Promotions::class, Toolkit\Content::class, Toolkit\Service::class,
        Toolkit\Orders::class, Toolkit\Ads::class, Toolkit\Testing::class, Toolkit\Tasks::class, Toolkit\Sourcing::class, Toolkit\Images::class, Toolkit\Social::class,
    ];

    /** @var array<string, array>|null */
    private static ?array $cache = null;

    /** Add a group of tools (see the class comment). Safe to call more than once. */
    public static function register(string $class): void
    {
        if (! is_subclass_of($class, ToolGroup::class)) {
            throw new InvalidArgumentException("{$class} is not an operator tool group");
        }
        if (! in_array($class, self::$groups, true)) {
            self::$groups[] = $class;
            self::$cache = null;
        }
    }

    public static function unregister(string $class): void
    {
        self::$groups = array_values(array_diff(self::$groups, [$class]));
        self::$cache = null;
    }

    /** @return array<int, class-string> */
    public static function groups(): array
    {
        return self::$groups;
    }

    /** tool => meta (with 'group' => class|null), built-in tools first */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $all = array_map(fn ($m) => [...$m, 'locked' => false, 'group' => null], self::BUILTIN);
        foreach (self::$groups as $class) {
            foreach ($class::meta() as $name => $m) {
                $all[$name] = ['area' => $m['area'] ?? 'tasks', 'limit' => $m['limit'] ?? null, 'period' => $m['period'] ?? 'day',
                    'risk' => $m['risk'] ?? 'low', 'default' => $m['default'] ?? 'auto', 'undo' => (bool) ($m['undo'] ?? false),
                    'label' => $m['label'] ?? $name, 'locked' => (bool) ($m['locked'] ?? false), 'group' => $class];
            }
        }

        return self::$cache = $all;
    }

    public static function get(string $tool): ?array
    {
        return self::all()[$tool] ?? null;
    }

    /** Tools that change something (logged, limited, can need approval) */
    public static function actions(): array
    {
        return array_filter(self::all(), fn ($m) => $m['risk'] !== 'read');
    }

    public static function names(): array
    {
        return array_keys(self::actions());
    }

    /** limit key => [tool, period]: what to count for "used today / this week" (the first tool using a limit) */
    public static function limitUsage(): array
    {
        $out = [];
        foreach (self::actions() as $tool => $m) {
            if ($m['limit'] && ! isset($out[$m['limit']])) {
                $out[$m['limit']] = [$tool, $m['period']];
            }
        }

        return $out;
    }

    /** For the admin: what each tool is and what it does by default */
    public static function describe(): array
    {
        return array_map(fn ($name, $m) => ['name' => $name, 'label' => $m['label'], 'area' => $m['area'], 'risk' => $m['risk'],
            'default' => $m['default'], 'undo' => $m['undo'], 'limit' => $m['limit'], 'period' => $m['period'], 'locked' => $m['locked']],
            array_keys(self::actions()), self::actions());
    }

    public static function undoable(OperatorAction $a): bool
    {
        return (bool) (self::get($a->tool)['undo'] ?? false);
    }
}
