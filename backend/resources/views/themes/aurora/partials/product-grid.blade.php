{{--
    Product card grid. Expects $products (with variants loaded), optional $columns (3|4|5), $mobileColumns (1|2),
    $compare (false hides "Compare") and $rail (true = one scrolling row, see featured_products).
    Theme settings › product cards: hover effect (second picture), price colour, badge style, "New" badge, quick add
    (partials/quick-add: a button under the card when the setting is on).
--}}
@php($cardSwatches = \App\Catalog\Swatches::forCards($products))
@php($cardHover = $theme->setting('cards.hover') ?: 'zoom')
@php($cardBadges = $theme->setting('cards.badge_style') ?: 'theme')
@php($newDays = (int) $theme->setting('cards.show_new_badge'))
{{-- Second pictures: one query for the whole grid, a list or a page of results (SectionData lists already have them) --}}
@php($cardHover === 'second_image' ? (new \Illuminate\Database\Eloquent\Collection(array_filter($products instanceof \Illuminate\Contracts\Pagination\Paginator ? $products->items() : collect($products)->all(), fn ($p) => $p instanceof \App\Models\Product)))->loadMissing(\App\Themes\SectionData::IMAGES) : null)
<div class="grid cols-{{ $columns ?? 4 }} m-cols-{{ $mobileColumns ?? 2 }} hover-{{ $cardHover }} price-{{ $theme->setting('cards.price_color') ?: 'theme' }} badges-{{ $cardBadges }} {{ ($rail ?? false) ? 'rail' : '' }}">
    @foreach ($products as $product)
        @php($min = $product->variants->min('price'))
        @php($cheapest = $product->variants->firstWhere('price', $min))
        @php($preorder = \App\Catalog\Preorders::config($product)['enabled'])
        @php($soldOut = ! $preorder && $product->variants->sum('inventory_quantity') <= 0)
        @php($alt = $cardHover === 'second_image' && $product->featured_image && $product->relationLoaded('images') ? $product->images->reject->isVideo()->values()->get(1)?->url() : null)
        <div class="card-cell" data-reveal>
        <a class="card" href="{{ route('store.product', $product->handle, false) }}">
            <div class="img {{ $alt ? 'has-alt' : '' }}">
                @if ($product->featured_image)
                    <img {{ \App\Media\Img::attrs($product->featured_image, 'card') }} alt="{{ $product->title }}" loading="lazy">
                    @if ($alt)<img class="img-alt" {{ \App\Media\Img::attrs($alt, 'card') }} alt="" loading="lazy" aria-hidden="true">@endif
                @else
                    <img class="ph" src="{{ $theme->placeholderUrl() }}" alt="">
                @endif
                @if ($soldOut && $cardBadges !== 'theme')
                    <span class="badge badge-sold">{{ __('Sold out') }}</span>
                @elseif ($cheapest?->compare_at_price > $min && ! $soldOut)
                    <span class="badge">{{ __('Sale') }}</span>
                @elseif ($newDays > 0 && $product->created_at && $product->created_at->gt(now()->subDays($newDays)))
                    <span class="badge badge-new">{{ __('New') }}</span>
                @endif
            </div>
            @if (! empty($cardSwatches[$product->id]))
                {{-- Colour swatches: hovering one shows that colour's picture on the card --}}
                <div class="sw-dots" aria-hidden="true">
                    @foreach ($cardSwatches[$product->id] as $sw)
                        <span class="sw-dot" data-img="{{ $sw['url'] }}" title="{{ $sw['value'] }}"><img src="{{ $sw['thumb'] }}" alt="" loading="lazy" width="20" height="20"></span>
                    @endforeach
                </div>
            @endif
            @php([$cardT1, $cardT2] = \App\Support\ProductTitle::split($product->title))
            <h3>@if ($cardT2 !== null)<span class="t-main">{{ $cardT1 }}</span><span class="t-sep"> – </span><span class="t-sub">{{ $cardT2 }}</span>@else{{ $product->title }}@endif</h3>
            <div class="price">
                @if (app(\App\B2B\B2B::class)->hidePrices())
                    {{ __('Sign in for prices') }}
                @else
                {{ $product->variants->max('price') > $min ? __('From :price', ['price' => $px->display($min)]) : $px->display($min) }}
                @if ($cheapest?->compare_at_price > $min)
                    <span class="was">{{ $px->display($cheapest->compare_at_price) }}</span>
                @endif
                @endif
                {{-- Sold out: on the picture when a badge style is chosen, else after the price --}}
                @if ($soldOut)@if ($cardBadges === 'theme')<span class="sold">{{ __('Sold out') }}</span>@endif @elseif ($preorder && $product->variants->sum('inventory_quantity') <= 0)<span class="sold">{{ __('Pre-order') }}</span>@endif
            </div>
        </a>
        @include($theme->view('partials.quick-add'), ['qaProduct' => $product, 'qaCompact' => false])
        @if ($compare ?? true)
            <label class="cmp-pick"><input type="checkbox" data-compare="{{ $product->id }}"><span>{{ __('Compare') }}</span></label>
        @endif
        </div>
    @endforeach
</div>
@if ($compare ?? true)
    @include($theme->view('partials.compare-tray'))
@endif

@once
@push('head')
<style>
    .grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 40px 24px; }
    .grid.cols-3 { grid-template-columns: repeat(3, 1fr); }
    .grid.cols-5 { grid-template-columns: repeat(5, 1fr); gap: 18px; }
    .card .img { position: relative; aspect-ratio: 4 / 5; border-radius: var(--radius-card); background: var(--surface-muted); overflow: hidden; display: flex; align-items: center; justify-content: center; }
    /* Swatches go under the price, so titles line up across a row whether a card has swatches or not */
    .card { display: flex; flex-direction: column; }
    .card .sw-dots { order: 1; margin: 10px 0 0; }
    .card .img img { width: 100%; height: 100%; object-fit: cover; transition: transform .9s cubic-bezier(.2,.6,.2,1); }
    .card:hover .img img { transform: scale(1.035); }
    .card .img img.ph { width: 40%; height: auto; object-fit: contain; opacity: .5; }
    .card .badge { position: absolute; top: 12px; inset-inline-start: 12px; padding: 3px 12px; border-radius: 999px; font-size: 11px; letter-spacing: .12em; text-transform: uppercase; background: var(--gem-blush); color: var(--on-accent); }
    .card h3 { font-weight: 400; font-size: 14.5px; line-height: 1.45; margin: 16px 0 6px; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
    .card:hover h3 { text-decoration: underline; text-underline-offset: 3px; text-decoration-thickness: 1px; }
    .card .price { color: var(--rose-gold-700); font-size: 14px; font-variant-numeric: tabular-nums; letter-spacing: .02em; }
    .card .was { color: var(--ink-muted); text-decoration: line-through; margin-inline-start: 6px; font-size: 13px; }
    .card .sold { margin-inline-start: 8px; font-size: 12px; color: var(--ink-muted); }
    .card-cell { position: relative; min-width: 0; }
    .cmp-pick { position: absolute; top: 10px; inset-inline-end: 10px; display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 999px; background: rgba(255,255,255,.88); color: #222; font-size: 11px; letter-spacing: .04em; cursor: pointer; opacity: 0; transition: opacity .2s; }
    .cmp-pick input { width: 13px; height: 13px; margin: 0; accent-color: #222; }
    .card-cell:hover .cmp-pick, .cmp-pick:has(input:checked), .cmp-pick:has(input:focus-visible) { opacity: 1; }
    /* Touch screens: no hover, so "Compare" sits quietly under the price instead of covering every picture */
    @media (hover: none) { .cmp-pick { opacity: 1; position: static; margin-top: 8px; padding: 0; background: none; color: var(--ink-muted); } }
    .sw-dots { display: flex; gap: 6px; margin: 12px 0 -4px; }
    .sw-dot { width: 20px; height: 20px; border-radius: 50%; padding: 1.5px; border: 1px solid var(--border); background: var(--surface); transition: border-color .15s; }
    .sw-dot img { width: 100%; height: 100%; border-radius: 50%; object-fit: cover; display: block; }
    .sw-dot:hover, .sw-dot.on { border-color: var(--ink); }
    .empty { text-align: center; color: var(--ink-muted); padding: 48px 0; }
    @media (max-width: 900px) { .grid, .grid.cols-3, .grid.cols-5 { grid-template-columns: repeat(2, 1fr); gap: 28px 14px; } .grid.m-cols-1 { grid-template-columns: 1fr; } .card h3 { font-size: 13.5px; margin-top: 12px; } }

    /* Theme settings › product cards. Hover: the second picture fades in (mouse only; touch screens keep the first) */
    .grid.hover-none .card:hover .img img, .grid.hover-second_image .card:hover .img img { transform: none; }
    .card .img .img-alt { position: absolute; inset: 0; opacity: 0; transition: opacity .4s ease; }
    @media (hover: hover) { .grid.hover-second_image .card:hover .img-alt { opacity: 1; } }
    @media (hover: none) { .card .img .img-alt { display: none; } }
    .grid.price-ink .card .price { color: var(--ink); }
    .grid.price-primary .card .price { color: var(--rose-gold-700); }
    .grid.badges-solid .card .badge { border: 0; border-radius: 0; background: var(--ink); color: var(--ivory); font-size: 10px; letter-spacing: .16em; padding: 5px 10px; }
    .grid.badges-outline .card .badge { border: 1px solid var(--ink); border-radius: 0; background: var(--ivory); color: var(--ink); font-size: 10px; letter-spacing: .16em; padding: 4px 10px; }
    .grid.badges-text .card .badge { border: 0; border-radius: 0; background: none; color: var(--ink); font-size: 10.5px; letter-spacing: .18em; padding: 0; }
    .grid.badges-outline .card .badge-sold, .grid.badges-solid .card .badge-sold { background: var(--ivory); color: var(--ink-muted); border: 1px solid var(--border); }
    .grid.badges-text .card .badge-sold { color: var(--ink-muted); }

    /* One scrolling row (featured products › carousel); phones see part of the next card */
    .grid.rail { --cols: 4; --rail-gap: 24px; grid-template-columns: none; grid-auto-flow: column; grid-auto-columns: calc((100% - (var(--cols) - 1) * var(--rail-gap)) / var(--cols)); column-gap: var(--rail-gap); overflow-x: auto; scroll-snap-type: x mandatory; scroll-behavior: smooth; overscroll-behavior-x: contain; scrollbar-width: none; }
    .grid.rail::-webkit-scrollbar { display: none; }
    .grid.rail.cols-3 { --cols: 3; }
    .grid.rail.cols-5 { --cols: 5; }
    .grid.rail > .card-cell { scroll-snap-align: start; }
    @media (max-width: 900px) { .grid.rail, .grid.rail.cols-3, .grid.rail.cols-5 { grid-template-columns: none; grid-auto-columns: 42%; --rail-gap: 14px; } }
    @media (max-width: 560px) { .grid.rail, .grid.rail.cols-3, .grid.rail.cols-5 { grid-auto-columns: 72%; } }
</style>
@endpush
@push('scripts')
<script>
    // Card colour swatches: hover (or tap-and-hold) a dot to see that colour on the card; leaving restores the main picture
    document.addEventListener('mouseover', function (e) {
        const dot = e.target.closest && e.target.closest('.sw-dot');
        if (!dot) return;
        const img = dot.closest('.card').querySelector('.img img');
        if (!img) return;
        if (!img.dataset.orig) { img.dataset.orig = img.getAttribute('src') || ''; img.dataset.origSet = img.getAttribute('srcset') || ''; }
        img.removeAttribute('srcset'); img.src = dot.dataset.img;
        dot.parentNode.querySelectorAll('.sw-dot').forEach(function (d) { d.classList.toggle('on', d === dot); });
    });
    document.addEventListener('mouseout', function (e) {
        const box = e.target.closest && e.target.closest('.sw-dots');
        if (!box || box.contains(e.relatedTarget)) return;
        const img = box.closest('.card').querySelector('.img img');
        if (!img || img.dataset.orig === undefined) return;
        img.src = img.dataset.orig; if (img.dataset.origSet) img.setAttribute('srcset', img.dataset.origSet);
        box.querySelectorAll('.sw-dot').forEach(function (d) { d.classList.remove('on'); });
    });
</script>
@endpush
@endonce
