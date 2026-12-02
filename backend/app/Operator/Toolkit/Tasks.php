<?php

namespace App\Operator\Toolkit;

use App\Catalog\ProductLines;
use App\Models\Collection;
use App\Models\OperatorAction;
use App\Models\OperatorTask;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductLine;
use App\Models\ProductVariant;
use App\Operator\Tools;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The merchant's to-do list (商家待办) and the plan per product line: everything the AI can't or may not do itself
 * (physical shops, photo shoots, supplier calls, ad budgets) becomes a task for the merchant or shop staff, and
 * product_line_report shows each line's revenue, margin and best / worst sellers so the manager plans per line.
 */
class Tasks extends ToolkitGroup
{
    public const OPEN_MAX = 60;   // open tasks the AI may have at once: a to-do list nobody reads helps no one

    public static function meta(): array
    {
        return [
            'list_merchant_tasks' => ['area' => 'tasks', 'risk' => 'read', 'label' => '查看商家待办'],
            'product_line_report' => ['area' => 'tasks', 'risk' => 'read', 'label' => '产品线经营报告'],
            'create_merchant_task' => ['area' => 'tasks', 'limit' => 'tasks_per_day', 'period' => 'day', 'risk' => 'low', 'default' => 'auto', 'undo' => true, 'label' => '给商家建待办'],
        ];
    }

    public function definitions(Tools $ctx, array $settings): array
    {
        return [
            self::def($ctx, 'list_merchant_tasks', 'The to-dos you left for the merchant and shop staff: open ones, and those done or dismissed in the last 14 days (so you don\'t repeat one the merchant dismissed).', []),
            self::def($ctx, 'product_line_report', 'Per product line / brand (or per collection when the store has no lines): products on sale, revenue and units in the last 30 days, average margin, best and worst sellers. Plan per line with it.', []),
            self::def($ctx, 'create_merchant_task', 'Leave a to-do for the merchant or shop staff, for things you can\'t or may not do yourself: in a physical shop (e.g. "把爆款 X 摆到橱窗"), photos for a product line, calling a supplier, changing an ad budget, checking an order. Concrete, in Chinese, one task per thing; check list_merchant_tasks first.', [
                'area' => ['type' => 'string', 'enum' => OperatorTask::AREAS],
                'title' => ['type' => 'string', 'description' => 'One line, in Chinese, starting with what to do'],
                'body' => ['type' => 'string', 'description' => 'Why and how, with the numbers (optional)'],
                'priority' => ['type' => 'string', 'enum' => OperatorTask::PRIORITIES],
                'due_on' => ['type' => 'string', 'description' => 'YYYY-MM-DD (optional)'],
                'subject_type' => ['type' => 'string', 'enum' => ['order', 'product', 'product_line', 'location', 'supplier', 'collection']],
                'subject_id' => ['type' => 'integer'],
                'reason' => self::reason(),
            ], ['area', 'title']),
        ];
    }

    public function act(string $name, array $in, int $remaining): array
    {
        return match ($name) {
            'list_merchant_tasks' => [$this->list()],
            'product_line_report' => [$this->lines()],
            'create_merchant_task' => $this->create($in),
        };
    }

    public function undo(OperatorAction $a): void
    {
        $t = OperatorTask::find((int) ($a->undo['task_id'] ?? 0)) ?? throw new RuntimeException('待办已经不存在了');
        $t->forceFill(['status' => 'dismissed'])->save();
    }

    /** Also used by other areas (flag_for_merchant, recommend_ad_budget): one task, deduplicated by title */
    public static function add(Tools $ctx, array $in): OperatorTask
    {
        $title = Str::limit(trim((string) ($in['title'] ?? '')), 190, '');
        if ($title === '') {
            throw new RuntimeException('待办需要标题');
        }
        if (OperatorTask::where('status', 'open')->where('title', $title)->exists()) {
            throw new RuntimeException('已经有一条一样的待办了');
        }
        if (OperatorTask::where('status', 'open')->count() >= self::OPEN_MAX) {
            throw new RuntimeException('未完成的待办已经有 '.self::OPEN_MAX.' 条，先等商家处理');
        }
        $due = null;
        if (! empty($in['due_on']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $in['due_on'])) {
            $due = $in['due_on'];
        }

        return OperatorTask::create([
            'run_id' => $ctx->run()->id, 'area' => in_array($in['area'] ?? '', OperatorTask::AREAS, true) ? $in['area'] : 'other',
            'title' => $title, 'body' => Str::limit(trim((string) ($in['body'] ?? '')), 3000, '') ?: null,
            'priority' => in_array($in['priority'] ?? '', OperatorTask::PRIORITIES, true) ? $in['priority'] : 'normal', 'due_on' => $due,
            'subject_type' => isset($in['subject_type'], $in['subject_id']) ? Str::limit((string) $in['subject_type'], 40, '') : null,
            'subject_id' => isset($in['subject_type'], $in['subject_id']) ? (int) $in['subject_id'] : null,
        ]);
    }

    private function create(array $in): array
    {
        $t = self::add($this->ctx, $in);

        return [['task_id' => $t->id, 'title' => $t->title, 'priority' => $t->priority], ['operator_task', $t->id], ['task_id' => $t->id]];
    }

    private function list(): array
    {
        $row = fn (OperatorTask $t) => ['task_id' => $t->id, 'area' => $t->area, 'title' => $t->title, 'priority' => $t->priority,
            'due_on' => $t->due_on?->toDateString(), 'status' => $t->status, 'created' => $t->created_at?->toDateString()];

        return [
            'open' => OperatorTask::where('status', 'open')->latest('id')->limit(40)->get()->map($row)->all(),
            'closed_recently' => OperatorTask::where('status', '!=', 'open')->where('updated_at', '>=', now()->subDays(14))->latest('updated_at')->limit(20)->get()->map($row)->all(),
        ];
    }

    private function lines(): array
    {
        $store = $this->store();
        $since = now()->subDays(30);
        $sales = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')->where('orders.store_id', $store->id)
            ->whereIn('orders.financial_status', Order::PAID_STATUSES)->where('orders.created_at', '>=', $since)->whereNotNull('order_items.product_id')
            ->groupBy('order_items.product_id')
            ->selectRaw('order_items.product_id, SUM(order_items.quantity - order_items.refunded_quantity) as units, SUM(order_items.total / COALESCE(NULLIF(orders.exchange_rate, 0), 1)) as revenue')
            ->get()->keyBy('product_id');
        $margins = ProductVariant::whereNotNull('cost')->where('price', '>', 0)->get(['product_id', 'price', 'cost'])->groupBy('product_id')
            ->map(fn ($g) => $g->avg(fn ($v) => ((int) $v->getAttributes()['price'] - (int) $v->cost) / (int) $v->getAttributes()['price'] * 100));
        $summary = function (string $title, array $extra, array $productIds) use ($sales, $margins) {
            $products = Product::whereIn('id', $productIds)->where('status', 'active')->get(['id', 'title']);
            $ranked = $products->map(fn ($p) => ['product_id' => $p->id, 'title' => $p->getRawOriginal('title'), 'units' => (int) ($sales[$p->id]->units ?? 0)])->sortByDesc('units')->values();
            $m = $products->map(fn ($p) => $margins[$p->id] ?? null)->filter(fn ($v) => $v !== null);

            return [...$extra, 'title' => $title, 'on_sale' => $products->count(),
                'units_30d' => $ranked->sum('units'), 'revenue_30d' => self::major((int) round($products->sum(fn ($p) => (float) ($sales[$p->id]->revenue ?? 0)))),
                'avg_margin_pct' => $m->isEmpty() ? null : round($m->avg(), 1),
                'best' => $ranked->take(3)->filter(fn ($r) => $r['units'] > 0)->values()->all(), 'worst' => $ranked->reverse()->take(3)->values()->all()];
        };

        $lines = ProductLine::orderBy('position')->orderBy('id')->limit(30)->get();
        if ($lines->isNotEmpty()) {
            $svc = app(ProductLines::class);

            return ['currency' => $store->baseCurrency(), 'by' => 'product_line', 'lines' => $lines->map(fn ($l) => $summary($l->title,
                ['line_id' => $l->id, 'handle' => $l->handle, 'kind' => $l->kind, 'parent_id' => $l->parent_id],
                $svc->productsFor($l)->pluck('products.id')->all()))->sortByDesc('revenue_30d')->values()->all(),
                'products_without_line' => Product::where('status', 'active')->whereNull('product_line_id')->count()];
        }
        $collections = Collection::withCount('products')->orderByDesc('products_count')->limit(15)->get();

        return ['currency' => $store->baseCurrency(), 'by' => 'collection', 'note' => '店铺还没有产品线，按分类汇总', 'lines' => $collections->map(fn ($c) => $summary($c->title,
            ['collection_id' => $c->id], DB::table('collection_product')->where('collection_id', $c->id)->pluck('product_id')->all()))->sortByDesc('revenue_30d')->values()->all()];
    }
}
