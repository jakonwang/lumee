<?php

namespace App\Orders;

use App\Models\Order;
use App\Models\ProductSource;
use App\Models\SupplierOrder;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Dropship purchasing (代发采购): orders whose goods the merchant still has to buy from the supplier, worked out from
 * the orders themselves, so every way an order comes in (checkout, manual, subscription, COD) is covered:
 *
 *   paid (or cash on delivery), not cancelled, not shipped, not an in-store pickup, with at least one collected product
 *
 * "to_buy" has no SupplierOrder yet; "ordered" has one (the supplier's order number). Shipping the order in the admin
 * takes it off the list. Not bought within BUY_WITHIN_HOURS of payment counts as late (self-check, AI manager).
 */
class Dropship
{
    public const BUY_WITHIN_HOURS = 24;

    public const STATUSES = ['to_buy', 'ordered'];

    /** Orders waiting on the supplier: to_buy | ordered */
    public function query(string $status): Builder
    {
        $sourced = ProductSource::select('product_id');
        $q = Order::whereNull('cancelled_at')->where('fulfillment_status', '!=', 'fulfilled')->whereNull('pickup_status')
            ->where(fn ($q) => $q->whereIn('financial_status', ['paid', 'partially_refunded'])
                ->orWhere(fn ($q) => $q->where('payment_gateway', 'cod')->where('financial_status', 'pending')))
            ->whereHas('items', fn ($q) => $q->whereIn('product_id', $sourced));

        return $status === 'ordered'
            ? $q->whereIn('id', SupplierOrder::select('order_id'))
            : $q->whereNotIn('id', SupplierOrder::select('order_id'));
    }

    /** @return array{to_buy: int, ordered: int, late: int} */
    public function counts(): array
    {
        return ['to_buy' => $this->query('to_buy')->count(), 'ordered' => $this->query('ordered')->count(), 'late' => $this->late()->count()];
    }

    /** Orders still to buy, paid more than BUY_WITHIN_HOURS ago */
    public function late(): Builder
    {
        $before = now()->subHours(self::BUY_WITHIN_HOURS);

        return $this->query('to_buy')->where(fn ($q) => $q->where('paid_at', '<', $before)->orWhere(fn ($q) => $q->whereNull('paid_at')->where('created_at', '<', $before)));
    }

    /** The list: oldest first, with each line's supplier page, options and cost, and the address to ship to */
    public function rows(string $status, int $limit = 100): Collection
    {
        $orders = $this->query($status)->with('items')->oldest('id')->limit($limit)->get();
        $sources = ProductSource::whereIn('product_id', $orders->flatMap->items->pluck('product_id')->filter()->unique())
            ->latest('id')->get()->unique('product_id')->keyBy('product_id');
        $bought = SupplierOrder::whereIn('order_id', $orders->pluck('id'))->get()->keyBy('order_id');

        return $orders->map(function (Order $o) use ($sources, $bought) {
            $since = $o->paid_at ?? $o->created_at;
            $a = (array) $o->shipping_address;
            $s = $bought[$o->id] ?? null;

            return [
                'id' => $o->id, 'name' => $o->name(), 'placed_at' => $o->created_at?->toIso8601String(), 'paid_at' => $o->paid_at?->toIso8601String(),
                'hours_waiting' => (int) $since?->diffInHours(now()), 'late' => ! $s && $since && $since->lt(now()->subHours(self::BUY_WITHIN_HOURS)),
                'cod' => $o->payment_gateway === 'cod', 'shipping_method' => $o->shipping_method['name'] ?? null,
                'address' => self::address($a), 'country' => $a['country'] ?? null,
                'lines' => $o->items->filter(fn ($i) => $i->refundableQuantity() > 0)->map(fn ($i) => [
                    'title' => $i->title, 'variant' => $i->variant_title, 'sku' => $i->sku, 'image' => $i->image, 'quantity' => $i->refundableQuantity(),
                    'unit_cost' => $i->unit_cost === null ? null : Money::format($i->unit_cost),
                    'supplier' => isset($sources[$i->product_id]) ? ['url' => $sources[$i->product_id]->url, 'platform' => $sources[$i->product_id]->platform] : null,
                ])->values()->all(),
                'supplier_order' => $s ? ['ref' => $s->supplier_ref, 'cost' => $s->cost === null ? null : Money::format($s->cost), 'note' => $s->note,
                    'ordered_at' => $s->created_at?->toIso8601String()] : null,
            ];
        })->values();
    }

    /** The ship-to address as the lines a supplier's checkout asks for, ready to copy */
    public static function address(array $a): string
    {
        $name = trim(($a['first_name'] ?? '').' '.($a['last_name'] ?? '')) ?: ($a['name'] ?? '');

        return implode("\n", array_values(array_filter([
            $name, $a['address1'] ?? null, $a['address2'] ?? null,
            trim(implode(', ', array_filter([$a['city'] ?? null, $a['province'] ?? null, $a['zip'] ?? null]))),
            $a['country'] ?? null, isset($a['phone']) && $a['phone'] ? 'Tel: '.$a['phone'] : null,
        ])));
    }
}
