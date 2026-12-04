{{-- Products come from the chosen collection, else what suits this market best (newest first on the default site) — App\Themes\SectionData --}}
@php
    $items = app(\App\Themes\SectionData::class)->products($s['collection'] ? 'collection' : 'for_market', $s['collection'], (int) $s['limit']);
@endphp
@php
    $source = $s['collection'] ? \App\Models\Collection::published()->find($s['collection']) : null;
    // Carousel: one row that scrolls sideways, with arrows (only worth it when there are more products than columns)
    $rail = ($s['layout'] ?? 'grid') === 'carousel' && $items->count() > 1;
    $align = ($s['heading_align'] ?? 'center') === 'left' ? 'left' : 'center';
@endphp
<section class="section {{ $rail ? 'fp-rail' : '' }}" id="shop" data-section-id="{{ $section['id'] }}">
    <div class="wrap">
        @if ($s['eyebrow'] || $s['heading'] || $rail)
            <div class="section-head fp-head align-{{ $align }}" data-reveal>
                <div>
                    @if ($s['eyebrow'])<div class="eyebrow"{!! $theme->editable('eyebrow') !!}>{{ $s['eyebrow'] }}</div>@endif
                    @if ($s['heading'])<h2 class="display"{!! $theme->editable('heading') !!}>{{ $s['heading'] }}</h2>@endif
                </div>
                @if ($rail)
                    <div class="fp-arrows">
                        <button type="button" class="fp-arrow" data-dir="-1" aria-label="{{ __('Previous') }}"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="m15 6-6 6 6 6"/></svg></button>
                        <button type="button" class="fp-arrow" data-dir="1" aria-label="{{ __('Next') }}"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></button>
                    </div>
                @endif
            </div>
        @endif

        @if ($items->isEmpty())
            <div class="empty">{{ __('Products are coming soon.') }}</div>
        @else
            @include($theme->view('partials.product-grid'), ['products' => $items, 'columns' => $s['columns'], 'rail' => $rail])
            <div style="text-align:center;margin-top:40px">
                <a class="btn btn-ghost" href="{{ $source ? '/collections/'.$source->handle : '/collections/all' }}">{{ __('View all') }}</a>
            </div>
        @endif
    </div>
</section>

@once
@push('head')
<style>
    .fp-head.align-left { display: flex; align-items: flex-end; justify-content: space-between; gap: 24px; text-align: start; }
    .fp-head.align-center:has(.fp-arrows) { position: relative; }
    .fp-head.align-center .fp-arrows { position: absolute; inset-inline-end: 0; bottom: 0; }
    .fp-arrows { display: flex; gap: 8px; flex: none; }
    .fp-arrow { width: 44px; height: 44px; display: inline-flex; align-items: center; justify-content: center; border: 1px solid var(--border); border-radius: 50%; background: var(--surface); color: var(--ink); cursor: pointer; transition: border-color .2s, opacity .2s; }
    .fp-arrow:hover { border-color: var(--ink); }
    .fp-arrow[disabled] { opacity: .35; cursor: default; }
    [dir="rtl"] .fp-arrow svg { transform: scaleX(-1); }
    @media (max-width: 720px) { .fp-arrows { display: none; } }
</style>
@endpush
@push('scripts')
<script>
    // Featured products carousel: the arrows scroll the row by a screenful; they grey out at either end
    lumeeSection('.fp-rail', function (sec) {
        const row = sec.querySelector('.grid.rail'), arrows = sec.querySelectorAll('.fp-arrow');
        if (!row) return;
        const rtl = getComputedStyle(row).direction === 'rtl';
        function paint() {
            const max = row.scrollWidth - row.clientWidth - 2, at = Math.abs(row.scrollLeft);
            arrows.forEach(function (b) { b.disabled = b.dataset.dir === '-1' ? at <= 2 : at >= max; });
        }
        arrows.forEach(function (b) {
            b.addEventListener('click', function () { row.scrollBy({ left: Number(b.dataset.dir) * (rtl ? -1 : 1) * row.clientWidth * 0.9 }); });
        });
        row.addEventListener('scroll', paint, { passive: true });
        paint();
    }, { select: function (sec, card) { card.scrollIntoView({ block: 'nearest', inline: 'start' }); } });
</script>
@endpush
@endonce
