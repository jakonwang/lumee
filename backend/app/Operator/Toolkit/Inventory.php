<?php

namespace App\Operator\Toolkit;

use App\Models\OperatorAction;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Operator\Tools;
use App\Supply\Purchasing;
use App\Support\Money;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Restocking (库存补货与采购单): reorder suggestions from sales speed (App\Supply\Purchasing), purchase order drafts
 * and, with the merchant's approval, sending them to the supplier. A draft can never exceed the merchant's cap or
 * three times what the numbers suggest.
 */
class Inventory extends ToolkitGroup
{
    public const MAX_OVER_SUGGESTED = 3;

    public static function meta(): array
    {
        return [
            'list_reorder_suggestions' => ['area' => 'inventory', 'risk' => 'read', 'label' => '查看补货建议'],
            'draft_purchase_order' => ['area' => 'inventory', 'limit' => 'purchase_orders_per_day', 'period' => 'day', 'risk' => 'low', 'default' => 'auto', 'undo' => true, 'label' => '起草采购单'],
            'send_purchase_order' => ['area' => 'inventory', 'limit' => 'purchase_orders_per_day', 'period' => 'day', 'risk' => 'high', 'default' => 'approve', 'undo' => false, 'label' => '发出采购单'],
        ];
    }

    public function definitions(Tools $ctx, array $settings): array
    {
        $cap = (int) ($settings['limits']['po_max_amount'] ?? 2000);
        $currency = $ctx->store()->baseCurrency();

        return [
            self::def($ctx, 'list_reorder_suggestions', 'What to reorder, grouped by supplier: variants that will run out within 30 days at the current sales speed (stock, units on open purchase orders, sold in 14 days, suggested quantity, unit cost), plus purchase order drafts not sent yet.', []),
            self::def($ctx, 'draft_purchase_order', "Draft a purchase order to one supplier from list_reorder_suggestions (only a draft: nothing is sent). Refused above {$cap} {$currency} in total or more than ".self::MAX_OVER_SUGGESTED.'× the suggested quantity of a line.', [
                'supplier_id' => ['type' => 'integer'],
                'lines' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['variant_id', 'quantity'],
                    'properties' => ['variant_id' => ['type' => 'integer'], 'quantity' => ['type' => 'integer']]], 'description' => '1–50 lines'],
                'note' => ['type' => 'string', 'description' => 'For the supplier, in their language (optional)'],
                'reason' => self::reason(),
            ], ['supplier_id', 'lines']),
            self::def($ctx, 'send_purchase_order', 'Send a purchase order draft to its supplier (portal link + email). Only drafts within the cap.', [
                'purchase_order_id' => ['type' => 'integer'], 'reason' => self::reason(),
            ], ['purchase_order_id']),
        ];
    }

    public function act(string $name, array $in, int $remaining): array
    {
        return match ($name) {
            'list_reorder_suggestions' => [$this->suggestions()],
            'draft_purchase_order' => $this->draft($in),
            'send_purchase_order' => $this->send((int) ($in['purchase_order_id'] ?? 0)),
        };
    }

    public function propose(string $name, array $in): array
    {
        if ($name === 'send_purchase_order') {
            $po = $this->draftOrFail((int) ($in['purchase_order_id'] ?? 0));
            $in['po'] = ['name' => $po->name(), 'supplier' => $po->supplier?->name, 'total' => Money::format((int) $po->total), 'lines' => count((array) $po->items)];
        } else {
            $in['total'] = Money::format($this->check($in)[2]);
        }

        return $in;
    }

    public function undo(OperatorAction $a): void
    {
        $po = PurchaseOrder::find((int) ($a->undo['purchase_order_id'] ?? 0)) ?? throw new RuntimeException('采购单已经不存在了');
        if ($po->status !== 'draft') {
            throw new RuntimeException('采购单已经发出，请在采购里处理');
        }
        app(Purchasing::class)->cancel($po);
    }

    private function suggestions(): array
    {
        $rows = app(Purchasing::class)->suggestions($this->store());
        $suppliers = Supplier::whereIn('id', $rows->pluck('supplier_id')->filter()->unique())->pluck('name', 'id');

        return [
            'currency' => $this->store()->baseCurrency(), 'po_max_amount' => $this->setting('po_max_amount', 2000),
            'suppliers' => $rows->groupBy(fn ($r) => (int) $r['supplier_id'])->map(fn ($g, $sid) => [
                'supplier_id' => $sid ?: null, 'supplier' => $sid ? ($suppliers[$sid] ?? null) : '(没有供应商)',
                'suggested_cost' => self::major((int) $g->sum(fn ($r) => $r['suggested'] * (int) $r['cost'])),
                'lines' => $g->take(30)->map(fn ($r) => ['variant_id' => $r['variant_id'], 'title' => $r['title'].($r['variant_title'] ? ' · '.$r['variant_title'] : ''),
                    'sku' => $r['sku'], 'stock' => $r['stock'], 'inbound' => $r['inbound'], 'sold_14d' => $r['sold'], 'suggested' => $r['suggested'],
                    'unit_cost' => self::major($r['cost']), 'hot' => $r['hot']])->values()->all(),
            ])->values()->all(),
            'drafts' => PurchaseOrder::where('status', 'draft')->latest('id')->limit(10)->get()
                ->map(fn ($po) => ['purchase_order_id' => $po->id, 'name' => $po->name(), 'supplier_id' => $po->supplier_id, 'total' => self::major((int) $po->total),
                    'lines' => count((array) $po->items), 'created_at' => $po->created_at?->toDateString()])->all(),
        ];
    }

    /** @return array{0: Supplier, 1: array, 2: int} supplier, clean lines, total cost (minor units) */
    private function check(array $in): array
    {
        $supplier = Supplier::find((int) ($in['supplier_id'] ?? 0)) ?? throw new RuntimeException('找不到这个供应商');
        $lines = array_slice(array_values(array_filter((array) ($in['lines'] ?? []), fn ($l) => (int) ($l['quantity'] ?? 0) > 0)), 0, 50);
        if (! $lines) {
            throw new RuntimeException('至少要有一个商品');
        }
        $suggested = app(Purchasing::class)->suggestions($this->store())->keyBy('variant_id');
        $variants = ProductVariant::with('product:id,title,supplier_id')->whereIn('id', array_map(fn ($l) => (int) $l['variant_id'], $lines))->get()->keyBy('id');
        $total = 0;
        $clean = [];
        foreach ($lines as $l) {
            $v = $variants->get((int) $l['variant_id']) ?? throw new RuntimeException("找不到规格 {$l['variant_id']}");
            $qty = (int) $l['quantity'];
            $max = (int) ($suggested[$v->id]['suggested'] ?? 0) * self::MAX_OVER_SUGGESTED;
            if ($qty > $max) {
                throw new RuntimeException("「{$v->product?->title}」最多订 {$max} 件（建议量的 ".self::MAX_OVER_SUGGESTED.' 倍）'.($max === 0 ? '：它现在不需要补货' : ''));
            }
            if (! $v->cost) {
                throw new RuntimeException("「{$v->product?->title}」没有成本价，无法控制采购金额，请商家先填写");
            }
            $total += $qty * (int) $v->cost;
            $clean[] = ['variant_id' => $v->id, 'quantity' => $qty];
        }
        $cap = Money::toMinor($this->setting('po_max_amount', 2000));
        if ($total > $cap) {
            throw new RuntimeException('采购金额 '.Money::format($total).' 超过了单张上限 '.Money::format($cap).' '.$this->store()->baseCurrency());
        }

        return [$supplier, $clean, $total];
    }

    private function draft(array $in): array
    {
        [$supplier, $lines, $total] = $this->check($in);
        $note = Str::limit(trim((string) ($in['note'] ?? '')), 1000, '') ?: null;
        $po = app(Purchasing::class)->create($supplier, $lines, $note);

        return [['purchase_order_id' => $po->id, 'name' => $po->name(), 'supplier' => $supplier->name, 'total' => self::major((int) $po->total),
            'lines' => count($lines), 'note' => '草稿，等商家确认后发出'], ['purchase_order', $po->id], ['purchase_order_id' => $po->id]];
    }

    private function draftOrFail(int $id): PurchaseOrder
    {
        $po = PurchaseOrder::find($id) ?? throw new RuntimeException('找不到这张采购单');
        if ($po->status !== 'draft') {
            throw new RuntimeException('只能发出草稿状态的采购单');
        }
        if ((int) $po->total > Money::toMinor($this->setting('po_max_amount', 2000))) {
            throw new RuntimeException('采购金额超过了单张上限，请商家自己确认发出');
        }

        return $po;
    }

    private function send(int $id): array
    {
        $po = $this->draftOrFail($id);
        app(Purchasing::class)->send($this->store(), $po);

        return [['purchase_order_id' => $po->id, 'name' => $po->name(), 'supplier' => $po->supplier?->name, 'status' => 'sent'], ['purchase_order', $po->id]];
    }
}
