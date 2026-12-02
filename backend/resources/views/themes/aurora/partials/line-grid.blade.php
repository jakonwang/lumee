{{-- Product line / brand tiles. Expects $lines (App\Models\ProductLine with products_count); optional $style (cards|logos), $columns, $showTagline, $showCount. --}}
@php
    $style ??= 'cards';
    $columns = max(2, min(4, (int) ($columns ?? 3)));
    $showTagline ??= true;
    $showCount ??= true;
@endphp
@if ($style === 'logos')
    <div class="line-logos">
        @foreach ($lines as $l)
            <a class="line-logo-tile" href="{{ $l->url() }}" title="{{ $l->title }}">
                @if ($l->logoUrl())<img src="{{ $l->logoUrl() }}" alt="{{ $l->title }}" loading="lazy">@else<span class="display">{{ $l->title }}</span>@endif
            </a>
        @endforeach
    </div>
@else
    <div class="line-cards cols-{{ min($columns, max(2, $lines->count())) }}">
        @foreach ($lines as $l)
            @php($img = $l->heroUrl())
            <a class="line-card" href="{{ $l->url() }}" @if ($l->accent) style="--line-accent: {{ $l->accent }}" @endif>
                <div class="line-card-img">
                    @if ($img)<img {{ \App\Media\Img::attrs($img, 'card') }} alt="" loading="lazy">@else<img class="ph" src="{{ $theme->placeholderUrl() }}" alt="">@endif
                    @if ($l->logoUrl())<img class="line-card-logo" src="{{ $l->logoUrl() }}" alt="" loading="lazy">@endif
                </div>
                <div class="line-card-body">
                    <div class="line-card-name">{{ $l->title }} <span aria-hidden="true">→</span></div>
                    @if ($showTagline && $l->tagline)<p>{{ $l->tagline }}</p>@endif
                    @if ($showCount && isset($l->products_count))<small>{{ trans_choice(':count product|:count products', $l->products_count) }}</small>@endif
                </div>
            </a>
        @endforeach
    </div>
@endif

@once
@push('head')
<style>
    .line-cards { display: grid; gap: 24px; grid-template-columns: repeat(3, minmax(0, 1fr)); }
    .line-cards.cols-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .line-cards.cols-4 { grid-template-columns: repeat(4, minmax(0, 1fr)); }
    .line-card { display: block; text-decoration: none; color: inherit; }
    .line-card-img { position: relative; aspect-ratio: 4 / 5; border-radius: var(--radius-card); overflow: hidden; background: var(--surface-muted); display: flex; align-items: center; justify-content: center; }
    .line-card-img > img:first-child { width: 100%; height: 100%; object-fit: cover; transition: transform .7s ease; }
    .line-card-img > img.ph { width: 35%; height: auto; opacity: .45; }
    .line-card:hover .line-card-img > img:first-child { transform: scale(1.04); }
    .line-card-logo { position: absolute; left: 16px; bottom: 16px; max-height: 44px; max-width: 55%; object-fit: contain; padding: 8px 12px; background: rgba(255,255,255,.92); border-radius: 8px; }
    .line-card-body { padding-top: 14px; display: grid; gap: 4px; }
    .line-card-name { font-family: var(--font-display); font-size: 22px; }
    .line-card-name span { color: var(--line-accent, var(--rose-gold-500)); transition: margin .2s; }
    .line-card:hover .line-card-name span { margin-inline-start: 6px; }
    .line-card-body p { margin: 0; color: var(--ink-muted); font-size: 14px; line-height: 1.55; }
    .line-card-body small { color: var(--ink-muted); font-size: 12px; letter-spacing: .04em; }
    .line-logos { display: grid; grid-template-columns: repeat(auto-fill, minmax(160px, 1fr)); gap: 1px; background: var(--border); border: 1px solid var(--border); border-radius: var(--radius-card); overflow: hidden; }
    .line-logo-tile { display: flex; align-items: center; justify-content: center; min-height: 120px; padding: 24px; background: var(--surface); text-decoration: none; color: inherit; transition: background .2s; }
    .line-logo-tile:hover { background: var(--surface-muted); }
    .line-logo-tile img { max-height: 56px; max-width: 100%; object-fit: contain; filter: grayscale(1); opacity: .8; transition: filter .3s, opacity .3s; }
    .line-logo-tile:hover img { filter: none; opacity: 1; }
    .line-logo-tile .display { font-size: 20px; text-align: center; }
    @media (max-width: 760px) { .line-cards, .line-cards.cols-3, .line-cards.cols-4 { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; } .line-card-name { font-size: 18px; } .line-card-body p { display: none; } }
</style>
@endpush
@endonce
