{{--
    Product page › delivery promise for the shopper's country (App\Shipping\DeliveryEstimate): flag + country, the
    business-day window from that country's shipping rate, an "order within 2h 15m" cutoff countdown and the zone's
    free-shipping threshold. Without a country (or rates without transit days) the block's own days are used.
--}}
@php
    $etaDefaults = ['processing' => (int) $s['processing'], 'transit_min' => (int) $s['transit_min'], 'transit_max' => (int) $s['transit_max']];
    $eta = ($s['per_country'] ?? true)
        ? \App\Shipping\DeliveryEstimate::forCountry($store, \App\Shipping\DeliveryEstimate::shopperCountry(), $product ?? null, $etaDefaults)
        : \App\Shipping\DeliveryEstimate::forCountry($store, null, $product ?? null, $etaDefaults);
    $fmt = fn ($d) => $d->locale(app()->getLocale())->isoFormat('ll');
    $etaFree = $eta['free_over'] && ! app(\App\B2B\B2B::class)->hidePrices() ? \App\Support\Money::display($eta['free_over'], $store->currency) : null;
@endphp
<div class="wrap eta" data-section-id="{{ $section['id'] }}">
    <span class="eta-icon" aria-hidden="true">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M3 7h11v9H3zM14 10h4l3 3v3h-7"/><circle cx="7" cy="17.5" r="1.6"/><circle cx="17.5" cy="17.5" r="1.6"/></svg>
    </span>
    <div class="eta-body">
        @if ($eta['country_name'])
            <div class="eta-country"><span aria-hidden="true">{{ $eta['flag'] }}</span> {{ __('Delivery to :country', ['country' => $eta['country_name']]) }}</div>
        @endif
        <strong>{{ $eta['cutoff'] ? __('Arrives between :from and :to', ['from' => $fmt($eta['from']), 'to' => $fmt($eta['to'])]) : __('Order today — arrives between :from and :to', ['from' => $fmt($eta['from']), 'to' => $fmt($eta['to'])]) }}</strong>
        @if ($eta['cutoff'])
            <div class="eta-cutoff" data-cutoff="{{ $eta['cutoff']->toIso8601String() }}" data-h="{{ __('h') }}" data-m="{{ __('m') }}">
                {!! str_replace(':time', '<span class="eta-left">'.e($eta['cutoff']->diffForHumans(null, true)).'</span>', e(__('Order within :time to ship today'))) !!}
            </div>
        @endif
        @if ($etaFree)<div class="eta-note">{{ __('Free shipping over :amount', ['amount' => $etaFree]) }}</div>@endif
        @if ($s['note'])<div class="eta-note">{{ $s['note'] }}</div>@endif
    </div>
</div>
@once
@push('head')
<style>
    .eta { display: flex; gap: 14px; align-items: flex-start; margin-block: 8px 24px; padding-block: 16px; border-block: 1px solid var(--border); font-size: 14px; }
    .eta-icon { color: var(--rose-gold-500); line-height: 0; margin-top: 2px; }
    .eta-body { display: grid; gap: 3px; }
    .eta-country { font-size: 12px; letter-spacing: .08em; text-transform: uppercase; color: var(--ink-muted); }
    .eta-cutoff { color: var(--success, #1A7F4B); font-size: 13px; }
    .eta-left { font-weight: 600; font-variant-numeric: tabular-nums; }
    .eta-note { color: var(--ink-muted); font-size: 13px; }
</style>
@endpush
@push('scripts')
<script>
    // "Order within 2h 15m": counts down to today's dispatch cutoff, then hides (cached pages stay correct)
    lumeeSection('.eta-cutoff[data-cutoff]', function (el) {   // root-scoped: runs again when the editor re-renders the block
        const end = Date.parse(el.dataset.cutoff), left = el.querySelector('.eta-left');
        let timer;
        const tick = function () {
            const s = Math.floor((end - Date.now()) / 1000);
            if (s <= 0) { el.hidden = true; return; }
            const h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60);
            left.textContent = (h ? h + el.dataset.h + ' ' : '') + m + el.dataset.m;
            timer = setTimeout(tick, 30000);
        };
        tick();
        return function () { clearTimeout(timer); };
    });
</script>
@endpush
@endonce
