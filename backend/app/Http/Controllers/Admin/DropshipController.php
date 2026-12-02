<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\SupplierOrder;
use App\Orders\Dropship;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Orders › Dropship purchasing (代发采购): what to buy from suppliers for paid orders, and marking it bought. */
class DropshipController extends Controller
{
    public function index(Request $request, Dropship $dropship): JsonResponse
    {
        $status = $request->validate(['status' => ['sometimes', Rule::in(Dropship::STATUSES)]])['status'] ?? 'to_buy';

        return response()->json(['data' => $dropship->rows($status), 'counts' => $dropship->counts(), 'buy_within_hours' => Dropship::BUY_WITHIN_HOURS]);
    }

    /** Bought from the supplier: the supplier's order number, what it cost, a note */
    public function ordered(Request $request, int $order, Dropship $dropship): JsonResponse
    {
        $data = $request->validate([
            'supplier_ref' => ['nullable', 'string', 'max:120'],
            'cost' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $o = $dropship->query('to_buy')->find($order) ?? $dropship->query('ordered')->find($order)
            ?? throw ValidationException::withMessages(['order' => __('这个订单不需要向供应商采购')]);
        SupplierOrder::updateOrCreate(['order_id' => $o->id], [
            'supplier_ref' => $data['supplier_ref'] ?? null, 'note' => $data['note'] ?? null, 'user_id' => $request->user()?->id,
            'cost' => isset($data['cost']) ? Money::toMinor($data['cost']) : null,
        ]);
        $o->log('supplier_ordered', __('已向供应商下单').(! empty($data['supplier_ref']) ? '：'.$data['supplier_ref'] : ''), [], $request->user()?->id);

        return response()->json(['counts' => $dropship->counts()]);
    }

    /** Marked by mistake: back to "to buy" */
    public function undo(Request $request, int $order, Dropship $dropship): JsonResponse
    {
        $o = Order::findOrFail($order);
        SupplierOrder::where('order_id', $o->id)->delete();
        $o->log('supplier_order_undone', __('撤销了“已向供应商下单”'), [], $request->user()?->id);

        return response()->json(['counts' => $dropship->counts()]);
    }
}
