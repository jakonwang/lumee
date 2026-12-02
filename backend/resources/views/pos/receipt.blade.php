{{-- POS receipt: 80mm thermal roll by default, A4 page with ?size=a4. Black on white, prints on any printer. --}}
<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ \App\I18n\Localization::dir(app()->getLocale()) }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ __('Receipt') }} #{{ $order->number }} · {{ $store->name }}</title>
<style>
    @page { size: {{ $size === 'a4' ? 'A4' : '80mm auto' }}; margin: {{ $size === 'a4' ? '16mm' : '0' }}; }
    * { box-sizing: border-box; }
    html, body { margin: 0; padding: 0; background: #fff; color: #000; }
    body { font: {{ $size === 'a4' ? '13px/1.5' : '12px/1.35' }} -apple-system, "Segoe UI", "Helvetica Neue", Arial, "PingFang SC", "Microsoft YaHei", sans-serif; }
    .receipt { width: {{ $size === 'a4' ? '180mm' : '72mm' }}; margin: 0 auto; padding: {{ $size === 'a4' ? '0' : '4mm 0 8mm' }}; }
    .center { text-align: center; }
    .logo { max-height: 18mm; max-width: 60%; margin: 0 auto 2mm; display: block; }
    .store { font-size: 1.25em; font-weight: 700; letter-spacing: .02em; }
    .muted { color: #333; }
    .small { font-size: .9em; }
    .rule { border: 0; border-top: 1px dashed #000; margin: 2.5mm 0; }
    .pre { white-space: pre-line; }
    table { width: 100%; border-collapse: collapse; }
    td { padding: .6mm 0; vertical-align: top; }
    td.num { text-align: end; white-space: nowrap; padding-inline-start: 2mm; }
    .item-title { font-weight: 600; }
    .total td { font-size: 1.2em; font-weight: 700; padding-top: 1.5mm; }
    .qr { margin: 3mm auto 1mm; width: 34mm; }
    .qr svg { width: 100%; height: auto; display: block; }
    .meta td { padding: .2mm 0; }
    @media screen { body { background: #f5f5f5; } .receipt { background: #fff; padding: 6mm {{ $size === 'a4' ? '12mm' : '4mm' }}; margin: 8mm auto; box-shadow: 0 1px 4px rgba(0,0,0,.12); } }
    @media print { body { background: #fff; } .receipt { box-shadow: none; margin: 0 auto; } }
</style>
</head>
<body>
<div class="receipt">
    <div class="center">
        @if ($logo)
            <img class="logo" src="{{ $logo }}" alt="{{ $store->name }}">
        @endif
        <div class="store">{{ $store->name }}</div>
        @if ($location)
            <div class="muted small">{{ $location->name }}</div>
            @if ($location->addressLine() !== '')
                <div class="muted small">{{ $location->addressLine() }}</div>
            @endif
            @if (! empty($location->address['phone']))
                <div class="muted small">{{ $location->address['phone'] }}</div>
            @endif
        @endif
        @if ($register?->receipt_header)
            <div class="pre small" style="margin-top:1.5mm">{{ $register->receipt_header }}</div>
        @endif
    </div>

    <hr class="rule">
    <table class="meta small">
        <tr><td>{{ __('Receipt') }}</td><td class="num">#{{ $order->number }}</td></tr>
        <tr><td>{{ __('Date') }}</td><td class="num">{{ $order->created_at->copy()->setTimezone($location?->timezone ?: ($store->timezone ?: 'UTC'))->format('Y-m-d H:i') }}</td></tr>
        @if ($register)
            <tr><td>{{ __('Register') }}</td><td class="num">{{ $register->name }}</td></tr>
        @endif
        @if ($staff)
            <tr><td>{{ __('Cashier') }}</td><td class="num">{{ $staff }}</td></tr>
        @endif
        @if ($order->customer_id && \App\Pos\PosCheckout::emailable($order->email))
            <tr><td>{{ __('Customer') }}</td><td class="num">{{ $order->email }}</td></tr>
        @endif
    </table>
    <hr class="rule">

    <table>
        @foreach ($order->items as $item)
            <tr>
                <td>
                    <div class="item-title">{{ $item->title }}</div>
                    @if ($item->variant_title)
                        <div class="small muted">{{ $item->variant_title }}</div>
                    @endif
                    <div class="small muted">{{ $item->quantity }} × {{ $money($item->price) }}{{ $item->sku ? ' · '.$item->sku : '' }}</div>
                </td>
                <td class="num">{{ $money($item->total) }}</td>
            </tr>
        @endforeach
    </table>
    <hr class="rule">

    <table>
        <tr><td>{{ __('Subtotal') }}</td><td class="num">{{ $money($order->subtotal) }}</td></tr>
        @foreach ((array) $order->discount_lines as $d)
            <tr>
                <td>{{ __('Discount') }}{{ ! empty($d['title']) ? ' ('.$d['title'].')' : '' }}</td>
                <td class="num">−{{ $money($d['amount'] ?? 0) }}</td>
            </tr>
        @endforeach
        @if (! $order->discount_lines && $order->discount_total > 0)
            <tr><td>{{ __('Discount') }}</td><td class="num">−{{ $money($order->discount_total) }}</td></tr>
        @endif
        @foreach ((array) $order->tax_lines as $t)
            <tr>
                <td>{{ $t['name'] ?? __('Tax') }} {{ isset($t['rate']) ? rtrim(rtrim(number_format((float) $t['rate'], 2), '0'), '.').'%' : '' }}{{ $order->taxes_included ? ' ('.__('included').')' : '' }}</td>
                <td class="num">{{ $money($t['amount'] ?? 0) }}</td>
            </tr>
        @endforeach
        @if ($order->gift_card_total > 0)
            <tr><td>{{ __('Gift card') }}</td><td class="num">−{{ $money($order->gift_card_total) }}</td></tr>
        @endif
        <tr class="total"><td>{{ __('Total') }}</td><td class="num">{{ $money($order->total) }}</td></tr>
    </table>

    @if ($order->tenders)
        <hr class="rule">
        <table>
            @foreach ($order->tenders as $t)
                <tr>
                    <td>{{ match ($t['method'] ?? 'other') { 'cash' => __('Cash'), 'card' => __('Card'), default => __('Other') } }}{{ ! empty($t['reference']) ? ' · '.$t['reference'] : '' }}</td>
                    <td class="num">{{ $money($t['amount'] ?? 0) }}</td>
                </tr>
            @endforeach
            @php
                $change = array_sum(array_column($order->tenders, 'change'));
            @endphp
            @if ($change > 0)
                <tr><td><strong>{{ __('Change') }}</strong></td><td class="num"><strong>{{ $money($change) }}</strong></td></tr>
            @endif
        </table>
    @endif

    @if ($order->refunded_total > 0)
        <hr class="rule">
        <table><tr><td>{{ __('Refunded') }}</td><td class="num">−{{ $money($order->refunded_total) }}</td></tr></table>
    @endif

    <hr class="rule">
    <div class="center">
        <div class="qr">{!! $qr !!}</div>
        <div class="small muted">{{ __('Scan to view your order') }}</div>
        @if ($register?->receipt_footer)
            <div class="pre small" style="margin-top:2mm">{{ $register->receipt_footer }}</div>
        @else
            <div class="small" style="margin-top:2mm">{{ __('Thank you for shopping with us') }}</div>
        @endif
    </div>
</div>
@if ($autoprint)
    <script>window.addEventListener('load', function () { setTimeout(function () { window.print() }, 150) })</script>
@endif
</body>
</html>
