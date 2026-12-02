<?php

namespace App\Pos;

use App\Loyalty\Points;
use App\Models\Customer;
use App\Models\Order;
use App\Models\PosRegister;
use App\Models\PosShift;
use App\Models\Store;
use App\Notifications\OrderNotifier;
use App\Orders\ManualOrders;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * An in-store sale at a register (门店收银): built through the same path as admin manual orders
 * (App\Orders\ManualOrders), with channel "pos", stock taken at the register's location (reason "pos"),
 * paid and carried out at once. Discount codes, gift cards, points and tax work as online, so a customer's
 * loyalty balance and history are one across the web shop and the shops.
 */
class PosCheckout
{
    public const TENDERS = ['cash', 'card', 'other'];

    /**
     * @param  array{items: array, customer_id?: ?int, customer?: ?array, discount_code?: ?string, gift_card_code?: ?string,
     *     redeem_points?: ?int, tenders: array, note?: ?string, email_receipt?: bool, discount_type?: ?string, discount_value?: mixed}  $data
     */
    public function sell(Store $store, PosRegister $register, PosShift $shift, array $data, ?int $userId): Order
    {
        if (! $shift->isOpen() || (int) $shift->register_id !== (int) $register->id) {
            throw ValidationException::withMessages(['shift' => __('请先开班')]);
        }
        $location = $register->location;
        if (! $location || ! $location->active) {
            throw ValidationException::withMessages(['register' => __('收银机所在的门店已停用')]);
        }

        $order = DB::transaction(function () use ($store, $register, $shift, $data, $userId, $location) {
            $customer = $this->customer($data);
            $giftCards = array_filter([$data['gift_card_code'] ?? null]);
            if (($data['redeem_points'] ?? 0) > 0) {
                if (! $customer) {
                    throw ValidationException::withMessages(['redeem_points' => __('使用积分前请先选择客户')]);
                }
                $giftCards[] = app(Points::class)->redeem($customer, (int) $data['redeem_points'])->code;   // points → credit on this sale
            }
            $address = (array) $location->address;

            return OrderNotifier::quietly(fn () => app(ManualOrders::class)->create($store, [
                'items' => $data['items'],
                'customer_id' => $customer?->id,
                'email' => $customer?->email,
                'gateway' => 'pos',
                'source' => 'pos',
                'channel' => 'pos',
                'location_id' => $location->id,
                'stock_reason' => 'pos',
                'fulfillment_status' => 'fulfilled',
                'shipping_price' => 0,
                'charge_tax' => true,
                'tax_country' => $location->country,
                'tax_province' => $address['province'] ?? null,
                'zip' => $address['zip'] ?? null,
                'city' => $address['city'] ?? null,
                'discount_code' => $data['discount_code'] ?? null,
                'apply_promotions' => true,
                'discount_type' => $data['discount_type'] ?? null,
                'discount_value' => $data['discount_value'] ?? null,
                'discount_reason' => __('门店折扣'),
                'gift_card_codes' => $giftCards,
                'tenders' => $data['tenders'],
                'payment' => 'paid',
                'pos_shift_id' => $shift->id,
                'staff_user_id' => $userId,
                'note' => $data['note'] ?? null,
                'log_message' => __('门店「:p0」收银台「:p1」售出', ['p0' => $location->name, 'p1' => $register->name]),
            ], $userId));
        });

        app(Points::class)->earn($order);   // idempotent (markPaid already ran it): loyalty is the same in every channel
        if (($data['email_receipt'] ?? false) && self::emailable($order->email)) {
            app(OrderNotifier::class)->send($order, 'order_confirmation');
        }

        return $order->fresh();
    }

    /**
     * What the cart costs before taking payment (the till shows it on the pay screen): the same discount, tax,
     * gift card and points rules as sell(), but nothing is written.
     */
    public function quote(Store $store, PosRegister $register, array $data): array
    {
        $location = $register->location;
        $variants = \App\Models\ProductVariant::with('product')->whereIn('id', array_column($data['items'], 'variant_id'))->get()->keyBy('id');
        $lines = [];
        $subtotal = 0;
        foreach ($data['items'] as $item) {
            if ($v = $variants->get($item['variant_id'])) {
                $price = isset($item['price']) && $item['price'] !== '' ? Money::toMinor($item['price']) : (int) $v->price;
                $lines[] = [$v, (int) $item['quantity'], $price, $price * (int) $item['quantity']];
                $subtotal += $price * (int) $item['quantity'];
            }
        }
        $customer = ! empty($data['customer_id']) ? Customer::find((int) $data['customer_id']) : null;
        $code = null;
        if (($data['discount_code'] ?? '') !== '') {
            $code = app(\App\Services\DiscountService::class)->assertUsable(\App\Models\Discount::where('code', \App\Models\Discount::normalizeCode($data['discount_code']))->first(),
                $subtotal, $customer?->email, $store->currency);
        }
        $found = app(\App\Services\DiscountService::class)->discountsFor(array_map(fn ($l) => [$l[0], $l[1], $l[2]], $lines), $code);
        $discount = min($subtotal, (int) $found['amount']);
        $discountLines = $found['lines'] ?? [];
        if (($data['discount_value'] ?? 0) > 0) {
            $manual = ($data['discount_type'] ?? 'amount') === 'percent'
                ? (int) round(($subtotal - $discount) * min(100, (float) $data['discount_value']) / 100)
                : min($subtotal - $discount, Money::toMinor($data['discount_value']));
            $discount += $manual;
            $discountLines[] = ['type' => 'manual', 'id' => null, 'title' => __('门店折扣'), 'amount' => $manual];
        }
        $taxable = array_sum(array_map(fn ($l) => $l[0]->product->taxable ? $l[3] : 0, $lines));
        $tax = app(\App\Services\TaxService::class)->calculate($store, \App\Services\TaxService::taxableAfterDiscount($subtotal, $taxable, $discount),
            0, $location?->country, ((array) $location?->address)['province'] ?? null, []);
        $total = $subtotal - $discount + ($tax['included'] ? 0 : $tax['amount']);

        $points = 0;
        if (($data['redeem_points'] ?? 0) > 0 && $customer) {
            $s = Points::settings($store);
            if ($s['enabled'] && (int) $data['redeem_points'] >= $s['min_redeem'] && (int) $data['redeem_points'] <= (int) $customer->points) {
                $points = min($total, Points::value($store, (int) $data['redeem_points']));
            }
        }
        $gift = 0;
        if (($data['gift_card_code'] ?? '') !== '') {
            $card = app(\App\GiftCards\GiftCards::class)->findUsable((string) $data['gift_card_code'], $store->currency)
                ?? throw ValidationException::withMessages(['gift_card_code' => __('This gift card can no longer be used.')]);
            $gift = min($total - $points, (int) $card->balance);
        }
        $fmt = fn (int $v) => Money::format($v);

        return [
            'subtotal' => $fmt($subtotal), 'discount' => $fmt($discount),
            'discount_lines' => array_map(fn ($l) => ['title' => $l['title'] ?? '', 'amount' => $fmt((int) $l['amount'])], $discountLines),
            'tax' => $fmt((int) $tax['amount']), 'taxes_included' => (bool) $tax['included'], 'tax_lines' => $tax['lines'] ?? [],
            'total' => $fmt(max(0, $total)), 'points_credit' => $fmt($points), 'gift_card' => $fmt($gift), 'due' => $fmt(max(0, $total - $points - $gift)),
        ];
    }

    /**
     * Check the tenders cover the total and work out the change (only cash gives change).
     *
     * @param  array<int, array{method: string, amount: mixed, reference?: ?string}>  $tenders  amounts in major units
     * @return array<int, array{method: string, amount: int, reference: ?string, change: int}> amounts in minor units
     */
    public static function settle(array $tenders, int $total): array
    {
        $rows = [];
        foreach ($tenders as $i => $t) {
            $method = (string) ($t['method'] ?? '');
            $amount = Money::toMinor($t['amount'] ?? 0);
            if (! in_array($method, self::TENDERS, true)) {
                throw ValidationException::withMessages(["tenders.$i.method" => __('不支持的收款方式')]);
            }
            if ($amount <= 0) {
                continue;
            }
            $rows[] = ['method' => $method, 'amount' => $amount, 'reference' => isset($t['reference']) && $t['reference'] !== '' ? mb_substr((string) $t['reference'], 0, 80) : null, 'change' => 0];
        }
        $paid = array_sum(array_column($rows, 'amount'));
        if ($paid < $total) {
            throw ValidationException::withMessages(['tenders' => __('实收金额不足，还差 :p0', ['p0' => Money::format($total - $paid)])]);
        }
        $over = $paid - $total;
        $cash = array_sum(array_map(fn ($r) => $r['method'] === 'cash' ? $r['amount'] : 0, $rows));
        if ($over > $cash) {
            throw ValidationException::withMessages(['tenders' => __('刷卡或其他方式不能超过应收金额，只有现金可以找零')]);
        }
        foreach ($rows as $i => $r) {   // change comes out of the cash tenders
            if ($over > 0 && $r['method'] === 'cash') {
                $give = min($over, $r['amount']);
                $rows[$i]['change'] = $give;
                $over -= $give;
            }
        }

        return $rows;
    }

    /** A real address (not empty, not the placeholder of a phone-only in-store sign-up). */
    public static function emailable(?string $email): bool
    {
        return (string) $email !== '' && ! str_ends_with((string) $email, '.invalid');
    }

    /** Customers matching an email, phone or name (the till's customer search). */
    public static function findCustomers(string $term, int $limit = 8): Collection
    {
        $term = trim($term);
        if ($term === '') {
            return collect();
        }
        $digits = Customer::normalizePhone($term);
        $like = '%'.addcslashes($term, '%_\\').'%';

        return Customer::query()
            ->where(function ($q) use ($term, $like, $digits) {
                $q->where('email', Str::lower($term))->orWhere('email', 'like', $like)
                    ->orWhere('first_name', 'like', $like)->orWhere('last_name', 'like', $like);
                if ($digits !== null && strlen($digits) >= 6) {
                    $q->orWhere('phone_normalized', $digits)->orWhere('phone_normalized', 'like', '%'.substr($digits, -9));
                }
            })
            ->orderByDesc('orders_count')->limit($limit)->get();
    }

    /** The attached customer: picked by id, or created on the spot from email / phone / name. */
    private function customer(array $data): ?Customer
    {
        if (! empty($data['customer_id'])) {
            return Customer::findOrFail((int) $data['customer_id']);
        }
        $new = array_filter((array) ($data['customer'] ?? []), fn ($v) => $v !== null && $v !== '');
        if (! $new) {
            return null;
        }
        $email = Str::lower((string) ($new['email'] ?? ''));
        $phone = Customer::normalizePhone($new['phone'] ?? null);
        $existing = ($email !== '' ? Customer::where('email', $email)->first() : null)
            ?? ($phone ? Customer::where('phone_normalized', $phone)->first() : null);
        if ($existing) {
            return $existing;
        }
        if ($email === '') {   // customers.email is required and unique: in-store sign-ups without email get a placeholder
            if (! $phone) {
                throw ValidationException::withMessages(['customer.email' => __('请填写客户邮箱或手机号')]);
            }
            $email = 'pos-'.$phone.'@walk-in.invalid';
        }

        return Customer::create([
            'email' => $email, 'first_name' => $new['first_name'] ?? null, 'last_name' => $new['last_name'] ?? null, 'phone' => $new['phone'] ?? null,
        ]);
    }
}
