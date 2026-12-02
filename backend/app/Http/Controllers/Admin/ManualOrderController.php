<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Orders\ManualOrders;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Notifications\OrderNotifier;
use App\Support\Money;
use App\Tenancy\CurrentStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Orders created by the merchant (phone / WhatsApp / wholesale / replacement orders).
 * Stock is reserved like a normal order; payment is recorded as paid now or left pending
 * (bank transfer, cash on delivery). The buyer is emailed only if the merchant asks.
 */
class ManualOrderController extends Controller
{
    /** Variant search for the "add products" picker. */
    public function variants(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q'));
        $variants = ProductVariant::with('product:id,title,status,featured_image', 'image')
            ->whereHas('product', fn ($q) => $q->where('status', '!=', 'archived'))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('sku', $term)
                ->orWhereHas('product', fn ($p) => $p->where('title', 'like', '%'.addcslashes($term, '%_\\').'%'))))
            ->orderBy('product_id')->orderBy('position')->limit(40)->get();

        return response()->json(['data' => $variants->map(fn (ProductVariant $v) => [
            'id' => $v->id,
            'product_id' => $v->product_id,
            'title' => $v->product?->title,
            'variant_title' => $v->title === 'Default' ? null : $v->title,
            'sku' => $v->sku,
            'price' => Money::format($v->price),
            'inventory' => (int) $v->inventory_quantity,
            'image' => $v->image?->url() ?? $v->product?->featured_image,
            'status' => $v->product?->status,
        ]), 'countries' => $request->boolean('countries')
            ? collect(\App\Support\Countries::all())->map(fn ($name, $code) => ['code' => $code, 'name' => $name])->values()
            : null]);
    }

    public function store(Request $request, CurrentStore $current): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'first_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:40'],
            'address1' => ['nullable', 'string', 'max:200'],
            'address2' => ['nullable', 'string', 'max:200'],
            'city' => ['nullable', 'string', 'max:100'],
            'province' => ['nullable', 'string', 'max:100'],
            'zip' => ['nullable', 'string', 'max:20'],
            'country' => ['nullable', 'string', 'size:2'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.variant_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:10000'],
            'items.*.price' => ['nullable', 'numeric', 'min:0', 'max:1000000'],   // custom price (wholesale, replacement at 0)
            'shipping_name' => ['nullable', 'string', 'max:100'],
            'shipping_price' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'discount_type' => ['nullable', Rule::in(['amount', 'percent'])],
            'discount_value' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'discount_reason' => ['nullable', 'string', 'max:100'],
            'charge_tax' => ['boolean'],
            'payment' => ['required', Rule::in(['paid', 'pending'])],
            'notify' => ['boolean'],
            'note' => ['nullable', 'string', 'max:2000'],
            'allow_oversell' => ['boolean'],
        ]);
        $store = $current->getOrFail();

        $make = fn () => $this->create($store, $data, $request->user()?->id);
        $order = ($data['notify'] ?? false) ? $make() : OrderNotifier::quietly($make);

        return response()->json(['data' => new OrderResource($order->load('items'))], 201);
    }

    /** Kept for callers of the old location: the logic lives in App\Orders\ManualOrders (shared with the POS). */
    public function create(Store $store, array $data, ?int $userId): Order
    {
        return app(ManualOrders::class)->create($store, $data, $userId);
    }
}
