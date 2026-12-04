{{-- Shop the look: a scene photo with tappable product points (point blocks; positions are on the photo, so they don't mirror right to left) --}}
@php
    $img = $theme->image($s['image']);
    $hsBlocks = $section['blocks'] ?? [];
    $products = app(\App\Themes\SectionData::class)->productsById(array_map(fn ($b) => $b['settings']['product'] ?? null, $hsBlocks));   // one query for every point
    $points = collect($hsBlocks)->map(fn ($b) => ['id' => $b['id'], 'product' => $products->get($b['settings']['product'] ?? null), 'x' => (int) ($b['settings']['x'] ?? 50), 'y' => (int) ($b['settings']['y'] ?? 50)])
        ->filter(fn ($p) => $p['product'])->values();
@endphp
@if ($img)
<section class="section" data-section-id="{{ $section['id'] }}">
    <div class="wrap">
        @if ($s['heading'])<div class="section-head"><h2 class="display">{{ $s['heading'] }}</h2></div>@endif
        <div class="hotspots">
            <img {{ \App\Media\Img::attrs($img, 'hero') }} alt="{{ $theme->imageAlt($s['image']) }}" loading="lazy">
            @foreach ($points as $i => $p)
                <div class="hs-point" data-block-id="{{ $p['id'] }}" style="left: {{ $p['x'] }}%; top: {{ $p['y'] }}%">
                    <button type="button" class="hs-dot" aria-expanded="false" aria-controls="{{ $section['id'] }}-hs{{ $i }}" aria-label="{{ $p['product']->title }}">+</button>
                    <a class="hs-card {{ $p['x'] > 60 ? 'to-left' : '' }} {{ $p['y'] > 65 ? 'up' : '' }}" id="{{ $section['id'] }}-hs{{ $i }}" href="{{ route('store.product', $p['product']->handle, false) }}" hidden>
                        <img {{ \App\Media\Img::attrs($p['product']->featured_image ?: $theme->placeholderUrl(), 'thumb') }} alt="" loading="lazy">
                        <span><strong>{{ $p['product']->title }}</strong>{{ $px->display($p['product']->variants->min('price')) }}</span>
                    </a>
                </div>
            @endforeach
        </div>
    </div>
</section>
@once
@push('head')
<style>
    .hotspots { position: relative; border-radius: var(--radius-card, 12px); overflow: visible; }
    .hotspots > img { display: block; width: 100%; height: auto; border-radius: var(--radius-card, 12px); }
    .hs-point { position: absolute; transform: translate(-50%, -50%); direction: ltr; }
    .hs-dot { width: 30px; height: 30px; border-radius: 50%; border: 2px solid #fff; background: rgba(0,0,0,.55); color: #fff; font-size: 18px; line-height: 1; cursor: pointer; box-shadow: 0 0 0 6px rgba(255,255,255,.3); }
    .hs-card { position: absolute; top: 38px; left: -12px; z-index: 2; display: flex; gap: 10px; align-items: center; width: 240px; padding: 8px; border-radius: 10px; background: var(--surface); color: var(--ink); box-shadow: 0 10px 30px rgba(0,0,0,.18); font-size: 13px; }
    .hs-card.to-left { left: auto; right: -12px; }
    .hs-card.up { top: auto; bottom: 38px; }
    .hs-card img { width: 56px; height: 56px; object-fit: cover; border-radius: 8px; }
    .hs-card span { display: grid; gap: 2px; }
    [dir="rtl"] .hs-card span { direction: rtl; text-align: right; }
</style>
@endpush
@push('scripts')
<script>
(function () {
    // Delegated on the document, so it also works in a block the editor re-renders
    function toggle(dot, open) {
        var card = document.getElementById(dot.getAttribute('aria-controls'));
        dot.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (card) card.hidden = !open;
    }
    document.addEventListener('click', function (e) {
        var dot = e.target.closest && e.target.closest('.hs-dot');
        document.querySelectorAll('.hs-dot[aria-expanded="true"]').forEach(function (d) { if (d !== dot) toggle(d, false); });
        if (dot) toggle(dot, dot.getAttribute('aria-expanded') !== 'true');
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') document.querySelectorAll('.hs-dot[aria-expanded="true"]').forEach(function (d) { toggle(d, false); });
    });
    // Editor: picking a point opens its card
    lumeeSection('.hotspots', function () {}, { select: function (box, point) {
        box.querySelectorAll('.hs-dot').forEach(function (d) { toggle(d, point.contains(d)); });
    } });
})();
</script>
@endpush
@endonce
@endif
