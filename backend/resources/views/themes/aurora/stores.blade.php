@extends($theme->view('layout'))

@section('title', __('Our stores').' – '.$store->name)
@section('description', __('Visit :store in person: opening hours, addresses, directions and in-store pickup.', ['store' => $store->name]))

@push('head')
    @include($theme->view('partials.store-locator-styles'))
    @if ($schema)
        <script type="application/ld+json">{!! json_encode(count($schema) === 1 ? $schema[0] : ['@context' => 'https://schema.org', '@graph' => array_map(fn ($s) => array_diff_key($s, ['@context' => 1]), $schema)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    @endif
@endpush

@section('content')
    <div class="wrap sl-page">
        <header class="sl-head">
            <div class="eyebrow">{{ __('Visit us') }}</div>
            <h1 class="display">{{ __('Our stores') }}</h1>
            @if ($cards)
                <p class="sl-sub">{{ trans_choice(':count store|:count stores', count($cards)) }}@if (collect($cards)->contains('pickup', true)) · {{ __('Order online, pick up in store') }}@endif</p>
            @endif
        </header>

        @if (! $cards)
            <p class="sl-empty">{{ __('We have no stores in your region yet.') }} <a href="/collections/all">{{ __('Shop online') }}</a></p>
        @else
            @include($theme->view('partials.store-locator-list'), ['cards' => $cards, 'withMap' => true])
        @endif
    </div>
@endsection
