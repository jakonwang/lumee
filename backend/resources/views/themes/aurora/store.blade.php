@extends($theme->view('layout'))

@section('title', $card['name'].' – '.$store->name)
@section('description', trim($card['name'].' · '.$card['address'].($card['hours'] ? ' · '.$card['hours'] : '')))

@push('head')
    @include($theme->view('partials.store-locator-styles'))
    <script type="application/ld+json">{!! json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endpush

@section('content')
    <div class="wrap sl-page">
        <nav class="sl-sub" style="padding-top:32px" aria-label="{{ __('Breadcrumb') }}"><a href="/stores">← {{ __('All stores') }}</a></nav>
        <header class="sl-head" style="text-align:start;padding-top:16px">
            <div class="eyebrow">{{ $card['type'] === 'popup' ? __('Pop-up store') : __('Store') }}</div>
            <h1 class="display">{{ $card['name'] }}</h1>
            @if ($card['open_label'])
                <p class="sl-open {{ $card['open_now'] ? 'is-open' : 'is-closed' }}" style="margin-top:12px">{{ $card['open_label'] }}</p>
            @endif
        </header>

        <div class="sl-detail">
            <div>
                @if ($card['address'])
                    <div class="sl-block-title">{{ __('Address') }}</div>
                    <p class="sl-addr" style="font-size:16px">{{ $card['address'] }}</p>
                @endif
                @if ($card['phone'])
                    <div class="sl-block-title">{{ __('Phone') }}</div>
                    <p class="sl-addr"><a class="sl-link" href="{{ $card['tel'] }}">{{ $card['phone'] }}</a></p>
                @endif
                @if ($week)
                    <div class="sl-block-title">{{ __('Opening hours') }}</div>
                    <table class="sl-week">
                        @foreach ($week as $d)
                            <tr class="{{ $d['today'] ? 'is-today' : '' }}"><td>{{ $d['name'] }}@if ($d['today']) · {{ __('Today') }}@endif</td><td>{{ $d['hours'] ?? __('Closed') }}</td></tr>
                        @endforeach
                    </table>
                @endif
                @if (! empty($location->hours['note']))
                    <p class="sl-hours">{{ $location->hours['note'] }}</p>
                @endif
                @if ($card['pickup'])
                    <div class="sl-block-title">{{ __('In-store pickup') }}</div>
                    <p class="sl-pickup">{{ __('Order online and collect here, usually ready in ~:hours h.', ['hours' => $card['ready_hours']]) }}</p>
                    @if ($card['instructions'])<p class="sl-hours">{{ $card['instructions'] }}</p>@endif
                @endif
                <a class="btn" href="{{ $card['directions'] }}" target="_blank" rel="noopener">{{ __('Get directions') }}</a>
            </div>
            @if ($card['map'])
                <div class="sl-map">
                    <iframe title="{{ __('Map') }}" src="{{ $card['map'] }}" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>
                    <p class="sl-map-credit">© <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a></p>
                </div>
            @endif
        </div>
    </div>
@endsection
