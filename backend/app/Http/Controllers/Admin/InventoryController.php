<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\InventoryAdjustment;
use App\Models\InventoryLevel;
use App\Models\Location;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Inventory;
use App\Webhooks\Webhooks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Product page › stock: change history per variant, manual adjustments with a reason, and stock per location. */
class InventoryController extends Controller
{
    public function history(Request $request, Product $product): JsonResponse
    {
        $rows = InventoryAdjustment::with('user:id,name')->where('product_id', $product->id)
            ->when($request->query('variant_id'), fn ($q, $v) => $q->where('variant_id', (int) $v))
            ->latest('id')->limit(100)->get();
        $orders = Order::whereIn('id', $rows->pluck('order_id')->filter()->unique())->get(['id', 'number'])->keyBy('id');
        $variants = ProductVariant::where('product_id', $product->id)->pluck('title', 'id');
        $locations = Location::count() > 1 ? Location::pluck('name', 'id') : collect();   // shown once there are several

        return response()->json(['data' => $rows->map(fn ($r) => [
            'id' => $r->id,
            'variant_id' => $r->variant_id,
            'variant' => ($variants[$r->variant_id] ?? null) === 'Default' ? null : ($variants[$r->variant_id] ?? null),
            'delta' => $r->delta,
            'quantity_after' => $r->quantity_after,
            'reason' => $r->reason,
            'location' => $r->location_id ? ($locations[$r->location_id] ?? null) : null,
            'order' => $r->order_id && isset($orders[$r->order_id]) ? ['id' => $r->order_id, 'name' => $orders[$r->order_id]->name()] : null,
            'user' => $r->user?->name,
            'note' => $r->note,
            'created_at' => $r->created_at,
        ])]);
    }

    /** Set the count ("available") or add/remove ("adjustment"), e.g. after a stocktake or damaged goods. */
    public function adjust(Request $request, Product $product, Webhooks $webhooks): JsonResponse
    {
        $data = $request->validate([
            'variant_id' => ['required', 'integer'],
            'available' => ['nullable', 'integer', 'min:-100000', 'max:1000000', 'required_without:adjustment'],
            'adjustment' => ['nullable', 'integer', 'min:-1000000', 'max:1000000', 'required_without:available'],
            'note' => ['nullable', 'string', 'max:200'],
            'location_id' => ['nullable', 'integer'],   // a count at one location; without it "available" is the total
        ]);
        $locationId = isset($data['location_id']) ? Location::findOrFail($data['location_id'])->id : null;

        $variant = DB::transaction(function () use ($data, $product, $locationId) {
            $v = ProductVariant::where('product_id', $product->id)->lockForUpdate()->findOrFail($data['variant_id']);
            if ($locationId !== null && isset($data['available'])) {
                Inventory::set($v->id, (int) $data['available'], 'manual', $locationId, $data['note'] ?? null);

                return $v->fresh();
            }
            $delta = isset($data['available']) ? (int) $data['available'] - (int) $v->inventory_quantity : (int) $data['adjustment'];
            Inventory::change($v->id, $delta, 'manual', null, $data['note'] ?? null, $locationId);

            return $v->fresh();
        });
        $webhooks->productChanged($product->id, 'products/update');

        return response()->json(['data' => ['variant_id' => $variant->id, 'inventory' => (int) $variant->inventory_quantity]]);
    }

    /** GET /admin/inventory/{variant}/levels — the variant's stock at every location. */
    public function levels(ProductVariant $variant): JsonResponse
    {
        return response()->json(['data' => $this->levelRows($variant)]);
    }

    /** PATCH /admin/inventory/{variant}/levels — set the count at one or more locations: levels: [{location_id, available}]. */
    public function updateLevels(Request $request, ProductVariant $variant, Webhooks $webhooks): JsonResponse
    {
        $data = $request->validate([
            'levels' => ['required', 'array', 'min:1', 'max:'.Location::MAX],
            'levels.*.location_id' => ['required', 'integer'],
            'levels.*.available' => ['required', 'integer', 'min:-100000', 'max:1000000'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);
        $ids = Location::whereIn('id', array_column($data['levels'], 'location_id'))->pluck('id')->all();   // store-scoped
        DB::transaction(function () use ($data, $variant, $ids) {
            ProductVariant::whereKey($variant->id)->lockForUpdate()->first();
            foreach ($data['levels'] as $l) {
                if (in_array((int) $l['location_id'], $ids, true)) {
                    Inventory::set($variant->id, (int) $l['available'], 'manual', (int) $l['location_id'], $data['note'] ?? null);
                }
            }
        });
        $webhooks->productChanged($variant->product_id, 'products/update');

        return response()->json(['data' => $this->levelRows($variant->fresh()), 'inventory' => (int) $variant->fresh()->inventory_quantity]);
    }

    private function levelRows(ProductVariant $variant): array
    {
        Inventory::ensureLevels($variant);
        $levels = InventoryLevel::where('variant_id', $variant->id)->pluck('available', 'location_id');

        return Location::orderBy('position')->orderBy('id')->get()->map(fn (Location $l) => [
            'location_id' => $l->id, 'name' => $l->name, 'code' => $l->code, 'type' => $l->type, 'active' => $l->active,
            'ships_online' => $l->ships_online, 'pickup_enabled' => $l->pickup_enabled, 'available' => (int) ($levels[$l->id] ?? 0),
        ])->all();
    }
}
