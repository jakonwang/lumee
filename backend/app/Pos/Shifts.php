<?php

namespace App\Pos;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PosRegister;
use App\Models\PosShift;
use App\Models\Refund;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cash shifts (班次): open a register with a float, sell, then count the drawer and close.
 * Expected cash = opening float + cash taken (net of change) − cash refunded during the shift.
 * report() is the X report while open and the Z report once closed (its totals are frozen at close).
 */
class Shifts
{
    public function open(PosRegister $register, ?int $userId, int $openingCash, ?string $note = null): PosShift
    {
        if (! $register->active) {
            throw ValidationException::withMessages(['register_id' => __('收银机已停用')]);
        }

        return DB::transaction(function () use ($register, $userId, $openingCash, $note) {
            PosRegister::whereKey($register->id)->lockForUpdate()->first();
            if ($register->openShift()) {
                throw ValidationException::withMessages(['register_id' => __('这台收银机已经开班了')]);
            }

            return PosShift::create([
                'register_id' => $register->id, 'user_id' => $userId, 'opened_at' => now(), 'opening_cash' => max(0, $openingCash),
                'expected_cash' => max(0, $openingCash), 'note' => $note, 'totals' => self::EMPTY,
            ]);
        });
    }

    public function close(PosShift $shift, int $countedCash, ?string $note = null): PosShift
    {
        return DB::transaction(function () use ($shift, $countedCash, $note) {
            $locked = PosShift::whereKey($shift->id)->lockForUpdate()->firstOrFail();
            if (! $locked->isOpen()) {
                throw ValidationException::withMessages(['shift' => __('这个班次已经结束')]);
            }
            $totals = $this->totals($locked);
            $expected = $locked->opening_cash + $totals['cash'] - $totals['cash_refunds'];
            $locked->forceFill([
                'closed_at' => now(), 'totals' => $totals, 'expected_cash' => $expected, 'counted_cash' => $countedCash,
                'difference' => $countedCash - $expected, 'note' => $note !== null && $note !== '' ? mb_substr($note, 0, 500) : $locked->note,
            ])->save();

            return $locked;
        });
    }

    public const EMPTY = ['orders' => 0, 'gross' => 0, 'cash' => 0, 'card' => 0, 'other' => 0, 'refunds' => 0, 'cash_refunds' => 0, 'discounts' => 0, 'tax' => 0, 'items' => 0];

    /** Money taken in the shift by tender (cash net of change), refunds given at the till, discounts and tax. */
    public function totals(PosShift $shift): array
    {
        $t = self::EMPTY;
        $orders = Order::where('pos_shift_id', $shift->id)->whereNull('cancelled_at')
            ->get(['id', 'total', 'discount_total', 'tax_total', 'taxes_included', 'tenders']);
        foreach ($orders as $o) {
            $t['orders']++;
            $t['gross'] += (int) $o->total;
            $t['discounts'] += (int) $o->discount_total;
            $t['tax'] += (int) $o->tax_total;
            foreach ((array) $o->tenders as $tender) {
                $m = in_array($tender['method'] ?? '', PosCheckout::TENDERS, true) ? $tender['method'] : 'other';
                $t[$m] += (int) $tender['amount'] - (int) ($tender['change'] ?? 0);
            }
        }
        $t['items'] = $orders->isEmpty() ? 0 : (int) OrderItem::whereIn('order_id', $orders->pluck('id'))->sum('quantity');
        $refunds = Refund::where('pos_shift_id', $shift->id)->get(['amount', 'pos_method']);
        $t['refunds'] = (int) $refunds->sum('amount');
        $t['cash_refunds'] = (int) $refunds->where('pos_method', 'cash')->sum('amount');

        return $t;
    }

    /** X report (open shift, live numbers) or Z report (closed, frozen). Amounts as decimal strings. */
    public function report(PosShift $shift): array
    {
        $open = $shift->isOpen();
        $totals = $open ? $this->totals($shift) : array_replace(self::EMPTY, (array) $shift->totals);
        $expected = $open ? $shift->opening_cash + $totals['cash'] - $totals['cash_refunds'] : (int) $shift->expected_cash;
        $top = OrderItem::query()->whereIn('order_id', Order::where('pos_shift_id', $shift->id)->whereNull('cancelled_at')->select('id'))
            ->selectRaw('title, sku, SUM(quantity) as qty, SUM(total) as revenue')->groupBy('title', 'sku')->orderByDesc('qty')->limit(5)->get();
        $register = $shift->register()->with('location:id,name,code')->first();

        return [
            'id' => $shift->id,
            'kind' => $open ? 'X' : 'Z',
            'register' => $register?->only('id', 'name'),
            'location' => $register?->location?->only('id', 'name', 'code'),
            'user' => $shift->user?->name,
            'opened_at' => $shift->opened_at,
            'closed_at' => $shift->closed_at,
            'opening_cash' => Money::format($shift->opening_cash),
            'expected_cash' => Money::format($expected),
            'counted_cash' => $shift->counted_cash !== null ? Money::format($shift->counted_cash) : null,
            'difference' => $shift->difference !== null ? Money::format($shift->difference) : null,
            'note' => $shift->note,
            'totals' => [
                'orders' => $totals['orders'], 'items' => $totals['items'],
                ...collect($totals)->except('orders', 'items')->map(fn ($v) => Money::format((int) $v))->all(),
            ],
            'top_products' => $top->map(fn ($r) => ['title' => $r->title, 'sku' => $r->sku, 'quantity' => (int) $r->qty, 'revenue' => Money::format((int) $r->revenue)])->values(),
        ];
    }
}
