{{-- "As seen in": press logos (or names) with an optional quote --}}
@php
    $pressItems = [];
    foreach ($section['blocks'] ?? [] as $b) {
        $logo = $theme->image($b['settings']['logo'] ?? null);
        $name = trim((string) ($b['settings']['name'] ?? ''));
        if ($logo || $name !== '') {
            $pressItems[] = ['id' => $b['id'], 'logo_id' => $b['settings']['logo'] ?? null, 'logo' => $logo, 'name' => $name, 'link' => (string) ($b['settings']['link'] ?? '')];
        }
    }
@endphp
@if ($pressItems || $s['quote'])
<section class="section press" data-section-id="{{ $section['id'] }}">
    <div class="wrap">
        @if ($s['heading'])<div class="eyebrow press-h">{{ $s['heading'] }}</div>@endif
        @if ($s['quote'])
            <blockquote class="press-quote display">“{{ $s['quote'] }}”@if ($s['quote_source'])<cite>— {{ $s['quote_source'] }}</cite>@endif</blockquote>
        @endif
        @if ($pressItems)
            <ul class="press-list {{ ($s['grayscale'] ?? true) ? 'gray' : '' }}">
                @foreach ($pressItems as $p)
                    <li data-block-id="{{ $p['id'] }}">
                        @if ($p['link'])<a href="{{ $p['link'] }}" target="_blank" rel="noopener nofollow">@endif
                        @if ($p['logo'])
                            <img src="{{ $p['logo'] }}" alt="{{ $theme->imageAlt($p['logo_id'], $p['name']) }}" loading="lazy">
                        @else
                            <span class="press-name display">{{ $p['name'] }}</span>
                        @endif
                        @if ($p['link'])</a>@endif
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</section>
@once
@push('head')
<style>
    .press { text-align: center; }
    .press-h { margin-bottom: 20px; }
    .press-quote { margin: 0 auto 32px; max-width: 760px; font-size: clamp(22px, 3vw, 30px); line-height: 1.35; }
    .press-quote cite { display: block; margin-top: 12px; font-size: 12px; letter-spacing: .14em; text-transform: uppercase; font-style: normal; color: var(--ink-muted); }
    .press-list { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; justify-content: center; align-items: center; gap: 28px 56px; }
    .press-list img { height: 34px; width: auto; max-width: 160px; object-fit: contain; display: block; transition: filter .3s, opacity .3s; }
    .press-list.gray img { filter: grayscale(1); opacity: .65; }
    .press-list.gray li:hover img { filter: none; opacity: 1; }
    .press-name { font-size: 22px; letter-spacing: .04em; opacity: .7; }
    .press-list a { color: inherit; text-decoration: none; }
</style>
@endpush
@endonce
@endif
