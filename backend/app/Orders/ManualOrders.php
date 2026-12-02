<?php

namespace App\Orders;

use App\Models\Customer;
use App\Models\Discount;
use App\Models\InventoryLevel;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Notifications\OrderNotifier;
use App\Services\DiscountService;
use App\Services\Inventory;
use App\Services\TaxService;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Orders created by the merchant rather than the storefront checkout: admin manual orders, accepted quotes,
 * wholesale-catalog API orders and in-store POS sales. Stock is taken like a normal order; payment is
 * recorded as paid now or left pending (bank transfer, cash on delivery, payment terms).
 *
 * Keys of $data (besides the admin form's): gateway (manual|terms|pos), source, channel, company_id, po_number,
 * payment_due_days, allow_oversell, customer_id (attach an existing customer, email optional), location_id (sell
 * from this location instead of routing), stock_reason, fulfillment_status, discount_code + apply_promotions
 * (through DiscountService), gift_card_codes (spent after the total is known), tax_country / tax_province,
 * tenders (POS: must cover the total, see App\Pos\PosCheckout::settle), pos_shift_id, staff_user_id, log_message.
 */
class ManualOrders
{
    public function create(Store $store, array $data, ?int $userId): Order
    {
        $order = DB::transaction(function () use ($store, $data, $userId) {
            $variants = ProductVariant::with('product')->whereIn('id', array_column($data['items'], 'variant_id'))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $locationId = isset($data['location_id']) ? (int) $data['location_id'] : null;
            $levels = $locationId
                ? InventoryLevel::where('location_id', $locationId)->whereIn('variant_id', $variants->keys())->pluck('available', 'variant_id')
                : collect();

            $lines = [];
            $subtotal = 0;
            foreach ($data['items'] as $i => $item) {
                $v = $variants->get($item['variant_id']);
                if (! $v) {
                    throw ValidationException::withMessages(["items.$i.variant_id" => __('商品不存在')]);
                }
                $needed = collect($data['items'])->where('variant_id', $v->id)->sum('quantity');
                $have = $locationId ? (int) ($levels[$v->id] ?? 0) : (int) $v->inventory_quantity;   // POS sells from the till's location
                if (! ($data['allow_oversell'] ?? false) && $have < $needed) {
                    throw ValidationException::withMessages(["items.$i.quantity" => __('「:p0」库存只剩 :p1 件', ['p0' => $v->product->title, 'p1' => $have])]);
                }
                $price = isset($item['price']) && $item['price'] !== '' ? Money::toMinor($item['price']) : $v->price;
                $lineTotal = $price * $item['quantity'];
                $subtotal += $lineTotal;
                $lines[] = [$v, (int) $item['quantity'], $price, $lineTotal];
            }

            // Discount: a typed code and automatic promotions (same rules as the storefront), or a manual amount
            $discount = 0;
            $discountLines = null;
            $code = null;
            $promotions = [];
            if (($data['discount_code'] ?? '') !== '' || ($data['apply_promotions'] ?? false)) {
                if (($data['discount_code'] ?? '') !== '') {
                    $code = Discount::where('code', Discount::normalizeCode($data['discount_code']))->lockForUpdate()->first();
                    app(DiscountService::class)->assertUsable($code, $subtotal, $data['email'] ?? null, $store->currency);
                }
                $found = app(DiscountService::class)->discountsFor(array_map(fn ($l) => [$l[0], $l[1], $l[2]], $lines), $code);
                if ($code && ! $found['code_used']) {
                    $code = null;   // a bigger promotion that can't be combined wins
                }
                $discount = min($subtotal, (int) $found['amount']);
                $discountLines = $found['lines'] ?: null;
                $promotions = $found['promotions'] ?? [];
            }
            if (($data['discount_value'] ?? 0) > 0) {
                $manual = ($data['discount_type'] ?? 'amount') === 'percent'
                    ? (int) round(($subtotal - $discount) * min(100, (float) $data['discount_value']) / 100)
                    : min($subtotal - $discount, Money::toMinor($data['discount_value']));
                $discount += $manual;
                $discountLines = [...($discountLines ?? []), ['type' => 'manual', 'id' => null, 'title' => $data['discount_reason'] ?? __('手动折扣'), 'amount' => $manual]];
            }
            $shipping = isset($data['shipping_price']) ? Money::toMinor($data['shipping_price']) : 0;
            $total = $subtotal - $discount + $shipping;

            $tax = ['amount' => 0, 'included' => false, 'lines' => []];
            if ($data['charge_tax'] ?? false) {
                $taxable = array_sum(array_map(fn ($l) => $l[0]->product->taxable ? $l[3] : 0, $lines));
                $tax = app(TaxService::class)->calculate($store, TaxService::taxableAfterDiscount($subtotal, $taxable, $discount),
                    $shipping, $data['tax_country'] ?? $data['country'] ?? null, $data['tax_province'] ?? $data['province'] ?? null, $data);
                if (! $tax['included']) {
                    $total += $tax['amount'];
                }
            }

            $customer = $this->customer($data);

            $lockedStore = Store::whereKey($store->id)->lockForUpdate()->first();
            $number = max(1000, (int) Order::where('store_id', $lockedStore->id)->max('number')) + 1;

            $order = Order::create([
                'number' => $number,
                'token' => (string) Str::uuid(),
                'customer_id' => $customer?->id,
                'email' => $customer?->email ?? '',
                'currency' => $store->currency,
                'locale' => $customer?->locale ?? $store->locale ?? 'en',
                'subtotal' => $subtotal,
                'shipping_total' => $shipping,
                'discount_code' => $code?->code,
                'discount_total' => $discount,
                'discount_lines' => $discount ? $discountLines : null,
                'tax_total' => $tax['amount'],
                'taxes_included' => $tax['included'],
                'tax_lines' => $tax['lines'] ?: null,
                'total' => max(0, $total),
                'shipping_address' => collect($data)->only('first_name', 'last_name', 'address1', 'address2', 'city', 'province', 'zip', 'country', 'phone')
                    ->filter(fn ($x) => $x !== null && $x !== '')->all(),
                'shipping_method' => ($data['shipping_name'] ?? null) || $shipping ? ['id' => null, 'name' => $data['shipping_name'] ?? __('运费'), 'description' => null, 'price' => $shipping] : null,
                'payment_gateway' => $data['gateway'] ?? 'manual',
                'financial_status' => 'pending',
                'fulfillment_status' => 'unfulfilled',
                'note' => $data['note'] ?? null,
            ]);
            $order->forceFill([
                'source' => $data['source'] ?? 'admin', 'created_by' => $userId, 'company_id' => $data['company_id'] ?? null,
                'channel' => $data['channel'] ?? self::channelFor($data),
                'po_number' => $data['po_number'] ?? null, 'wholesale_catalog_id' => $data['wholesale_catalog_id'] ?? null,
                // Created inside a market (distributor orders through a market catalog): its currency and rate
                'market_id' => app(\App\Markets\MarketContext::class)->market()?->id, 'exchange_rate' => app(\App\Markets\MarketContext::class)->rate(),
                'payment_due_at' => ($data['gateway'] ?? null) === 'terms' ? now()->addDays(max(1, (int) ($data['payment_due_days'] ?? 30))) : null,
                'pos_shift_id' => $data['pos_shift_id'] ?? null, 'staff_user_id' => $data['staff_user_id'] ?? null,
            ])->save();

            // Gift cards (incl. points turned into credit at the till) pay part of the total, like at checkout
            $giftCards = 0;
            foreach (array_unique(array_filter($data['gift_card_codes'] ?? [])) as $gcCode) {
                [$card, $take] = app(\App\GiftCards\GiftCards::class)->spend($gcCode, $order->total, $order);
                if ($take > 0) {
                    $giftCards += $take;
                    $order->forceFill(['gift_card_id' => $card->id, 'gift_card_total' => $giftCards, 'total' => $order->total - $take])->save();
                }
            }
            if (array_key_exists('tenders', $data)) {
                $order->forceFill(['tenders' => \App\Pos\PosCheckout::settle($data['tenders'] ?? [], (int) $order->total)])->save();
            }
            $code?->increment('usage_count');
            foreach ($promotions as $p) {
                \App\Models\Promotion::withoutGlobalScope('store')->whereKey($p['id'])->incrementEach(['orders_count' => 1, 'discount_total' => $p['amount']]);
            }

            foreach ($lines as [$v, $qty, $price, $lineTotal]) {
                $order->items()->create([
                    'product_id' => $v->product_id,
                    'variant_id' => $v->id,
                    'title' => $v->product->title,
                    'variant_title' => $v->title === 'Default' ? null : $v->title,
                    'sku' => $v->sku,
                    'image' => $v->image?->url() ?? $v->product->featured_image,
                    'price' => $price,
                    'quantity' => $qty,
                    'total' => $lineTotal,
                ]);
            }
            if ($locationId) {
                $order->forceFill(['location_id' => $locationId])->save();
            } else {
                $locationId = \App\Inventory\OrderRouting::assign($order->load('items'));   // the market's warehouse with the stock
            }
            foreach ($lines as [$v, $qty]) {
                Inventory::change($v->id, -$qty, $data['stock_reason'] ?? 'order', $order->id, null, $locationId);
            }
            if (($data['fulfillment_status'] ?? null) === 'fulfilled') {   // carried out of the shop
                $order->forceFill(['fulfillment_status' => 'fulfilled', 'fulfilled_at' => now()])->save();
            }
            $order->log('placed', $data['log_message'] ?? match ($data['source'] ?? 'admin') {
                'quote' => __('买家接受了报价 :p0', ['p0' => $data['quote_name'] ?? '']),
                'wholesale_api' => __('分销商通过批发目录「:p0」的接口下单，确认运费和付款方式后再发货', ['p0' => $data['catalog_name'] ?? '']),
                default => __('商家在后台创建了订单'),
            });

            return $order;
        });

        app(OrderNotifier::class)->orderPlaced($order);
        if ($data['payment'] === 'paid') {
            $order->markPaid();
        }
        app(\App\Webhooks\Webhooks::class)->orderEvent($order->fresh(), 'orders/create');

        return $order->fresh();
    }

    /** Sales channel of a merchant-created order (orders.channel). */
    public static function channelFor(array $data): string
    {
        return match (true) {
            ($data['source'] ?? null) === 'wholesale_api', ! empty($data['company_id']) => 'b2b',
            ($data['source'] ?? null) === 'api' => 'api',
            default => 'online',
        };
    }

    /** The order's customer: the one picked (POS), found or created by email, or none (walk-in sale). */
    private function customer(array $data): ?Customer
    {
        if (! empty($data['customer_id'])) {
            $customer = Customer::findOrFail((int) $data['customer_id']);
        } elseif (($data['email'] ?? '') !== '') {
            $customer = Customer::firstOrNew(['email' => Str::lower($data['email'])]);
            $customer->fill(array_filter([
                'first_name' => $data['first_name'] ?? null, 'last_name' => $data['last_name'] ?? null, 'phone' => $data['phone'] ?? null,
            ], fn ($x) => $x !== null && $x !== '') + ['first_name' => $customer->first_name]);
        } else {
            return null;
        }
        $customer->orders_count = ($customer->orders_count ?? 0) + 1;
        $customer->save();

        return $customer;
    }
}
