@extends($theme->view('layout'))

@section('title', ($product->seo['title'] ?? null) ?: $product->title.' – '.$store->name)
@section('description', ($product->seo['description'] ?? null) ?: (\App\Support\Seo::text($product->description) ?: $product->title))
@section('og_type', 'product')

@php
    $m = fn ($v) => $px->display($v);   // shopper's display currency
    $variants = $product->variants;
    // Pre-orders: out-of-stock variants stay buyable (up to the optional limit)
    $pre = \App\Catalog\Preorders::config($product);
    $sellable = fn ($v) => $pre['enabled'] ? (\App\Catalog\Preorders::available($v) ?? 99) : (int) $v->inventory_quantity;
    $isPre = fn ($v) => $pre['enabled'] && (int) $v->inventory_quantity <= 0;
    $preNote = $pre['ships_at'] ? __('Pre-order — ships around :date', ['date' => \Illuminate\Support\Carbon::parse($pre['ships_at'])->isoFormat('ll')]) : __('Available for pre-order');
    // Preselect ?variant=ID, else the first in-stock variant, else the first
    $selected = $variants->firstWhere('id', (int) request('variant'))
        ?? $variants->first(fn ($v) => $v->inventory_quantity > 0)
        ?? $variants->first();
    $images = $product->images;
    // The gallery's first picture (videos are thumbs with a play icon; their poster is never the main image)
    $mainImage = ($selected?->image_id ? $images->firstWhere('id', $selected->image_id) : null) ?? $images->first(fn ($i) => ! $i->isVideo()) ?? $images->first();
    $multi = $product->options->isNotEmpty();
    // Size conversion (products with a size chart): the shopper's own size system inside a market
    $sizeOption = $product->size_chart
        ? $product->options->first(fn ($o) => preg_match('/size|talla|tamanho|taille|gr(ö|oe)(ss|ß)e|taglia|尺码|尺寸|码/iu', (string) $o->name))?->name
        : null;
    $sizeMarket = app(\App\Markets\MarketContext::class)->market();
    $sizeSystem = $sizeMarket ? \App\Catalog\SizeCharts::systemFor((array) $sizeMarket->countries) : null;
    $sizeGuide = $sizeOption ? \App\Catalog\SizeCharts::guide($product->size_chart, (array) $product->options->firstWhere('name', $sizeOption)?->values, $sizeSystem) : null;
    // Variant picker text in the shopper's language (HEX flags: safe inside <script>)
    $jsStrings = json_encode([
        'unavailable' => __('Unavailable'),
        'comboUnavailable' => '● '.__('This combination is unavailable'),
        'save' => __('Save :percent%'),
        'soldOut' => __('Sold out'),
        'add' => __('Add to bag'),
        'onlyLeft' => '● '.__('Only :count left'),
        'inStock' => '● '.__('In stock, ready to ship'),
        'preorder' => __('Pre-order'),
        'preNote' => '● '.$preNote.($pre['note'] ? ' · '.$pre['note'] : ''),
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);
    // EU sites: the lowest price of the 30 days before a discount, next to the sale price
    $lowest = \App\Catalog\PriceHistory::applies() ? \App\Catalog\PriceHistory::lowestBefore($variants->pluck('id')->all()) : [];
    // JSON for the variant picker; HEX flags make it safe to embed inside <script>
    $variantsJson = json_encode($variants->map(fn ($v) => [
        'id' => $v->id,
        'options' => $v->options ?? (object) [],
        'price' => $v->price,
        'compare' => $v->compare_at_price,
        'low' => $lowest[$v->id] ?? null,
        'stock' => $sellable($v),
        'pre' => $isPre($v),
        'image' => $v->image_id ? $images->firstWhere('id', $v->image_id)?->url() : null,
    ])->values(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);
@endphp

@if ($mainImage)
    @section('og_image', $mainImage->url())
@endif

@push('head')
@php
    // Structured data for Google Shopping / rich results. JSON_HEX_* keeps it safe inside <script>.
    $abs = fn ($u) => str_starts_with((string) $u, '/') ? $store->storefrontUrl().$u : $u;
    $offerExtras = new \App\Storefront\ProductSchema($store);   // condition, shipping and returns, for Google's free listings
    $productLd = [
        '@context' => 'https://schema.org',
        '@type' => 'Product',
        'name' => $product->title,
        'description' => \App\Support\Seo::text($product->description, 5000),
        'image' => $images->map(fn ($i) => $abs($i->url()))->values()->all(),
        // A brand line (or the brand above a series) names the brand; otherwise the vendor
        'brand' => ['@type' => 'Brand', 'name' => (($product->line?->kind === 'brand' ? $product->line : ($product->line?->parent?->kind === 'brand' ? $product->line->parent : null))?->title) ?: ($product->vendor ?: $store->name)],
        'sku' => $selected?->sku,
        'offers' => $variants->map(fn ($v) => array_filter([
            '@type' => 'Offer',
            'price' => \App\Support\Money::format($v->price),
            'priceCurrency' => $store->currency,
            'sku' => $v->sku,
            'availability' => $v->inventory_quantity > 0 ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
            'url' => $store->storefrontUrl().'/products/'.$product->handle.'?variant='.$v->id,
            ...$offerExtras->offerExtras((int) $v->price, (int) $v->weight),
        ]))->values()->all(),
    ];
    // Specs as schema.org additionalProperty (Google reads them for product attributes)
    if ($specLd = app(\App\Catalog\ProductSpecs::class)->structured($product)) {
        $productLd['additionalProperty'] = $specLd;
    }
    if ($product->materials) {
        $productLd['material'] = \Illuminate\Support\Str::limit((string) $product->materials, 200);
    }
    if (($reviewSettings['enabled'] ?? false) && $product->rating_count) {
        $productLd['aggregateRating'] = ['@type' => 'AggregateRating', 'ratingValue' => round($product->rating_avg, 1), 'reviewCount' => $product->rating_count, 'bestRating' => 5, 'worstRating' => 1];
        $productLd['review'] = collect($reviews?->items() ?? [])->take(5)->map(fn ($r) => [
            '@type' => 'Review', 'author' => ['@type' => 'Person', 'name' => $r->displayName()],
            'reviewRating' => ['@type' => 'Rating', 'ratingValue' => $r->rating, 'bestRating' => 5],
            'reviewBody' => \Illuminate\Support\Str::limit($r->body, 500), 'datePublished' => $r->created_at->toDateString(),
        ])->values()->all();
    }
    // Breadcrumb trail for search results: Home › its first collection › product
    $crumbs = [[$store->name, '/']];
    if ($crumbColl = $product->collections->firstWhere('published', true)) {   // loaded by the controller
        $crumbs[] = [$crumbColl->title, '/collections/'.$crumbColl->handle];
    }
    $crumbs[] = [$product->title, '/products/'.$product->handle];
    $crumbLd = ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => collect($crumbs)->values()->map(fn ($c, $i) => [
        '@type' => 'ListItem', 'position' => $i + 1, 'name' => $c[0], 'item' => \App\Markets\Storefront::canonical($store, $c[1]),
    ])->all()];
@endphp
<script type="application/ld+json">{!! json_encode(array_filter($productLd), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
<script type="application/ld+json">{!! json_encode($crumbLd, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
<style>
    .pdp { display: grid; grid-template-columns: 1.1fr 1fr; gap: 64px; padding-block: 56px; align-items: start; }
    .gallery { position: sticky; top: 96px; }
    .main-img { aspect-ratio: 4 / 5; border-radius: var(--radius-card); background: var(--surface-muted); overflow: hidden; display: flex; align-items: center; justify-content: center; }
    .main-img img { width: 100%; height: 100%; object-fit: cover; }
    .main-img img.ph { width: 40%; height: auto; object-fit: contain; opacity: .5; }
    .thumbs { display: flex; gap: 10px; margin-top: 12px; overflow-x: auto; padding-bottom: 4px; }
    .thumb { flex: none; width: 72px; aspect-ratio: 4 / 5; border-radius: 8px; overflow: hidden; border: 1.5px solid transparent; padding: 0; background: var(--surface-muted); cursor: pointer; }
    .thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
    .thumb[aria-current="true"] { border-color: var(--rose-gold-500); }
    .thumb { position: relative; }
    .thumb .play { position: absolute; inset: 0; display: grid; place-items: center; background: rgba(0,0,0,.18); color: #fff; }
    .main-img iframe { width: 100%; height: 100%; border: 0; background: #000; }
    /* Desktop: hover zoom follows the cursor; click opens the full-screen viewer */
    .main-img { position: relative; }
    .main-img.zoomable { cursor: zoom-in; }
    .main-img.zoomable img { transition: transform .35s ease; will-change: transform; }
    @media (hover: hover) and (pointer: fine) { .main-img.zoomable.zooming img { transform: scale(1.9); transition: transform .12s ease-out; } }
    .zoom-btn { position: absolute; inset-block-end: 14px; inset-inline-end: 14px; width: 40px; height: 40px; border-radius: 50%; border: 0; background: rgba(255,255,255,.9); color: #222; display: grid; place-items: center; cursor: pointer; box-shadow: 0 2px 10px rgba(0,0,0,.08); }
    .main-img iframe ~ .zoom-btn { display: none; }
    /* Phones: swipeable picture track */
    .m-track, .m-dots { display: none; }
    /* Full-screen viewer */
    .lb { width: 100vw; height: 100vh; max-width: none; max-height: none; margin: 0; padding: 0; border: 0; background: #0d0d0d; color: #fff; overflow: hidden; }
    .lb::backdrop { background: rgba(0,0,0,.9); }
    .lb-stage { position: absolute; inset: 0; display: grid; place-items: center; touch-action: none; overflow: hidden; }
    /* Fit the screen: % of a grid cell doesn't constrain a large photo, the viewport does */
    .lb-img { width: auto; height: auto; max-width: 100vw; max-height: 100vh; max-height: 100dvh; object-fit: contain; user-select: none; transform-origin: 0 0; cursor: zoom-in; }
    .lb.zoomed .lb-img { cursor: grab; }
    .lb-close, .lb-nav { position: absolute; border: 0; background: rgba(255,255,255,.12); color: #fff; cursor: pointer; display: grid; place-items: center; border-radius: 50%; }
    .lb-close { top: 16px; inset-inline-end: 16px; width: 44px; height: 44px; font-size: 28px; line-height: 1; }
    .lb-nav { top: 50%; width: 48px; height: 48px; margin-top: -24px; font-size: 32px; line-height: 1; }
    .lb-prev { inset-inline-start: 16px; } .lb-next { inset-inline-end: 16px; }
    .lb-count { position: absolute; bottom: 18px; left: 0; right: 0; text-align: center; font-size: 13px; letter-spacing: .1em; opacity: .75; }
    /* Colour swatches */
    .pill.swatch span { padding: 3px; border-radius: 50%; line-height: 0; }
    .pill.swatch img { width: 44px; height: 44px; border-radius: 50%; object-fit: cover; display: block; }
    .pill.swatch input:checked + span { background: var(--surface); box-shadow: 0 0 0 1px var(--rose-gold-500); }
    .pill.swatch.unavailable span { text-decoration: none; opacity: .45; position: relative; }
    .pill.swatch.unavailable span::after { content: ""; position: absolute; left: 50%; top: 4px; bottom: 4px; width: 1px; background: var(--ink-muted); transform: rotate(45deg); }
    /* Phones: sticky buy bar */
    .sticky-buy { display: none; }
    h1 { font-size: 42px; margin: 10px 0 12px; line-height: 1.15; }
    .sale-banner { display: inline-flex; flex-wrap: wrap; gap: 6px; align-items: center; margin: -4px 0 18px; padding: 8px 14px; border-radius: 999px; background: var(--rose-gold-50); color: var(--rose-gold-700); font-size: 13px; }
    .countdown { font-variant-numeric: tabular-nums; font-weight: 600; }
    a.pdp-line { display: inline-block; text-decoration: none; border-bottom: 1px solid transparent; transition: border-color .2s; }
    a.pdp-line:hover { border-color: currentColor; }
    .pdp-rating { display: inline-flex; gap: 8px; align-items: center; color: var(--rose-gold-500); text-decoration: none; letter-spacing: 1px; margin-bottom: 12px; }
    .pdp-rating span { color: var(--ink-muted); font-size: 13px; letter-spacing: 0; }
    .price { font-size: 22px; color: var(--rose-gold-700); }
    .was { color: var(--ink-muted); text-decoration: line-through; font-size: 16px; margin-inline-start: 8px; }
    .was:empty { display: none; }
    .lowest { margin: 4px 0 0; font-size: 12.5px; color: var(--ink-muted); }
    .save { display: inline-block; margin-inline-start: 10px; font-size: 12px; padding: 2px 10px; border-radius: 999px; background: var(--gem-blush); color: var(--on-accent); vertical-align: middle; }
    .save:empty { display: none; }
    .desc { color: var(--ink-muted); line-height: 1.75; margin: 24px 0; font-size: 15px; }
    .desc > :first-child { margin-top: 0; }
    .desc p { margin: 0 0 12px; }
    .desc h2, .desc h3, .desc h4 { color: var(--ink); font-size: 13px; font-weight: 600; letter-spacing: .08em; text-transform: uppercase; margin: 22px 0 8px; }
    .desc ul, .desc ol { margin: 0 0 14px; padding-inline-start: 20px; }
    .desc li { margin: 4px 0; }
    .desc li::marker { color: var(--ink); }
    .desc strong, .desc b { color: var(--ink); font-weight: 600; }
    .desc table { width: 100%; border-collapse: collapse; margin: 8px 0 16px; font-size: 14px; }
    .desc th, .desc td { text-align: start; padding: 8px 10px; border-bottom: 1px solid var(--border); vertical-align: top; }
    .desc th { color: var(--ink); font-weight: 500; width: 38%; }
    .desc a { color: var(--ink); text-decoration: underline; }
    .opt { margin-bottom: 18px; border: 0; padding: 0; }
    .opt legend { font-size: 13px; margin-bottom: 10px; padding: 0; }
    .opt legend span { color: var(--ink-muted); margin-inline-start: 6px; }
    .pills { display: flex; flex-wrap: wrap; gap: 8px; }
    .pill { position: relative; }
    .pill input { position: absolute; opacity: 0; pointer-events: none; }
    .pill span { display: inline-block; padding: 9px 18px; border: 1px solid var(--border); border-radius: 999px; font-size: 14px; background: var(--surface); cursor: pointer; transition: border-color .15s, background .15s; }
    .pill input:checked + span { border-color: var(--rose-gold-500); background: var(--rose-gold-50); color: var(--rose-gold-700); }
    .pill input:focus-visible + span { outline: 2px solid var(--rose-gold-500); outline-offset: 2px; }
    .pill.unavailable span { color: var(--ink-muted); text-decoration: line-through; }
    .stock { font-size: 13px; color: var(--success); margin: 4px 0 18px; }
    .stock.out { color: var(--danger); }
    .stock.low { color: var(--warning); }
    .stock.pre { color: var(--rose-gold-600, var(--rose-gold-500, var(--brand-600))); }
    .buy { display: grid; gap: 12px; max-width: 440px; }
    .buy-row { display: flex; gap: 12px; }
    .buy-row .qty { width: 84px; text-align: center; }
    .buy-row .btn { flex: 1; }
    .btn[disabled] { background: var(--rose-gold-300); cursor: not-allowed; filter: none; }
    .js .variant-select { display: none; }
    .perks { margin-top: 32px; border-top: 1px solid var(--border); padding-top: 20px; font-size: 13px; color: var(--ink-muted); display: grid; gap: 8px; }
    @media (max-width: 860px) {
        .pdp { grid-template-columns: 1fr; gap: 24px; padding-block: 16px; }
        .gallery { position: static; }
        h1 { font-size: 32px; }
        .gallery:has(.m-track) .main-img, .gallery:has(.m-track) .thumbs .thumb:not(.thumb-video) { display: none; }
        .gallery:has(.m-track) .thumbs:not(:has(.thumb-video)) { display: none; }
        /* a video playing: show it in place of the swipe gallery, with every thumb to go back */
        .gallery:has(.main-img iframe) .main-img { display: flex; }
        .gallery:has(.main-img iframe) .m-track, .gallery:has(.main-img iframe) .m-dots { display: none; }
        .gallery:has(.main-img iframe) .thumbs .thumb { display: block; }
        .m-track { display: flex; overflow-x: auto; scroll-snap-type: x mandatory; gap: 0; margin-inline: -16px; scrollbar-width: none; }
        .m-track::-webkit-scrollbar { display: none; }
        .m-track img { flex: 0 0 100%; width: 100%; aspect-ratio: 4 / 5; object-fit: cover; scroll-snap-align: center; background: var(--surface-muted); }
        .m-dots { display: flex; justify-content: center; gap: 6px; margin-top: 10px; }
        .m-dots span { width: 6px; height: 6px; border-radius: 50%; background: var(--border); transition: background .2s, width .2s; }
        .m-dots span.on { background: var(--ink); width: 16px; border-radius: 3px; }
        .lb-nav { display: none; }
        .sticky-buy { position: fixed; z-index: 60; left: 0; right: 0; bottom: 0; display: flex; align-items: center; gap: 10px; padding: 10px 14px calc(10px + env(safe-area-inset-bottom)); background: var(--surface, #fff); border-top: 1px solid var(--border); box-shadow: 0 -6px 20px rgba(0,0,0,.06); transform: translateY(110%); transition: transform .25s ease; }
        .sticky-buy.show { transform: none; }
        .sb-img { width: 44px; height: 55px; object-fit: cover; border-radius: 6px; flex: none; }
        .sb-info { flex: 1; min-width: 0; }
        .sb-title { font-size: 13px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .sb-price { font-size: 14px; color: var(--rose-gold-700); }
        .sb-add { flex: none; padding-inline: 18px; }
    }
</style>
@endpush

@push('tracking')
    @php
        $trackEvent = ['currency' => $store->currency, 'value' => round(((int) $selected?->price) / 100, 2), 'items' => [['id' => $selected?->id ?? $product->id, 'name' => $product->title, 'price' => round(((int) $selected?->price) / 100, 2)]]];
    @endphp
    lumeeTrack('view_item', @json($trackEvent));
@endpush

@section('content')
    {{-- Blocks of the product page template (theme editor › 商品页); the product info block is always there --}}
    @include($theme->view('partials.blocks'), ['blocks' => $theme->templateSections('product', $product->template_suffix ?? null)])

    <script>
    // Product info: gallery, viewer, buy bar and variant picker. Runs again when the editor re-renders the block
    // (lumeeSection); every element is looked up afresh and may be missing (blocks can be hidden or reordered).
    lumeeSection('.pdp', function () {
        const offs = [];
        const done = () => offs.forEach((f) => f());
        const variants = {!! $variantsJson !!};
        const t = {!! $jsStrings !!};
        // Display currency: same conversion + rounding as App\Currency\Presentment
        const px = @json($px->toJs());
        const nf = new Intl.NumberFormat(@json(\App\Support\Money::locale() ?? 'en-US'), { style: 'currency', currency: px.currency });   // same as Money::display
        const fmt = { format: (units) => {
            let c = Math.round(units * 100 * px.rate);
            if (c > 0 && px.rounding === '1.00') c = Math.ceil(c / 100) * 100;
            if (c > 0 && px.rounding === '0.99') c = (Math.floor(c / 100) + 1) * 100 - 1;
            return nf.format(c / 100);
        } };
        const $ = (s) => document.querySelector(s);
        try {   // "Recently viewed": this browser only, newest first
            const k = 'lumee_recent', h = @json($product->handle);
            const list = JSON.parse(localStorage.getItem(k) || '[]').filter((x) => x !== h);
            localStorage.setItem(k, JSON.stringify([h, ...list].slice(0, 20)));
        } catch (e) {}
        const main = $('#main-img');

        function showImage(src) {
            if (!main || !src) return;
            // Uploaded images come in several sizes: use the thumbnail's set so the browser picks the right one
            const t = Array.from(document.querySelectorAll('.thumb')).find((x) => x.dataset.src === src);
            if (t && t.dataset.srcset) { main.srcset = t.dataset.srcset; main.src = t.dataset.main; } else { main.removeAttribute('srcset'); main.src = src; }
            main.dataset.key = src;
            const track = document.getElementById('m-track');   // phones: scroll the swipe gallery to that picture
            const slide = track && Array.from(track.children).find((x) => x.dataset.key === src);
            if (slide) track.scrollTo({ left: slide.offsetLeft - track.offsetLeft, behavior: 'smooth' });
            document.querySelectorAll('.thumb').forEach((t) => t.setAttribute('aria-current', t.dataset.src === src ? 'true' : 'false'));
        }
        // Video thumbs play in the main picture's place (YouTube / Vimeo player, only loaded on click)
        function showVideo(t) {
            const box = document.querySelector('.main-img');
            if (!box) return;
            let frame = box.querySelector('iframe');
            if (!frame) { frame = document.createElement('iframe'); frame.allow = 'autoplay; encrypted-media; picture-in-picture; fullscreen'; frame.allowFullscreen = true; box.appendChild(frame); }
            frame.title = t.getAttribute('aria-label') || '';
            frame.src = t.dataset.video + (t.dataset.video.indexOf('?') === -1 ? '?' : '&') + 'autoplay=1';
            if (main) main.hidden = true;
            document.querySelectorAll('.thumb').forEach((x) => x.setAttribute('aria-current', x === t ? 'true' : 'false'));
        }
        const _showImage = showImage;
        showImage = function (src) {
            const frame = document.querySelector('.main-img iframe');
            if (frame) frame.remove();
            if (main) main.hidden = false;
            _showImage(src);
        };
        document.querySelectorAll('.thumb').forEach((t) => t.addEventListener('click', () => t.dataset.video ? showVideo(t) : showImage(t.dataset.src)));

        // ── Full-screen viewer (dialog): keyboard, swipe, wheel / pinch / double-tap zoom, drag to pan ──
        const lb = document.getElementById('lb');
        if (lb && lb.showModal) {
            const list = JSON.parse(lb.dataset.images || '[]');
            const img = lb.querySelector('.lb-img'), count = lb.querySelector('.lb-count');
            let at = 0, scale = 1, x = 0, y = 0;
            const apply = () => { img.style.transform = 'translate(' + x + 'px,' + y + 'px) scale(' + scale + ')'; lb.classList.toggle('zoomed', scale > 1); };
            const reset = () => { scale = 1; x = 0; y = 0; img.style.transition = ''; apply(); };
            const show = (i) => {
                at = (i + list.length) % list.length; reset();
                img.src = list[at].src; img.alt = list[at].alt;
                if (count) count.textContent = list.length > 1 ? (at + 1) + ' / ' + list.length : '';
            };
            // Zoom around a point of the screen (keeps that point under the finger / cursor)
            const zoomAt = (next, cx, cy) => {
                next = Math.max(1, Math.min(4, next));
                const r = img.getBoundingClientRect();
                const px = (cx - r.left) / scale, py = (cy - r.top) / scale;
                x += (scale - next) * px; y += (scale - next) * py; scale = next;
                if (scale === 1) { x = 0; y = 0; }
                apply();
            };
            const open = (key) => { const i = list.findIndex((p) => p.key === key); show(i < 0 ? 0 : i); lb.showModal(); };
            document.querySelectorAll('[data-open-lb]').forEach((b) => b.addEventListener('click', (e) => { e.stopPropagation(); open(main && main.dataset.key); }));
            document.querySelectorAll('.g-stack [data-lb-key]').forEach((b) => b.addEventListener('click', () => open(b.dataset.lbKey)));
            const box = document.getElementById('main-box');
            if (box && main) {
                box.addEventListener('click', () => { if (!box.querySelector('iframe')) open(main.dataset.key); });
                // Desktop hover zoom: the picture follows the cursor
                if (window.matchMedia('(hover: hover) and (pointer: fine)').matches) {
                    box.addEventListener('mousemove', (e) => {
                        const r = box.getBoundingClientRect();
                        main.style.transformOrigin = ((e.clientX - r.left) / r.width * 100) + '% ' + ((e.clientY - r.top) / r.height * 100) + '%';
                        box.classList.add('zooming');
                    });
                    box.addEventListener('mouseleave', () => box.classList.remove('zooming'));
                }
            }
            lb.querySelector('.lb-close').addEventListener('click', () => lb.close());
            const prev = lb.querySelector('.lb-prev'), next = lb.querySelector('.lb-next');
            if (prev) prev.addEventListener('click', () => show(at - 1));
            if (next) next.addEventListener('click', () => show(at + 1));
            lb.addEventListener('keydown', (e) => {
                if (e.key === 'ArrowLeft') show(document.dir === 'rtl' ? at + 1 : at - 1);
                if (e.key === 'ArrowRight') show(document.dir === 'rtl' ? at - 1 : at + 1);
                if (e.key === '+' || e.key === '=') zoomAt(scale * 1.5, innerWidth / 2, innerHeight / 2);
                if (e.key === '-') zoomAt(scale / 1.5, innerWidth / 2, innerHeight / 2);
            });
            lb.addEventListener('close', reset);
            lb.addEventListener('wheel', (e) => { e.preventDefault(); zoomAt(scale * (e.deltaY < 0 ? 1.15 : 1 / 1.15), e.clientX, e.clientY); }, { passive: false });
            img.addEventListener('dblclick', (e) => zoomAt(scale > 1 ? 1 : 2.5, e.clientX, e.clientY));
            // Pointers: one finger pans (zoomed) or swipes (not zoomed); two fingers pinch
            const pts = new Map();
            let start = null, pinch = 0, lastTap = 0;
            const stage = lb.querySelector('.lb-stage');
            stage.addEventListener('pointerdown', (e) => {
                stage.setPointerCapture(e.pointerId);
                pts.set(e.pointerId, { x: e.clientX, y: e.clientY });
                if (pts.size === 1) {
                    start = { x: e.clientX, y: e.clientY, ox: x, oy: y, t: Date.now() };
                    if (e.pointerType !== 'mouse' && Date.now() - lastTap < 300) zoomAt(scale > 1 ? 1 : 2.5, e.clientX, e.clientY);   // double tap
                    lastTap = Date.now();
                }
                if (pts.size === 2) { const [a, b] = [...pts.values()]; pinch = Math.hypot(a.x - b.x, a.y - b.y); }
            });
            stage.addEventListener('pointermove', (e) => {
                if (!pts.has(e.pointerId)) return;
                pts.set(e.pointerId, { x: e.clientX, y: e.clientY });
                if (pts.size === 2 && pinch) {
                    const [a, b] = [...pts.values()], d = Math.hypot(a.x - b.x, a.y - b.y);
                    zoomAt(scale * d / pinch, (a.x + b.x) / 2, (a.y + b.y) / 2); pinch = d;
                } else if (pts.size === 1 && start && scale > 1) {
                    x = start.ox + e.clientX - start.x; y = start.oy + e.clientY - start.y; apply();
                }
            });
            const end = (e) => {
                if (pts.size === 1 && start && scale === 1 && list.length > 1) {
                    const dx = e.clientX - start.x, dy = e.clientY - start.y;
                    if (Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy) * 1.5 && Date.now() - start.t < 700) show(at + (dx < 0 ? 1 : -1) * (document.dir === 'rtl' ? -1 : 1));
                }
                pts.delete(e.pointerId);
                if (pts.size < 2) pinch = 0;
                if (!pts.size) start = null;
            };
            stage.addEventListener('pointerup', end);
            stage.addEventListener('pointercancel', end);
            // Phones: swipe gallery — dots follow the scroll, a tap opens the viewer
            const track = document.getElementById('m-track');
            if (track) {
                const dots = document.querySelectorAll('.m-dots span');
                track.addEventListener('scroll', () => {
                    const i = Math.round(track.scrollLeft / Math.max(1, track.clientWidth));
                    dots.forEach((d, n) => d.classList.toggle('on', n === Math.abs(i)));
                }, { passive: true });
                track.addEventListener('click', (e) => { const t = e.target.closest('img'); if (t) open(t.dataset.key); });
            }
        }

        // ── Phones: buy bar at the bottom once the buy box is out of view ──
        const sticky = document.getElementById('sticky-buy'), buyBox = document.getElementById('buy');
        function syncSticky() {
            if (!sticky) return;
            const add = document.getElementById('add'), price = document.getElementById('price');
            const sbAdd = document.getElementById('sb-add'), sbPrice = document.getElementById('sb-price');
            if (add && sbAdd) { sbAdd.textContent = add.textContent; sbAdd.disabled = add.disabled; }
            if (price && sbPrice) sbPrice.textContent = price.textContent;
        }
        if (sticky && buyBox && 'IntersectionObserver' in window) {
            const stickyIo = new IntersectionObserver(([e]) => {
                const show = !e.isIntersecting && e.boundingClientRect.top < 0;
                sticky.classList.toggle('show', show);
                sticky.setAttribute('aria-hidden', show ? 'false' : 'true');
                document.getElementById('sb-add').tabIndex = show ? 0 : -1;
            });
            stickyIo.observe(buyBox);
            offs.push(() => stickyIo.disconnect());
            document.getElementById('sb-add').addEventListener('click', () => {
                const add = document.getElementById('add');
                // Options not complete yet: take the shopper back to the choices
                if (!add || add.disabled) { buyBox.scrollIntoView({ behavior: 'smooth', block: 'center' }); return; }
                if (buyBox.requestSubmit) buyBox.requestSubmit(add); else add.click();
            });
            syncSticky();
        }

        const fieldsets = Array.from(document.querySelectorAll('.opt'));
        if (!fieldsets.length || !$('#buy')) return done;
        document.documentElement.classList.add('js');

        const select = $('.variant-select');
        const hidden = document.createElement('input');
        hidden.type = 'hidden'; hidden.name = 'variant_id';
        if (select) select.removeAttribute('name');
        $('#buy').appendChild(hidden);
        const setText = (sel, text) => { const el = $(sel); if (el) el.textContent = text; };

        function chosen() {
            const sel = {};
            fieldsets.forEach((fs) => {
                const r = fs.querySelector('input:checked');
                if (r) sel[fs.dataset.option] = r.value;
            });
            return sel;
        }

        function update(fromUser) {
            const sel = chosen();
            const v = variants.find((x) => fieldsets.every((fs) => x.options[fs.dataset.option] === sel[fs.dataset.option]));

            // Mark values that would lead to no / sold-out variant given the other selections
            fieldsets.forEach((fs) => {
                const name = fs.dataset.option;
                const label = fs.querySelector('[data-selected-label]');
                if (label) label.textContent = sel[name] || '';
                fs.querySelectorAll('.pill').forEach((pill) => {
                    const val = pill.querySelector('input').value;
                    const ok = variants.some((x) => x.stock > 0 && x.options[name] === val &&
                        fieldsets.every((o) => o === fs || x.options[o.dataset.option] === sel[o.dataset.option]));
                    pill.classList.toggle('unavailable', !ok);
                });
            });

            const add = $('#add'), stock = $('#stock'), qty = $('#qty');
            if (!v) {
                hidden.value = '';
                document.dispatchEvent(new CustomEvent('lumee:variant', { detail: { id: null } }));
                if (add) { add.disabled = true; add.textContent = t.unavailable; }
                if (stock) { stock.className = 'stock out'; stock.textContent = t.comboUnavailable; }
                syncSticky();
                return;
            }
            hidden.value = v.id;
            setText('#price', fmt.format(v.price / 100));
            const inst = document.getElementById('installments');
            if (inst) {
                const n = Number(inst.dataset.count);
                const ok = v.price > 0 && v.price >= Number(inst.dataset.min);
                inst.hidden = !ok;
                if (ok) inst.textContent = inst.dataset[inst.dataset.interestFree === '1' ? 'free' : 'paid'].replace('__N__', n).replace('__A__', fmt.format(Math.ceil(v.price / n) / 100));
            }
            const onSale = v.compare && v.compare > v.price;
            setText('#was', onSale ? fmt.format(v.compare / 100) : '');
            setText('#save', onSale ? t.save.replace(':percent', Math.round(100 - v.price / v.compare * 100)) : '');
            const low = document.getElementById('lowest');
            if (low) { low.hidden = !(onSale && v.low); if (onSale && v.low) low.textContent = low.dataset.text.replace('__P__', fmt.format(v.low / 100)); }
            if (add) {
                add.disabled = v.stock <= 0;
                add.textContent = v.stock <= 0 ? t.soldOut : v.pre ? t.preorder : t.add;
            }
            if (stock) {
                stock.className = 'stock ' + (v.pre && v.stock > 0 ? 'pre' : v.stock <= 0 ? 'out' : v.stock <= 5 ? 'low' : '');
                stock.textContent = v.pre && v.stock > 0 ? t.preNote : v.stock <= 0 ? '● ' + t.soldOut : v.stock <= 5 ? t.onlyLeft.replace(':count', v.stock) : t.inStock;
            }
            if (qty) {
                qty.max = Math.max(1, Math.min(99, v.stock));
                if (Number(qty.value) > Number(qty.max)) qty.value = qty.max;
            }
            if (v.image) showImage(v.image);
            syncSticky();
            if (fromUser) history.replaceState(null, '', '?variant=' + v.id);
            document.dispatchEvent(new CustomEvent('lumee:variant', { detail: { id: v.id } }));   // in-store availability etc.
        }

        fieldsets.forEach((fs) => fs.addEventListener('change', () => update(true)));
        update(false);
        return done;
    });
        // Sale countdown
    document.querySelectorAll('.countdown[data-ends]').forEach(function (el) {
        const end = Date.parse(el.dataset.ends);
        const pad = (n) => String(n).padStart(2, '0');
        const tick = () => {
            let s = Math.max(0, Math.floor((end - Date.now()) / 1000));
            const d = Math.floor(s / 86400); s %= 86400;
            el.textContent = (d ? d + el.dataset.day + ' ' : '') + pad(Math.floor(s / 3600)) + ':' + pad(Math.floor(s % 3600 / 60)) + ':' + pad(s % 60);
            if (end > Date.now()) setTimeout(tick, 1000);
        };
        tick();
    });
</script>
@endsection
