{{--
    Collection tiles. Expects $collections (Collection models); optional $style (below | overlay | mosaic | rail: the
    collection list block's card style) and $ratio (theme | 1/1 | 3/4 | 4/5).
--}}
@php
    $style = in_array($style ?? 'below', ['below', 'overlay', 'mosaic', 'rail'], true) ? ($style ?? 'below') : 'below';
    $ratio = in_array($ratio ?? 'theme', ['1/1', '3/4', '4/5'], true) ? 'ratio-'.str_replace('/', '-', $ratio) : '';
@endphp
<div class="coll-grid cols-{{ min(4, max(2, $collections->count())) }} {{ $style !== 'below' ? 'st-'.$style : '' }} {{ $ratio }}">
    @foreach ($collections as $c)
        @php($img = $c->imageUrl())
        <a class="coll-tile {{ $img ? '' : 'noimg' }}" href="/collections/{{ $c->handle }}" data-reveal>
            <div class="coll-img">
                @if ($img)<img {{ \App\Media\Img::attrs($img, $style === 'mosaic' && $loop->index % 3 === 0 ? 'half' : 'card') }} alt="" loading="lazy">@else<img class="ph" src="{{ $theme->placeholderUrl() }}" alt="">@endif
            </div>
            <div class="coll-name">{{ $c->title }} <span aria-hidden="true">→</span></div>
        </a>
    @endforeach
</div>

@once
@push('head')
<style>
    .coll-grid { display: grid; gap: 20px; grid-template-columns: repeat(4, 1fr); }
    .coll-grid.cols-2 { grid-template-columns: repeat(2, 1fr); }
    .coll-grid.cols-3 { grid-template-columns: repeat(3, 1fr); }
    .coll-img { aspect-ratio: 1; border-radius: var(--radius-card); overflow: hidden; background: var(--surface-muted); display: flex; align-items: center; justify-content: center; }
    .coll-img img { width: 100%; height: 100%; object-fit: cover; transition: transform .6s ease; }
    .coll-img img.ph { width: 35%; height: auto; opacity: .45; }
    .coll-tile:hover .coll-img img { transform: scale(1.04); }
    .coll-name { font-family: var(--font-display); font-size: 22px; margin-top: 12px; }
    .coll-name span { color: var(--rose-gold-500); transition: margin .2s; }
    .coll-tile:hover .coll-name span { margin-inline-start: 6px; }
    @media (max-width: 760px) { .coll-grid, .coll-grid.cols-3, .coll-grid.cols-4 { grid-template-columns: repeat(2, 1fr); gap: 14px; } .coll-name { font-size: 18px; } }

    /* Picture ratio (collection list block) */
    .coll-grid.ratio-1-1 .coll-img { aspect-ratio: 1; }
    .coll-grid.ratio-3-4 .coll-img { aspect-ratio: 3 / 4; }
    .coll-grid.ratio-4-5 .coll-img { aspect-ratio: 4 / 5; }

    /* Name on the picture (overlay and mosaic): white over a soft shade; tiles without a picture keep dark text */
    .coll-grid.st-overlay .coll-tile, .coll-grid.st-mosaic .coll-tile { position: relative; display: block; border-radius: var(--radius-card); overflow: hidden; }
    .coll-grid.st-overlay .coll-img, .coll-grid.st-mosaic .coll-img { position: relative; }
    .coll-grid.st-overlay .coll-img::after, .coll-grid.st-mosaic .coll-img::after { content: ''; position: absolute; inset: 0; background: linear-gradient(to top, rgba(0,0,0,.45), rgba(0,0,0,0) 55%); pointer-events: none; }
    .coll-grid.st-overlay .coll-name, .coll-grid.st-mosaic .coll-name { position: absolute; inset-inline: 0; bottom: 0; margin: 0; padding: 20px 22px; color: #fff; }
    .coll-grid.st-overlay .coll-name span, .coll-grid.st-mosaic .coll-name span { color: inherit; }
    .coll-grid .coll-tile.noimg .coll-img::after { display: none; }
    .coll-grid .coll-tile.noimg .coll-name { color: var(--ink); }

    /* Mosaic: every third tile is large (two rows); leftovers fill the row */
    .coll-grid.st-mosaic { grid-template-columns: repeat(3, 1fr); grid-auto-rows: clamp(180px, 21vw, 290px); grid-auto-flow: dense; }
    .coll-grid.st-mosaic .coll-tile, .coll-grid.st-mosaic .coll-img { height: 100%; aspect-ratio: auto; }
    .coll-grid.st-mosaic .coll-tile:nth-child(3n+1) { grid-column: span 2; grid-row: span 2; }
    .coll-grid.st-mosaic .coll-tile:nth-child(3n+1):last-child { grid-column: 1 / -1; grid-row: span 1; }
    .coll-grid.st-mosaic .coll-tile:nth-child(3n+1):nth-last-child(2) { grid-row: span 1; }
    .coll-grid.st-mosaic .coll-tile:nth-child(3n+1) .coll-name { font-size: clamp(24px, 2.6vw, 34px); }

    /* Rail: one row that scrolls sideways; phones see part of the next tile */
    .coll-grid.st-rail { grid-template-columns: none; grid-auto-flow: column; grid-auto-columns: calc((100% - 3 * 20px) / 3.5); overflow-x: auto; scroll-snap-type: x mandatory; scrollbar-width: none; overscroll-behavior-x: contain; }
    .coll-grid.st-rail::-webkit-scrollbar { display: none; }
    .coll-grid.st-rail .coll-tile { scroll-snap-align: start; }
    @media (max-width: 760px) {
        .coll-grid.st-mosaic { grid-template-columns: repeat(2, 1fr); grid-auto-rows: 190px; }
        .coll-grid.st-mosaic .coll-tile:nth-child(3n+1) { grid-row: span 1; }
        .coll-grid.st-rail, .coll-grid.st-rail.cols-3, .coll-grid.st-rail.cols-4 { grid-template-columns: none; grid-auto-columns: 70%; }
    }
</style>
@endpush
@endonce
