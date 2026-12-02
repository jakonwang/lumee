<?php

namespace App\Operator;

use App\Models\OperatorAction;
use App\Models\Order;
use App\Models\SeoPage;
use App\Models\Store;
use App\Operator\ToolRegistry;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Did the AI manager's work pay off? (动作效果) For what it did in the last N days, what happened since:
 *   products it published or improved → views, orders, revenue and gross profit (revenue − goods at the sale's cost)
 *   SEO pages it wrote                → visits landing on the page
 * Each action gets a verdict, and each tool a summary, so the weekly review can do more of what earns and stop the rest.
 */
class ActionResults
{
    /** Too new to judge */
    public const MIN_DAYS = 7;

    /** Product tools whose effect shows in the product's sales */
    public const PRODUCT_TOOLS = ['publish_product', 'rewrite_product', 'tidy_product_images', 'fill_specs', 'set_market_price', 'assign_product_line', 'translate_products'];

    public function report(Store $store, int $days = 30): array
    {
        $actions = OperatorAction::where('status', 'ok')->where('created_at', '>=', now()->subDays($days))
            ->whereIn('subject_type', ['product', 'seo_page'])->latest('id')->limit(300)->get();
        $items = $actions->map(fn (OperatorAction $a) => $a->subject_type === 'seo_page' ? $this->seoPage($store, $a) : $this->product($store, $a))
            ->filter()->values();

        $tools = $items->groupBy('tool')->map(fn (Collection $rows, string $tool) => [
            'tool' => $tool, 'label' => ToolRegistry::get($tool)['label'] ?? $tool, 'actions' => $rows->count(),
            'judged' => $rows->where('verdict', '!=', 'too_early')->count(),
            'working' => $rows->whereIn('verdict', ['earning', 'bringing_visits'])->count(),
            'orders' => $rows->sum('orders'), 'revenue' => round($rows->sum('revenue'), 2), 'gross_profit' => round($rows->sum('gross_profit'), 2), 'visits' => $rows->sum('visits'),
        ])->sortByDesc('gross_profit')->values();

        return ['days' => $days, 'currency' => $store->baseCurrency(), 'tools' => $tools->all(),
            'best' => $items->where('verdict', 'earning')->sortByDesc('gross_profit')->take(5)->values()->all(),
            'not_working' => $items->whereIn('verdict', ['no_sales', 'no_traffic', 'no_visits'])->sortBy('days')->reverse()->take(10)->values()->all()];
    }

    /** Short form for the AI manager's weekly review */
    public function brief(Store $store): ?array
    {
        $r = $this->report($store);
        if (! $r['tools']) {
            return null;
        }
        $slim = fn ($i) => array_intersect_key($i, array_flip(['tool', 'subject', 'title', 'days', 'views', 'orders', 'gross_profit', 'visits', 'verdict']));

        return ['last_30_days_by_tool' => array_map(fn ($t) => array_diff_key($t, ['label' => 1]), $r['tools']),
            'best' => array_map($slim, $r['best']), 'not_working' => array_map($slim, $r['not_working'])];
    }

    private function product(Store $store, OperatorAction $a): ?array
    {
        $id = (int) $a->subject_id;
        $since = $a->created_at;
        $title = DB::table('products')->where('id', $id)->value('title');
        if ($title === null) {
            return null;   // deleted since
        }
        $views = (int) DB::table('product_market_stats')->where('store_id', $store->id)->where('product_id', $id)->where('date', '>=', $since->toDateString())->sum('views');
        $lines = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')->where('orders.store_id', $store->id)
            ->where('order_items.product_id', $id)->whereIn('orders.financial_status', Order::PAID_STATUSES)->where('orders.created_at', '>=', $since)
            ->get(['order_items.order_id', 'order_items.quantity', 'order_items.refunded_quantity', 'order_items.total', 'order_items.unit_cost', 'orders.exchange_rate']);
        $revenue = $goods = 0.0;
        foreach ($lines as $l) {
            $kept = max(0, (int) $l->quantity - (int) $l->refunded_quantity);
            $revenue += $l->quantity ? (int) $l->total * $kept / (int) $l->quantity / ((float) $l->exchange_rate ?: 1) : 0;
            $goods += (int) $l->unit_cost * $kept;
        }
        $orders = $lines->pluck('order_id')->unique()->count();
        $days = (int) $since->diffInDays(now());
        $verdict = $orders > 0 ? 'earning' : ($days < self::MIN_DAYS ? 'too_early' : ($views >= 30 ? 'no_sales' : 'no_traffic'));

        return ['action_id' => $a->id, 'tool' => $a->tool, 'subject' => 'product#'.$id, 'product_id' => $id, 'title' => $title, 'at' => $since->toIso8601String(),
            'days' => $days, 'views' => $views, 'orders' => $orders, 'revenue' => round($revenue / 100, 2), 'gross_profit' => round(($revenue - $goods) / 100, 2),
            'visits' => 0, 'verdict' => $verdict];
    }

    private function seoPage(Store $store, OperatorAction $a): ?array
    {
        $page = SeoPage::find((int) $a->subject_id);
        if (! $page) {
            return null;
        }
        $visits = (int) DB::table('analytics_sessions')->where('store_id', $store->id)->where('started_at', '>=', $a->created_at)
            ->where('landing_path', 'like', '%/s/'.$page->slug)->count();
        $days = (int) $a->created_at->diffInDays(now());

        return ['action_id' => $a->id, 'tool' => $a->tool, 'subject' => 'seo_page#'.$page->id, 'title' => $page->title ?? $page->slug, 'at' => $a->created_at->toIso8601String(),
            'days' => $days, 'views' => 0, 'orders' => 0, 'revenue' => 0.0, 'gross_profit' => 0.0, 'visits' => $visits,
            'verdict' => $visits > 0 ? 'bringing_visits' : ($days < 14 ? 'too_early' : 'no_visits')];   // search engines take a couple of weeks
    }
}
