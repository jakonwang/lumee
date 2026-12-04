{{--
    Gift guide: up to four ways in (by budget, recipient, occasion). Tiles without their own picture use the store's best
    sellers; with no product photos either, shoppers get a text tile and only the editor preview shows the empty frame.
--}}
@php
    $tiles = collect($section['blocks'] ?? [])->map(fn ($b) => [
        'id' => $b['id'], 'image' => $b['settings']['image'] ?? null, 'img' => $theme->image($b['settings']['image'] ?? null),
        'label' => (string) ($b['settings']['label'] ?? ''), 'sub' => (string) ($b['settings']['sub'] ?? ''), 'link' => ($b['settings']['link'] ?? '') ?: '/collections/all',
    ])->filter(fn ($t) => $t['label'] !== '')->values();
    $pills = ($s['style'] ?? 'tiles') === 'pills';
    if (! $pills && $tiles->contains(fn ($t) => ! $t['img'])) {
        $pool = app(\App\Themes\SectionData::class)->products('bestsellers', null, 8)->pluck('featured_image')->filter()->unique()->values();
        $tiles = $tiles->map(fn ($t, $i) => [...$t, 'img' => $t['img'] ?: $pool->get($i)]);
    }
@endphp
@if ($tiles->isNotEmpty())
<section class="section gift-guide" data-section-id="{{ $section['id'] }}">
    <div class="wrap">
        @if ($s['eyebrow'] || $s['heading'])
            <div class="section-head" data-reveal>
                @if ($s['eyebrow'])<div class="eyebrow"{!! $theme->editable('eyebrow') !!}>{{ $s['eyebrow'] }}</div>@endif
                @if ($s['heading'])<h2 class="display"{!! $theme->editable('heading') !!}>{{ $s['heading'] }}</h2>@endif
            </div>
        @endif
        @if ($pills)
            <div class="gg-pills" data-reveal>
                @foreach ($tiles as $t)
                    <a class="gg-pill" href="{{ $t['link'] }}" data-block-id="{{ $t['id'] }}">
                        <span class="gg-label"{!! $theme->editable('label') !!}>{{ $t['label'] }}</span>
                        @if ($t['sub'])<span class="gg-sub"{!! $theme->editable('sub') !!}>{{ $t['sub'] }}</span>@endif
                    </a>
                @endforeach
            </div>
        @else
            <div class="gg-tiles n-{{ $tiles->count() }}">
                @foreach ($tiles as $t)
                    <a class="gg-tile {{ $t['img'] || $theme->preview ? '' : 'noimg' }}" href="{{ $t['link'] }}" data-block-id="{{ $t['id'] }}" data-reveal>
                        @if ($t['img'])
                            <div class="gg-img"><img {{ \App\Media\Img::attrs($t['img'], 'card') }} alt="{{ $theme->imageAlt($t['image']) }}" @if ($focal = $theme->focalStyle($t['image'])) style="{{ $focal }}" @endif loading="lazy"></div>
                        @elseif ($theme->preview)
                            <div class="gg-img gg-ph"><img src="{{ $theme->placeholderUrl() }}" alt=""></div>
                        @endif
                        <div class="gg-text">
                            <span class="gg-label">{{ $t['label'] }} <span class="gg-arrow" aria-hidden="true">→</span></span>
                            @if ($t['sub'])<span class="gg-sub"{!! $theme->editable('sub') !!}>{{ $t['sub'] }}</span>@endif
                        </div>
                    </a>
                @endforeach
            </div>
        @endif
    </div>
</section>
@endif

@once
@push('head')
<style>
    .gg-tiles { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 20px; }
    .gg-tiles.n-3 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
    .gg-tiles.n-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .gg-tiles.n-1 { grid-template-columns: minmax(0, 520px); justify-content: center; }
    .gg-tile { display: flex; flex-direction: column; }
    .gg-img { aspect-ratio: 4 / 5; border-radius: var(--radius-card); overflow: hidden; background: var(--surface-muted); }
    .gg-img img { width: 100%; height: 100%; object-fit: cover; display: block; transition: transform .9s cubic-bezier(.2,.6,.2,1); }
    .gg-tile:hover .gg-img img { transform: scale(1.04); }
    .gg-ph { display: flex; align-items: center; justify-content: center; }
    .gg-ph img { width: 34%; height: auto; opacity: .4; }
    .gg-text { display: grid; gap: 4px; padding-top: 16px; text-align: center; }
    .gg-label { font-family: var(--font-display); font-size: 21px; line-height: 1.25; color: var(--ink); }
    .gg-arrow { color: var(--rose-gold-500); transition: margin .2s; }
    .gg-tile:hover .gg-arrow { margin-inline-start: 6px; }
    .gg-sub { font-size: 12px; letter-spacing: .14em; text-transform: uppercase; color: var(--ink-muted); }
    /* No picture at all: a quiet text tile instead of an empty frame */
    .gg-tile.noimg { justify-content: center; min-height: 180px; border: 1px solid var(--border); border-radius: var(--radius-card); background: var(--surface-muted); transition: border-color .2s; }
    .gg-tile.noimg:hover { border-color: var(--ink); }
    .gg-tile.noimg .gg-text { padding: 28px 20px; }

    .gg-pills { display: flex; flex-wrap: wrap; justify-content: center; gap: 12px; }
    .gg-pill { display: inline-flex; flex-direction: column; align-items: center; gap: 2px; padding: 14px 28px; border: 1px solid var(--border); border-radius: var(--radius-pill, 999px); background: var(--surface); transition: border-color .2s, background-color .2s; }
    .gg-pill:hover { border-color: var(--ink); }
    .gg-pill .gg-label { font-size: 17px; }
    .gg-pill .gg-sub { font-size: 10.5px; }
    @media (max-width: 860px) {
        .gg-tiles, .gg-tiles.n-3 { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
        .gg-tiles.n-3 .gg-tile:first-child { grid-column: 1 / -1; }
        .gg-tiles.n-3 .gg-tile:first-child .gg-img { aspect-ratio: 16 / 10; }
        .gg-label { font-size: 18px; }
        .gg-pills { justify-content: flex-start; flex-wrap: nowrap; overflow-x: auto; scrollbar-width: none; padding-bottom: 4px; }
        .gg-pill { flex: none; }
    }
</style>
@endpush
@endonce
