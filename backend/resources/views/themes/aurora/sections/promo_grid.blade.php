{{--
    Promo grid: two or three large picture tiles (one large + two stacked, three equal, two equal), each with its own
    phone picture, copy and button. Tiles without a picture use the store's best sellers; with no product photos
    either, the tile becomes a tinted panel with the copy (never an empty frame).
--}}
@php
    $layout = $s['layout'] ?? '1_large_2_stacked';
    $cells = collect($section['blocks'] ?? [])->when($layout === '2_equal', fn ($c) => $c->take(2))->map(fn ($b) => [
        'id' => $b['id'], 'image' => $b['settings']['image'] ?? null,
        'img' => $theme->image($b['settings']['image'] ?? null), 'mobile' => $theme->image($b['settings']['mobile_image'] ?? null),
        'eyebrow' => (string) ($b['settings']['eyebrow'] ?? ''), 'heading' => (string) ($b['settings']['heading'] ?? ''), 'button' => (string) ($b['settings']['button'] ?? ''),
        'link' => (string) ($b['settings']['link'] ?? ''), 'pos' => ($b['settings']['position'] ?? '') ?: 'bottom_left',
    ])->filter(fn ($c) => $c['heading'] !== '' || $c['img'])->values();
    if ($cells->contains(fn ($c) => ! $c['img'])) {
        $pool = app(\App\Themes\SectionData::class)->products('bestsellers', null, 8)->pluck('featured_image')->filter()->unique()->values();
        $cells = $cells->map(fn ($c, $i) => [...$c, 'img' => $c['img'] ?: $pool->get($i)]);
    }
@endphp
@if ($cells->isNotEmpty())
<section class="section promo-grid" data-section-id="{{ $section['id'] }}">
    <div class="wrap">
        <div class="pg-grid pg-{{ $layout }} n-{{ $cells->count() }}">
            @foreach ($cells as $i => $c)
                @php($tag = $c['link'] ? 'a' : 'div')
                <{{ $tag }} class="pg-cell pos-{{ $c['pos'] }} {{ $c['img'] ? 'has-img' : 'noimg' }}" @if ($c['link']) href="{{ $c['link'] }}" @endif data-block-id="{{ $c['id'] }}" data-reveal>
                    @if ($c['img'])
                        <picture>
                            @if ($c['mobile'])<source media="(max-width: 720px)" srcset="{{ \App\Media\Img::url($c['mobile'], 960) }}">@endif
                            <img {{ \App\Media\Img::attrs($c['img'], $i === 0 && $layout === '1_large_2_stacked' ? 'half' : 'card') }} alt="{{ $theme->imageAlt($c['image']) }}" @if ($focal = $theme->focalStyle($c['image'])) style="{{ $focal }}" @endif loading="lazy">
                        </picture>
                    @endif
                    <div class="pg-copy">
                        @if ($c['eyebrow'])<div class="eyebrow">{{ $c['eyebrow'] }}</div>@endif
                        @if ($c['heading'])<h3 class="display">{{ $c['heading'] }}</h3>@endif
                        @if ($c['button'] && $c['link'])<span class="btn">{{ $c['button'] }}</span>@endif
                    </div>
                </{{ $tag }}>
            @endforeach
        </div>
    </div>
</section>
@endif

@once
@push('head')
<style>
    .pg-grid { display: grid; gap: 16px; grid-template-columns: repeat(3, minmax(0, 1fr)); grid-auto-rows: clamp(320px, 34vw, 520px); }
    .pg-grid.pg-2_equal, .pg-grid.n-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); grid-auto-rows: clamp(340px, 40vw, 580px); }
    .pg-grid.n-1 { grid-template-columns: 1fr; grid-auto-rows: clamp(320px, 42vw, 560px); }
    .pg-grid.pg-1_large_2_stacked.n-3 { grid-template-columns: minmax(0, 1.45fr) minmax(0, 1fr); grid-auto-rows: clamp(220px, 24vw, 340px); }
    .pg-grid.pg-1_large_2_stacked.n-3 .pg-cell:first-child { grid-row: span 2; }
    .pg-cell { position: relative; display: flex; overflow: hidden; border-radius: var(--radius-card); background: var(--surface-muted); color: var(--ink); isolation: isolate; }
    .pg-cell picture, .pg-cell picture img { position: absolute; inset: 0; width: 100%; height: 100%; }
    .pg-cell picture img { object-fit: cover; transition: transform .9s cubic-bezier(.2,.6,.2,1); }
    a.pg-cell:hover picture img { transform: scale(1.03); }
    .pg-cell.has-img { color: #fff; }
    .pg-cell.has-img::after { content: ''; position: absolute; inset: 0; z-index: 0; background: linear-gradient(to top, rgba(0,0,0,.42), rgba(0,0,0,0) 60%); pointer-events: none; }
    .pg-cell.has-img.pos-top_left::after { background: linear-gradient(to bottom, rgba(0,0,0,.38), rgba(0,0,0,0) 60%); }
    .pg-cell.has-img.pos-center::after { background: rgba(0,0,0,.22); }
    .pg-copy { position: relative; z-index: 1; display: flex; flex-direction: column; align-items: flex-start; gap: 6px; padding: clamp(22px, 3vw, 40px); width: 100%; }
    .pg-cell.pos-bottom_left .pg-copy, .pg-cell.pos-bottom_center .pg-copy { margin-top: auto; }
    .pg-cell.pos-center .pg-copy { margin-block: auto; align-items: center; text-align: center; }
    .pg-cell.pos-bottom_center .pg-copy { align-items: center; text-align: center; }
    .pg-cell.has-img .eyebrow { color: rgba(255, 255, 255, .88); }
    .pg-copy h3 { font-size: clamp(24px, 2.6vw, 36px); line-height: 1.15; margin: 0 0 10px; font-weight: 400; }
    .pg-grid.pg-1_large_2_stacked .pg-cell:first-child h3 { font-size: clamp(30px, 3.6vw, 48px); }
    .pg-cell.has-img .btn { background: #fff; color: #111; border-color: #fff; }
    .pg-cell.has-img:hover .btn { background: transparent; color: #fff; }
    .pg-cell.noimg { border: 1px solid var(--border); }
    @media (max-width: 760px) {
        .pg-grid, .pg-grid.pg-2_equal, .pg-grid.n-2, .pg-grid.pg-1_large_2_stacked.n-3 { grid-template-columns: 1fr; grid-auto-rows: auto; gap: 12px; }
        .pg-grid.pg-1_large_2_stacked.n-3 .pg-cell:first-child { grid-row: auto; }
        .pg-cell { min-height: 0; aspect-ratio: 4 / 5; }
        .pg-cell:not(:first-child) { aspect-ratio: 16 / 11; }
        .pg-cell.noimg { aspect-ratio: auto; min-height: 200px; }
    }
</style>
@endpush
@endonce
