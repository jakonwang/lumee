{{-- 到店自提 progress on the order page: placed → preparing → ready for pickup → picked up. Expects $order. --}}
@php
    $pStatus = $order->pickup_status ?? ($order->fulfillment_status === 'fulfilled' ? 'picked_up' : 'preparing');
    $pStep = ['preparing' => 2, 'ready' => 3, 'picked_up' => 4][$pStatus] ?? 2;
    $pTimes = [$order->created_at, null, $order->pickup_ready_at, $order->picked_up_at];
@endphp
<div class="trk pk">
    <div class="trk-head">
        <strong>{{ ['preparing' => __('We’re preparing your order for pickup.'), 'ready' => __('Your order is ready for pickup.'), 'picked_up' => __('Picked up')][$pStatus] ?? '' }}</strong>
        @if ($pStatus === 'ready' && $order->pickup_ready_at)
            <span class="trk-sub">{{ __('Ready since :time', ['time' => $order->pickup_ready_at->copy()->locale(app()->getLocale())->isoFormat('lll')]) }}</span>
        @endif
    </div>
    <ol class="trk-steps" aria-label="{{ __('Pickup progress') }}">
        @foreach ([__('Order placed'), __('Preparing'), __('Ready for pickup'), __('Picked up')] as $i => $label)
            <li @class(['done' => $i < $pStep])>{{ $label }}@if ($i < $pStep && $pTimes[$i])<br><span class="trk-time">{{ $pTimes[$i]->copy()->locale(app()->getLocale())->isoFormat('MMM D, HH:mm') }}</span>@endif</li>
        @endforeach
    </ol>
</div>
@once
<style>
    .trk { margin-top: 16px; padding: 16px 18px; border: 1px solid var(--border, #e5e5e5); border-radius: 12px; font-size: 14px; }
    .trk-head { display: grid; gap: 2px; }
    .trk-sub { color: var(--ink-muted); font-size: 13px; }
    .trk-steps { list-style: none; display: grid; grid-template-columns: repeat(4, 1fr); gap: 6px; padding: 0; margin: 14px 0 6px; }
    .trk-steps li { position: relative; padding-top: 12px; font-size: 12px; color: var(--ink-muted); }
    .trk-steps li::before { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 4px; border-radius: 2px; background: var(--border, #e5e5e5); }
    .trk-steps li.done { color: var(--ink); }
    .trk-steps li.done::before { background: var(--rose-gold-500, #0E8A5F); }
    .trk-time { color: var(--ink-muted); font-size: 11px; font-variant-numeric: tabular-nums; }
</style>
@endonce
