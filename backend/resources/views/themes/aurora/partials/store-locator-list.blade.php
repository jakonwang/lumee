{{--
    Store locator list: cards (open now / closes at, address, phone, directions) and, when $withMap, an OpenStreetMap embed
    of the chosen shop (no API key). Used by /stores and the "store_locator" block.
    $cards from Storefront\LocationController::card().
--}}
@php($withMap = ($withMap ?? true) && collect($cards)->contains(fn ($c) => $c['map']))
@php($firstMap = collect($cards)->first(fn ($c) => $c['map']))
<div class="sl-grid {{ $withMap ? 'has-map' : '' }}">
    <ol class="sl-list" role="list">
        @foreach ($cards as $c)
            <li class="sl-card {{ $withMap && $c === $firstMap ? 'is-active' : '' }}" @if ($withMap && $c['map']) data-map="{{ $c['map'] }}" @endif>
                <div class="sl-card-top">
                    <h2 class="sl-name"><a href="{{ $c['url'] }}">{{ $c['name'] }}</a></h2>
                    @if ($c['open_label'])
                        <span class="sl-open {{ $c['open_now'] ? 'is-open' : 'is-closed' }}">{{ $c['open_label'] }}</span>
                    @endif
                </div>
                @if ($c['address'])<p class="sl-addr">{{ $c['address'] }}</p>@endif
                @if ($c['hours'])<p class="sl-hours">{{ $c['hours'] }}</p>@endif
                @if ($c['pickup'])
                    <p class="sl-pickup">✓ {{ __('In-store pickup') }} · {{ __('ready in ~:hours h', ['hours' => $c['ready_hours']]) }}</p>
                @endif
                <div class="sl-actions">
                    <a class="sl-link" href="{{ $c['directions'] }}" target="_blank" rel="noopener">{{ __('Directions') }} ↗</a>
                    @if ($c['tel'])<a class="sl-link" href="{{ $c['tel'] }}">{{ $c['phone'] }}</a>@endif
                    <a class="sl-link" href="{{ $c['url'] }}">{{ __('Store details') }}</a>
                    @if ($withMap && $c['map'])
                        <button type="button" class="sl-link sl-show-map">{{ __('Show on map') }}</button>
                    @endif
                </div>
            </li>
        @endforeach
    </ol>
    @if ($withMap)
        <div class="sl-map">
            <iframe id="sl-map-frame" title="{{ __('Map') }}" src="{{ $firstMap['map'] }}" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>
            <p class="sl-map-credit">© <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a></p>
        </div>
        @once
        @push('scripts')
        <script>
            document.addEventListener('click', function (e) {
                const btn = e.target.closest('.sl-show-map');
                if (!btn) return;
                const card = btn.closest('.sl-card');
                const frame = document.getElementById('sl-map-frame');
                if (!card || !frame) return;
                frame.src = card.dataset.map;
                document.querySelectorAll('.sl-card.is-active').forEach((c) => c.classList.remove('is-active'));
                card.classList.add('is-active');
                if (window.matchMedia('(max-width: 860px)').matches) frame.scrollIntoView({ behavior: 'smooth', block: 'center' });
            });
        </script>
        @endpush
        @endonce
    @endif
</div>
