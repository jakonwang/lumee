{{--
    Image band: a full-bleed horizontal strip of pictures (scroll snap), wider than the page column. Narrow tiles are
    3:4 pictures, wide tiles 4:3; the height setting caps how tall they get. Optional captions under the pictures and
    Previous / Next buttons that move one tile and hide at either end. The track is a keyboard-focusable region.
    Tiles without a picture borrow product photos, else are left out for shoppers (the whole block when none is left); the editor preview shows
    a placeholder. Shopper-facing file: English only.
--}}
@php
    $ibTiles = collect($section['blocks'] ?? [])->map(fn ($b) => [
        'id' => $b['id'], 'image' => $b['settings']['image'] ?? null, 'img' => $theme->image($b['settings']['image'] ?? null),
        'caption' => (string) ($b['settings']['caption'] ?? ''), 'link' => (string) ($b['settings']['link'] ?? ''),
    ])->values();
    // Tiles without an uploaded picture borrow the store's best-selling product photos (one each, in order);
    // only what is still empty after that is left out for shoppers
    if ($ibTiles->contains(fn ($t) => ! $t['img'])) {
        $pool = app(\App\Themes\SectionData::class)->products('bestsellers', null, 8)->pluck('featured_image')->filter()->unique()->values();
        $poolAt = 0;
        $ibTiles = $ibTiles->map(function ($t) use ($pool, &$poolAt) {
            if (! $t['img'] && isset($pool[$poolAt])) {
                $t['img'] = $pool[$poolAt++];
            }

            return $t;
        });
    }
    $ibTiles = $ibTiles->filter(fn ($t) => $t['img'] || $theme->preview)->values();
    $ibWidth = ($s['tile_width'] ?? 'narrow') === 'wide' ? 'wide' : 'narrow';
    $ibHeight = in_array($s['image_height'] ?? 'l', ['m', 'l', 'xl'], true) ? ($s['image_height'] ?? 'l') : 'l';
    $ibCaptions = (bool) ($s['show_captions'] ?? true);
    $ibArrows = (bool) ($s['show_arrows'] ?? true) && $ibTiles->count() > 1;
    $ibHeading = (string) ($s['heading'] ?? '');
    $ibHeadId = 'ib-h-'.preg_replace('/[^a-z0-9_-]/i', '', (string) $section['id']);
@endphp
@if ($ibTiles->isNotEmpty())
<section class="section ib tw-{{ $ibWidth }} ih-{{ $ibHeight }}" data-section-id="{{ $section['id'] }}">
    @if (($s['eyebrow'] ?? '') !== '' || $ibHeading !== '' || $ibArrows)
        <div class="wrap ib-head">
            <div class="ib-titles">
                @if (($s['eyebrow'] ?? '') !== '')<div class="eyebrow ib-eyebrow"><span{!! $theme->editable('eyebrow') !!}>{{ $s['eyebrow'] }}</span></div>@endif
                @if ($ibHeading !== '')<h2 class="display ib-heading" id="{{ $ibHeadId }}"{!! $theme->editable('heading') !!}>{{ $ibHeading }}</h2>@endif
            </div>
            @if ($ibArrows)
                <div class="ib-arrows">
                    <button type="button" class="ib-arrow ib-prev" aria-label="{{ __('Scroll left') }}" hidden><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.4" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg></button>
                    <button type="button" class="ib-arrow ib-next" aria-label="{{ __('Scroll right') }}"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.4" aria-hidden="true"><path d="M9 5l7 7-7 7"/></svg></button>
                </div>
            @endif
        </div>
    @endif
    <div class="ib-track" tabindex="0" @if ($ibHeading !== '') role="region" aria-labelledby="{{ $ibHeadId }}" @endif>
        @foreach ($ibTiles as $t)
            @php($ibTag = $t['link'] !== '' ? 'a' : 'div')
            <figure class="ib-tile" data-block-id="{{ $t['id'] }}">
                <{{ $ibTag }} class="ib-media" @if ($t['link'] !== '') href="{{ $t['link'] }}" @endif>
                    @if ($t['img'])
                        <img {{ \App\Media\Img::attrs($t['img'], $ibWidth === 'wide' ? 'half' : 'card') }} alt="{{ $theme->imageAlt($t['image'], $t['caption']) }}" @if ($focal = $theme->focalStyle($t['image'])) style="{{ $focal }}" @endif loading="lazy" draggable="false">
                    @else
                        <img class="ib-ph" src="{{ $theme->placeholderUrl() }}" alt="">
                    @endif
                </{{ $ibTag }}>
                @if ($ibCaptions && $t['caption'] !== '')<figcaption class="ib-cap"{!! $theme->editable('caption') !!}>{{ $t['caption'] }}</figcaption>@endif
            </figure>
        @endforeach
    </div>
</section>

@once
@push('head')
<style>
    .ib { --ib-pad: clamp(16px, 3vw, 40px); --ib-h: 560px; overflow: hidden; }
    .ib.ih-m { --ib-h: 420px; } .ib.ih-xl { --ib-h: 720px; }
    .ib-head { display: flex; align-items: flex-end; justify-content: space-between; gap: 24px; margin-bottom: clamp(24px, 3vw, 40px); }
    .ib-eyebrow { display: flex; align-items: center; gap: 12px; }
    .ib-eyebrow::before { content: ''; width: 28px; height: 1px; background: var(--color-accent); }
    .ib-heading { font-family: var(--font-heading); font-weight: 400; font-size: clamp(28px, 3.2vw, 46px); line-height: 1.1; margin: 10px 0 0; color: var(--color-text); }
    .ib-arrows { display: flex; gap: 8px; margin-inline-start: auto; }
    .ib-arrow { width: 44px; height: 44px; display: inline-flex; align-items: center; justify-content: center; border: 1px solid var(--color-border); border-radius: 50%; background: var(--color-surface, var(--color-bg)); color: var(--color-text); cursor: pointer; transition: border-color .2s, opacity .2s; }
    .ib-arrow:hover, .ib-arrow:focus-visible { border-color: var(--color-text); }
    .ib-arrow[hidden] { display: inline-flex; visibility: hidden; opacity: 0; }
    [dir="rtl"] .ib-arrow svg { transform: scaleX(-1); }
    .ib-track { display: flex; gap: clamp(12px, 1.6vw, 24px); overflow-x: auto; overscroll-behavior-x: contain; scroll-snap-type: x mandatory; scroll-padding-inline: var(--ib-pad); padding-inline: var(--ib-pad); scrollbar-width: none; outline: none; }
    .ib-track::-webkit-scrollbar { display: none; }
    .ib-track:focus-visible { outline: 2px solid var(--color-primary); outline-offset: 4px; }
    .ib-tile { flex: 0 0 min(28vw, calc(var(--ib-h) * .75)); margin: 0; scroll-snap-align: start; }
    .ib.tw-wide .ib-tile { flex-basis: min(44vw, calc(var(--ib-h) * 4 / 3)); }
    .ib-media { display: flex; align-items: center; justify-content: center; overflow: hidden; aspect-ratio: 3 / 4; max-height: var(--ib-h); background: var(--color-surface-muted); color: inherit; }
    .ib.tw-wide .ib-media { aspect-ratio: 4 / 3; }
    .ib-media img { display: block; width: 100%; height: 100%; object-fit: cover; transition: transform .9s cubic-bezier(.2, .6, .2, 1); }
    .ib-media img.ib-ph { width: 32%; height: auto; opacity: .5; }
    a.ib-media:hover img:not(.ib-ph) { transform: scale(1.03); }
    .ib-cap { margin-top: 12px; font-size: 13px; line-height: 1.5; color: var(--color-text-muted); }
    @media (max-width: 760px) {
        .ib-tile { flex-basis: 70vw; }
        .ib.tw-wide .ib-tile { flex-basis: 85vw; }
        .ib-arrows { display: none; }
    }
    @media (prefers-reduced-motion: reduce) { .ib-media img, .ib-arrow { transition: none; } }
</style>
@endpush
@push('scripts')
<script>
lumeeSection('.ib', function (box) {
    var track = box.querySelector('.ib-track'), prev = box.querySelector('.ib-prev'), next = box.querySelector('.ib-next');
    if (!track) return;
    var calm = matchMedia('(prefers-reduced-motion: reduce)').matches;
    var rtl = getComputedStyle(track).direction === 'rtl';
    function step() { var t = track.querySelector('.ib-tile'); if (!t) return track.clientWidth * .8; var g = parseFloat(getComputedStyle(track).columnGap) || 0; return t.getBoundingClientRect().width + g; }
    // Hide the button at the end it can't go further (scrollLeft is 0 → negative right to left)
    function update() {
        if (!prev || !next) return;
        var max = track.scrollWidth - track.clientWidth, x = Math.abs(track.scrollLeft);
        var atStart = x <= 2, atEnd = x >= max - 2;
        prev.hidden = max <= 2 || (rtl ? atEnd : atStart);
        next.hidden = max <= 2 || (rtl ? atStart : atEnd);
    }
    function move(dir) { track.scrollBy({ left: dir * step(), behavior: calm ? 'auto' : 'smooth' }); }
    var onPrev = function () { move(-1); }, onNext = function () { move(1); };
    if (prev) prev.addEventListener('click', onPrev);
    if (next) next.addEventListener('click', onNext);
    track.addEventListener('scroll', update, { passive: true });
    var ro = window.ResizeObserver ? new ResizeObserver(update) : null;
    if (ro) ro.observe(track); else window.addEventListener('resize', update);
    update();
    // Editor: picking a picture scrolls it to the start of the strip
    box.lumeeSelect = function (tile) {
        var pad = parseFloat(getComputedStyle(track).scrollPaddingInlineStart) || 0;
        var d = rtl ? tile.getBoundingClientRect().right - track.getBoundingClientRect().right + pad : tile.getBoundingClientRect().left - track.getBoundingClientRect().left - pad;
        track.scrollBy({ left: d, behavior: 'auto' });
    };
    return function () {
        if (prev) prev.removeEventListener('click', onPrev);
        if (next) next.removeEventListener('click', onNext);
        track.removeEventListener('scroll', update);
        if (ro) ro.disconnect(); else window.removeEventListener('resize', update);
        box.lumeeSelect = null;
    };
}, { select: function (box, tile) { if (box.lumeeSelect) box.lumeeSelect(tile); } });
</script>
@endpush
@endonce
@endif
