{{-- Physical stores of this site (the current market's countries): open now, address, directions, optional map. Links to /stores. --}}
@php
    $slAll = \App\Inventory\Locations::locatorFor(app(\App\Markets\MarketContext::class)->market(), $store->id);
    $slCards = $slAll->take(max(1, (int) ($s['limit'] ?? 3)))->map(fn ($l) => \App\Http\Controllers\Storefront\LocationController::card($l))->all();
@endphp
@if ($slCards || $theme->preview)
@push('head')
    @include($theme->view('partials.store-locator-styles'))
@endpush
<section class="section" data-section-id="{{ $section['id'] }}">
    <div class="wrap">
        @if ($s['eyebrow'] || $s['heading'])
            <div class="section-head">
                @if ($s['eyebrow'])<div class="eyebrow">{{ $s['eyebrow'] }}</div>@endif
                @if ($s['heading'])<h2 class="display">{{ $s['heading'] }}</h2>@endif
                @if ($s['text'] ?? '')<p style="color:var(--ink-muted);margin:10px 0 0">{{ $s['text'] }}</p>@endif
            </div>
        @endif
        @if (! $slCards)
            <div class="empty" style="text-align:center;color:var(--ink-muted)">{{ __('Add your shops under Products › Locations to show them here.') }}</div>
        @else
            @include($theme->view('partials.store-locator-list'), ['cards' => $slCards, 'withMap' => (bool) ($s['show_map'] ?? true)])
            @if ($slAll->count() > count($slCards))
                <p style="text-align:center;margin-top:24px"><a class="btn btn-ghost" href="/stores">{{ __('All :count stores', ['count' => $slAll->count()]) }}</a></p>
            @endif
        @endif
    </div>
</section>
@endif
