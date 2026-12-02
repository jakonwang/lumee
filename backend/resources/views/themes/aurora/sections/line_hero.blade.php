{{-- Product line page › hero (image, logo, tagline), story, highlights and series chips. Expects $line and $series. --}}
@php
    $heroImg = $line->heroUrl();
    $logoImg = $line->logoUrl();
    $highlights = ($s['show_highlights'] ?? true) ? $line->localizedHighlights() : [];
    $seriesList = ($s['show_series'] ?? true) ? ($series ?? collect()) : collect();
    $kindLabel = ['brand' => __('Brand'), 'series' => __('Series')][$line->kind] ?? __('Product line');
@endphp
<section class="line-hero h-{{ $s['height'] ?? 'medium' }} {{ $heroImg ? 'has-img' : '' }}" data-section-id="{{ $section['id'] }}" style="--line-overlay: {{ ((int) ($s['overlay'] ?? 35)) / 100 }}">
    @if ($heroImg)<img class="line-hero-bg" {{ \App\Media\Img::attrs($heroImg, 'hero') }} alt="" fetchpriority="high">@endif
    <div class="wrap line-hero-in">
        @if ($line->parent?->published)
            <a class="line-crumb" href="{{ $line->parent->url() }}">{{ $line->parent->title }}</a>
        @endif
        @if ($logoImg)
            <img class="line-logo" src="{{ $logoImg }}" alt="{{ $line->title }}">
            <h1 class="display line-title sr-title">{{ $line->title }}</h1>
        @else
            <div class="eyebrow">{{ $kindLabel }}</div>
            <h1 class="display line-title">{{ $line->title }}</h1>
        @endif
        @if ($line->tagline)<p class="line-tagline">{{ $line->tagline }}</p>@endif
    </div>
</section>

@if ($seriesList->isNotEmpty())
    <nav class="wrap line-series" aria-label="{{ __('Series') }}">
        <a href="{{ $line->url() }}" class="line-chip is-current">{{ __('All') }} <em>{{ $products->total() }}</em></a>
        @foreach ($seriesList as $child)
            <a href="{{ $child->url() }}" class="line-chip">{{ $child->title }} <em>{{ $child->products_count }}</em></a>
        @endforeach
    </nav>
@endif

@if ((($s['show_story'] ?? true) && $line->story) || $highlights)
    <section class="wrap line-story {{ $highlights ? 'with-hl' : '' }}">
        @if (($s['show_story'] ?? true) && $line->story)
            <div class="line-story-text">
                <div class="eyebrow">{{ __('Our story') }}</div>
                <p>{{ $line->story }}</p>
            </div>
        @endif
        @if ($highlights)
            <ul class="line-hl cols-{{ count($highlights) }}">
                @foreach ($highlights as $h)
                    <li>
                        <span class="line-hl-n">{{ str_pad((string) $loop->iteration, 2, '0', STR_PAD_LEFT) }}</span>
                        <strong>{{ $h['title'] }}</strong>
                        @if ($h['text'])<span>{{ $h['text'] }}</span>@endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
@endif

@once
@push('head')
<style>
    .line-hero { position: relative; display: flex; align-items: center; text-align: center; overflow: hidden; padding: 64px 0 40px; }
    .line-hero.has-img { color: #fff; margin-bottom: 8px; }
    .line-hero.h-small.has-img { min-height: 280px; }
    .line-hero.h-medium.has-img { min-height: 420px; }
    .line-hero.h-large.has-img { min-height: 580px; }
    .line-hero-bg { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
    .line-hero.has-img::after { content: ''; position: absolute; inset: 0; background: linear-gradient(180deg, rgba(0,0,0,calc(var(--line-overlay) * .6)), rgba(0,0,0,var(--line-overlay))); }
    .line-hero-in { position: relative; z-index: 1; width: 100%; display: flex; flex-direction: column; align-items: center; gap: 12px; }
    .line-hero .eyebrow { color: var(--line-accent, var(--rose-gold-500)); }
    .line-hero.has-img .eyebrow, .line-hero.has-img .line-crumb { color: rgba(255,255,255,.85); }
    .line-crumb { font-size: 12px; letter-spacing: var(--tracking-wide); text-transform: uppercase; color: var(--ink-muted); text-decoration: none; }
    .line-crumb::after { content: ' /'; opacity: .5; }
    .line-title { font-size: clamp(36px, 6vw, 64px); margin: 0; line-height: 1.05; }
    .line-logo { max-height: 96px; max-width: min(320px, 70vw); object-fit: contain; }
    .line-hero.has-img .line-logo { filter: drop-shadow(0 2px 12px rgba(0,0,0,.25)); }
    .sr-title { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
    .line-tagline { max-width: 620px; margin: 0; font-size: 17px; line-height: 1.6; color: var(--ink-muted); }
    .line-hero.has-img .line-tagline { color: rgba(255,255,255,.9); }
    .line-series { display: flex; gap: 8px; flex-wrap: wrap; justify-content: center; padding-block: 20px 8px; }
    .line-chip { display: inline-flex; gap: 8px; align-items: center; padding: 8px 16px; border: 1px solid var(--border); border-radius: 999px; font-size: 14px; text-decoration: none; transition: border-color .2s, background .2s; }
    .line-chip em { font-style: normal; font-size: 12px; color: var(--ink-muted); }
    .line-chip:hover { border-color: var(--line-accent, var(--rose-gold-500)); }
    .line-chip.is-current { background: var(--line-accent, var(--rose-gold-500)); border-color: var(--line-accent, var(--rose-gold-500)); color: var(--on-primary, #fff); }
    .line-chip.is-current em { color: inherit; opacity: .8; }
    .line-story { display: grid; gap: 40px; padding-block: 48px; border-bottom: 1px solid var(--border); margin-bottom: 40px; }
    .line-story.with-hl { grid-template-columns: minmax(0, 1fr) minmax(0, 1.3fr); align-items: start; }
    .line-story-text p { font-family: var(--font-display); font-size: clamp(18px, 2.2vw, 22px); line-height: 1.6; margin: 12px 0 0; white-space: pre-line; }
    .line-hl { list-style: none; margin: 0; padding: 0; display: grid; gap: 28px 32px; grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .line-hl.cols-1 { grid-template-columns: 1fr; }
    .line-hl li { display: grid; gap: 6px; padding-top: 16px; border-top: 1px solid var(--border); }
    .line-hl-n { font-size: 12px; letter-spacing: var(--tracking-wide); color: var(--line-accent, var(--rose-gold-500)); }
    .line-hl strong { font-size: 16px; }
    .line-hl span:not(.line-hl-n) { color: var(--ink-muted); font-size: 14px; line-height: 1.6; }
    @media (max-width: 760px) {
        .line-hero { padding: 48px 0 28px; }
        .line-story, .line-story.with-hl { grid-template-columns: 1fr; gap: 28px; padding-block: 32px; }
        .line-hl { grid-template-columns: 1fr; gap: 18px; }
        .line-series { justify-content: flex-start; flex-wrap: nowrap; overflow-x: auto; }
        .line-chip { flex: none; }
    }
</style>
@endpush
@endonce
