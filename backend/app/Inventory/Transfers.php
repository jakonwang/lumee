<?php

namespace App\Inventory;

use App\Models\Location;
use App\Models\ProductVariant;
use App\Models\StockTransfer;
use App\Services\Inventory;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock transfers (库存调拨) between two locations, in two steps: ship() takes the goods out of the source
 * (they are "in transit", counted nowhere), receive() adds what arrived to the destination — partly is fine,
 * the rest can arrive later. Cancelling a shipped transfer puts what never arrived back at the source.
 */
class Transfers
{
    public const MAX_ITEMS = 200;

    /**
     * @param  array<int, array{variant_id:int, quantity:int}>  $items
     */
    public function create(int $fromId, int $toId, array $items, ?string $note = null, ?string $createdBy = null): StockTransfer
    {
        if ($fromId === $toId) {
            throw ValidationException::withMessages(['to_location_id' => __('调出和调入不能是同一个地点')]);
        }
        $from = Location::findOrFail($fromId);   // store-scoped
        $to = Location::findOrFail($toId);
        $qty = [];
        foreach ($items as $i) {
            $q = (int) ($i['quantity'] ?? 0);
            if ($q > 0) {
                $qty[(int) $i['variant_id']] = ($qty[(int) $i['variant_id']] ?? 0) + $q;
            }
        }
        if (! $qty) {
            throw ValidationException::withMessages(['items' => __('请至少添加一件要调拨的商品')]);
        }
        if (count($qty) > self::MAX_ITEMS) {
            throw ValidationException::withMessages(['items' => __('一次最多调拨 :p0 个规格', ['p0' => self::MAX_ITEMS])]);
        }
        $variants = ProductVariant::with('product:id,title')->whereIn('id', array_keys($qty))->get()->keyBy('id');
        if ($variants->count() !== count($qty)) {
            throw ValidationException::withMessages(['items' => __('有商品不存在或已删除')]);
        }

        return DB::transaction(function () use ($from, $to, $qty, $variants, $note, $createdBy) {
            DB::table('stores')->where('id', $from->store_id)->lockForUpdate()->first();   // serialize numbering
            $number = max(1000, (int) StockTransfer::where('store_id', $from->store_id)->max('number')) + 1;

            return StockTransfer::create([
                'store_id' => $from->store_id, 'number' => $number, 'from_location_id' => $from->id, 'to_location_id' => $to->id, 'status' => 'draft',
                'items' => collect($qty)->map(fn ($q, $id) => [
                    'variant_id' => $id, 'sku' => $variants[$id]->sku,
                    'title' => $variants[$id]->product?->title.($variants[$id]->title !== 'Default' ? ' · '.$variants[$id]->title : ''),
                    'quantity' => $q, 'received' => 0,
                ])->values()->all(),
                'note' => $note !== null ? mb_substr($note, 0, 1000) : null,
                'created_by' => $createdBy !== null ? mb_substr($createdBy, 0, 40) : null,
            ]);
        });
    }

    /** Send it: the goods leave the source location. */
    public function ship(StockTransfer $t): StockTransfer
    {
        return DB::transaction(function () use ($t) {
            $t = StockTransfer::whereKey($t->id)->lockForUpdate()->firstOrFail();
            $this->expect($t, ['draft']);
            foreach ($t->items as $i) {
                Inventory::change((int) $i['variant_id'], -(int) $i['quantity'], 'transfer', null, $t->name(), (int) $t->from_location_id);
            }
            $t->forceFill(['status' => 'in_transit', 'shipped_at' => now()])->save();

            return $t;
        });
    }

    /**
     * What arrived at the destination: variant id => quantity (null = everything still on the way). When all
     * has arrived the transfer is "received"; otherwise it stays in transit for the rest.
     *
     * @param  array<int,int>|null  $quantities
     */
    public function receive(StockTransfer $t, ?array $quantities = null): StockTransfer
    {
        return DB::transaction(function () use ($t, $quantities) {
            $t = StockTransfer::whereKey($t->id)->lockForUpdate()->firstOrFail();
            $this->expect($t, ['in_transit']);
            $items = $t->items;
            $any = false;
            foreach ($items as $k => $i) {
                $open = (int) $i['quantity'] - (int) ($i['received'] ?? 0);
                $q = $quantities === null ? $open : min($open, max(0, (int) ($quantities[$i['variant_id']] ?? 0)));
                if ($q > 0) {
                    Inventory::change((int) $i['variant_id'], $q, 'transfer', null, $t->name(), (int) $t->to_location_id);
                    $items[$k]['received'] = (int) ($i['received'] ?? 0) + $q;
                    $any = true;
                }
            }
            if (! $any) {
                throw ValidationException::withMessages(['items' => __('请填写收到的数量')]);
            }
            $done = collect($items)->every(fn ($i) => (int) $i['received'] >= (int) $i['quantity']);
            $t->forceFill(['items' => $items, 'status' => $done ? 'received' : 'in_transit', 'received_at' => $done ? now() : null])->save();

            return $t;
        });
    }

    /** Cancel: a draft simply stops; a shipped transfer puts what never arrived back at the source. */
    public function cancel(StockTransfer $t): StockTransfer
    {
        return DB::transaction(function () use ($t) {
            $t = StockTransfer::whereKey($t->id)->lockForUpdate()->firstOrFail();
            $this->expect($t, ['draft', 'in_transit']);
            if ($t->status === 'in_transit') {
                foreach ($t->items as $i) {
                    $open = (int) $i['quantity'] - (int) ($i['received'] ?? 0);
                    if ($open > 0) {
                        Inventory::change((int) $i['variant_id'], $open, 'transfer', null, $t->name().' '.__('取消'), (int) $t->from_location_id);
                    }
                }
            }
            $t->forceFill(['status' => 'cancelled'])->save();

            return $t;
        });
    }

    private function expect(StockTransfer $t, array $statuses): void
    {
        if (! in_array($t->status, $statuses, true)) {
            throw ValidationException::withMessages(['status' => __('调拨单当前状态不能进行这个操作')]);
        }
    }
}
