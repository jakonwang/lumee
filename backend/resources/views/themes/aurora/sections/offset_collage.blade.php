{{--
    Offset collage: picture tiles on a grid with offset rows. staggered = every other tile drops down;
    offset_left / offset_right = one large tile beside a stacked pair. Each tile's size sets its picture's shape
    (tall 3:4, square, wide 4:3); a heading and caption sit under the picture and the whole tile links when it has a
    link. Phones: two columns, no offsets. Tiles without a picture borrow product photos, else are left out for shoppers (the whole block when
    none is left); the editor preview shows a placeholder. Shopper-facing file: English only.
--}}
@php
    $ocTiles = collect($section['blocks'] ?? [])->map(fn ($b) => [
        'id' => $b['id'], 'image' => $b['settings']['image'] ?? null, 'img' => $theme->image($b['settings']['image'] ?? null),
        'heading' => (string) ($b['settings']['heading'] ?? ''), 'caption' => (string) ($b['settings']['caption'] ?? ''),
        'link' => (string) ($b['settings']['link'] ?? ''),
        'size' => in_array($b['settings']['size'] ?? 'tall', ['tall', 'square', 'wide'], true) ? ($b['settings']['size'] ?? 'tall') : 'tall',
    ])->values();
    // Tiles without an uploaded picture borrow the store's best-selling product photos (one each, in order);
    // only what is still empty after that is left out for shoppers
    if ($ocTiles->contains(fn ($t) => ! $t['img'])) {
        $pool = app(\App\Themes\SectionData::class)->products('bestsellers', null, 8)->pluck('featured_image')->filter()->unique()->values();
        $poolAt = 0;
        $ocTiles = $ocTiles->map(function ($t) use ($pool, &$poolAt) {
            if (! $t['img'] && isset($pool[$poolAt])) {
                $t['img'] = $pool[$poolAt++];
            }

            return $t;
        });
    }
    $ocTiles = $ocTiles->filter(fn ($t) => $t['img'] || $theme->preview)->values();
    $ocLayout = in_array($s['layout'] ?? 'staggered', ['staggered', 'offset_left', 'offset_right'], true) ? ($s['layout'] ?? 'staggered') : 'staggered';
    $ocGap = in_array($s['gap'] ?? 'm', ['s', 'm', 'l'], true) ? ($s['gap'] ?? 'm') : 'm';
    $ocHead = ($s['eyebrow'] ?? '') !== '' || ($s['heading'] ?? '') !== '' || ($s['text'] ?? '') !== '';
@endphp
@if ($ocTiles->isNotEmpty())
<section class="section oc" data-section-id="{{ $section['id'] }}">
    <div class="wrap">
        @if ($ocHead)
            <div class="oc-head">
                @if (($s['eyebrow'] ?? '') !== '')<div class="eyebrow oc-eyebrow"><span{!! $theme->editable('eyebrow') !!}>{{ $s['eyebrow'] }}</span></div>@endif
                @if (($s['heading'] ?? '') !== '')<h2 class="display oc-heading"{!! $theme->editable('heading') !!}>{{ $s['heading'] }}</h2>@endif
                @if (($s['text'] ?? '') !== '')<p class="oc-text"{!! $theme->editable('text', true) !!}>{{ $s['text'] }}</p>@endif
            </div>
        @endif
        <div class="oc-grid oc-{{ $ocLayout }} gap-{{ $ocGap }} n-{{ min($ocTiles->count(), 6) }}">
            @foreach ($ocTiles as $t)
                @php($ocTag = $t['link'] !== '' ? 'a' : 'div')
                <{{ $ocTag }} class="oc-tile s-{{ $t['size'] }}" @if ($t['link'] !== '') href="{{ $t['link'] }}" @endif data-block-id="{{ $t['id'] }}">
                    <span class="oc-img">
                        @if ($t['img'])
                            <img {{ \App\Media\Img::attrs($t['img'], $loop->first && $ocLayout !== 'staggered' ? 'half' : 'card') }} alt="{{ $theme->imageAlt($t['image'], $t['heading']) }}" @if ($focal = $theme->focalStyle($t['image'])) style="{{ $focal }}" @endif loading="lazy">
                        @else
                            <img class="oc-ph" src="{{ $theme->placeholderUrl() }}" alt="">
                        @endif
                    </span>
                    @if ($t['heading'] !== '' || $t['caption'] !== '')
                        <span class="oc-copy">
                            @if ($t['heading'] !== '')<span class="oc-title"{!! $theme->editable('heading') !!}>{{ $t['heading'] }}</span>@endif
                            @if ($t['caption'] !== '')<span class="oc-caption"{!! $theme->editable('caption') !!}>{{ $t['caption'] }}</span>@endif
                        </span>
                    @endif
                </{{ $ocTag }}>
            @endforeach
        </div>
    </div>
</section>

@once
@push('head')
<style>
    .oc-head { max-width: 720px; margin: 0 auto clamp(32px, 5vw, 64px); text-align: center; }
    .oc-eyebrow { display: inline-flex; align-items: center; gap: 12px; }
    .oc-eyebrow::before, .oc-eyebrow::after { content: ''; width: 28px; height: 1px; background: var(--color-accent); }
    .oc-heading { font-family: var(--font-heading); font-weight: 400; font-size: clamp(30px, 3.6vw, 52px); line-height: 1.1; margin: 14px 0 0; color: var(--color-text); }
    .oc-text { margin: 16px auto 0; max-width: 56ch; color: var(--color-text-muted); line-height: 1.75; white-space: pre-line; }
    .oc-grid { display: grid; align-items: start; grid-template-columns: repeat(3, minmax(0, 1fr)); }
    .oc-grid.gap-s { gap: 12px; } .oc-grid.gap-m { gap: 24px; } .oc-grid.gap-l { gap: 40px; }
    .oc-grid.oc-staggered.n-2, .oc-grid.oc-staggered.n-4 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .oc-grid.oc-staggered .oc-tile:nth-child(even) { margin-top: clamp(40px, 9vw, 140px); }
    .oc-grid.oc-offset_left, .oc-grid.oc-offset_right { grid-auto-flow: row dense; }
    .oc-grid.oc-offset_left { grid-template-columns: minmax(0, 1.3fr) minmax(0, 1fr); }
    .oc-grid.oc-offset_right { grid-template-columns: minmax(0, 1fr) minmax(0, 1.3fr); }
    .oc-grid.oc-offset_left .oc-tile:first-child { grid-column: 1; grid-row: span 2; }
    .oc-grid.oc-offset_right .oc-tile:first-child { grid-column: 2; grid-row: span 2; }
    .oc-grid.oc-offset_left .oc-tile:nth-child(3) { margin-inline-start: 18%; }
    .oc-grid.oc-offset_right .oc-tile:nth-child(3) { margin-inline-end: 18%; }
    .oc-tile { display: block; color: var(--color-text); text-decoration: none; }
    a.oc-tile:hover { text-decoration: none; }
    .oc-img { display: flex; align-items: center; justify-content: center; overflow: hidden; background: var(--color-surface-muted); aspect-ratio: 3 / 4; }
    .oc-tile.s-square .oc-img { aspect-ratio: 1 / 1; }
    .oc-tile.s-wide .oc-img { aspect-ratio: 4 / 3; }
    .oc-img img { display: block; width: 100%; height: 100%; object-fit: cover; transition: transform .9s cubic-bezier(.2, .6, .2, 1); }
    .oc-img img.oc-ph { width: 36%; height: auto; opacity: .5; }
    a.oc-tile:hover .oc-img img:not(.oc-ph) { transform: scale(1.03); }
    .oc-copy { display: grid; gap: 4px; padding-top: 14px; }
    .oc-title { font-family: var(--font-heading); font-size: clamp(18px, 1.6vw, 22px); line-height: 1.25; }
    .oc-caption { font-size: 13px; line-height: 1.6; color: var(--color-text-muted); }
    @media (max-width: 760px) {
        .oc-grid, .oc-grid.oc-staggered.n-2, .oc-grid.oc-staggered.n-4, .oc-grid.oc-offset_left, .oc-grid.oc-offset_right { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .oc-grid.gap-l { gap: 24px 16px; }
        .oc-grid.oc-staggered .oc-tile:nth-child(even), .oc-grid .oc-tile:nth-child(3) { margin: 0; }
        .oc-grid.oc-offset_left .oc-tile:first-child, .oc-grid.oc-offset_right .oc-tile:first-child { grid-column: 1 / -1; grid-row: auto; }
    }
    @media (prefers-reduced-motion: reduce) { .oc-img img { transition: none; } }
</style>
@endpush
@endonce
@endif
