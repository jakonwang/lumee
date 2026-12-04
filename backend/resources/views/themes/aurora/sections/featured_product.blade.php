{{--
    Featured product: one product up close (the chosen one, else the best seller) — pictures, title, price, option
    picker and "add to bag" (opens the cart drawer when it's on), with an optional description. Nothing is shown when
    the store has no product to feature.
--}}
@php
    $fpProduct = app(\App\Themes\SectionData::class)->featuredProduct(isset($s['featured_product']) ? (int) $s['featured_product'] : null);
@endphp
@if ($fpProduct)
@php
    $fpImages = $fpProduct->images->reject(fn ($i) => $i->isVideo())->values();
    $fpPre = \App\Catalog\Preorders::config($fpProduct)['enabled'];
    $fpOk = fn ($v) => $fpPre || (int) $v->inventory_quantity > 0;
    $fpSel = $fpProduct->variants->first($fpOk) ?? $fpProduct->variants->first();
    $fpHide = app(\App\B2B\B2B::class)->hidePrices();
    $fpUrl = route('store.product', $fpProduct->handle, false);
    $fpId = $section['id'];
@endphp
<section class="section featured-product" data-section-id="{{ $section['id'] }}">
    <div class="wrap fpd {{ ($s['layout'] ?? 'image_left') === 'image_right' ? 'reverse' : '' }}">
        <div class="fpd-media">
            <div class="fpd-main">
                @if ($fpImages->isNotEmpty())
                    <img {{ \App\Media\Img::attrs($fpImages[0]->url(), 'product') }} alt="{{ $fpImages[0]->alt ?: $fpProduct->title }}" loading="lazy" data-fpd-main>
                @else
                    <img class="ph" src="{{ $theme->placeholderUrl() }}" alt="">
                @endif
            </div>
            @if ($fpImages->count() > 1)
                <div class="fpd-thumbs">
                    @foreach ($fpImages->take(6) as $img)
                        <button type="button" class="fpd-thumb" data-src="{{ \App\Media\Img::url($img->url(), 960) }}" aria-label="{{ __('Show image :n', ['n' => $loop->iteration]) }}" aria-current="{{ $loop->first ? 'true' : 'false' }}">
                            <img {{ \App\Media\Img::attrs($img->url(), 'thumb') }} alt="" loading="lazy">
                        </button>
                    @endforeach
                </div>
            @endif
        </div>
        <div class="fpd-info">
            @if (($s['eyebrow'] ?? '') !== '')<div class="eyebrow">{{ $s['eyebrow'] }}</div>@endif
            <h2 class="display fpd-title"><a href="{{ $fpUrl }}">{{ $fpProduct->title }}</a></h2>
            @if ($fpHide)
                <p class="b2b-signin"><a href="/account/login?return={{ urlencode('/products/'.$fpProduct->handle) }}">{{ __('Sign in to see prices and order') }}</a></p>
            @else
                <div class="fpd-price">
                    <span data-fpd-price>{{ $fpSel ? $px->display($fpSel->price) : '' }}</span>
                    @if ($fpSel && $fpSel->compare_at_price > $fpSel->price)<s class="was">{{ $px->display($fpSel->compare_at_price) }}</s>@endif
                </div>
            @endif
            @if (($s['show_description'] ?? true) && $fpProduct->description)
                <div class="fpd-desc">{!! \App\Support\RichText::html($fpProduct->description) !!}</div>
            @endif
            @unless ($fpHide)
                <form method="post" action="/cart/add" class="fpd-form">
                    @csrf
                    @if ($fpProduct->variants->count() > 1)
                        <label class="fpd-label" for="{{ $fpId }}-variant">{{ $fpProduct->options->pluck('name')->implode(' / ') ?: __('Choose an option') }}</label>
                        <select class="field" id="{{ $fpId }}-variant" name="variant_id">
                            @foreach ($fpProduct->variants as $v)
                                <option value="{{ $v->id }}" data-price="{{ $px->display($v->price) }}" @selected($v->id === $fpSel?->id) @disabled(! $fpOk($v))>{{ $v->title }} — {{ $px->display($v->price) }}{{ $fpOk($v) ? '' : ' ('.__('Sold out').')' }}</option>
                            @endforeach
                        </select>
                    @else
                        <input type="hidden" name="variant_id" value="{{ $fpSel?->id }}">
                    @endif
                    <input type="hidden" name="quantity" value="1">
                    <button class="btn" type="submit" @disabled(! $fpSel || ! $fpOk($fpSel))>{{ $fpSel && $fpOk($fpSel) ? (($s['button_label'] ?? '') ?: __('Add to bag')) : __('Sold out') }}</button>
                </form>
            @endunless
            <a class="fpd-more" href="{{ $fpUrl }}">{{ __('View full details') }}</a>
        </div>
    </div>
</section>
@once
@push('head')
<style>
    .fpd { display: grid; grid-template-columns: minmax(0, 1.05fr) minmax(0, 1fr); gap: clamp(28px, 6vw, 88px); align-items: center; }
    .fpd.reverse .fpd-media { order: 2; }
    .fpd-main { aspect-ratio: 4 / 5; border-radius: var(--radius-card); overflow: hidden; background: var(--surface-muted); display: flex; align-items: center; justify-content: center; }
    .fpd-main img { width: 100%; height: 100%; object-fit: cover; display: block; }
    .fpd-main img.ph { width: 40%; height: auto; opacity: .5; }
    .fpd-thumbs { display: flex; gap: 10px; margin-top: 12px; overflow-x: auto; }
    .fpd-thumb { flex: none; width: 64px; aspect-ratio: 4 / 5; padding: 0; border: 1.5px solid transparent; border-radius: 8px; overflow: hidden; background: var(--surface-muted); cursor: pointer; }
    .fpd-thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
    .fpd-thumb[aria-current="true"] { border-color: var(--ink); }
    .fpd-info { display: flex; flex-direction: column; align-items: flex-start; gap: 14px; }
    .fpd-title { margin: 0; font-size: clamp(28px, 3.4vw, 42px); line-height: 1.15; }
    .fpd-price { font-size: 20px; color: var(--rose-gold-700); }
    .fpd-price .was { color: var(--ink-muted); font-size: 15px; margin-inline-start: 8px; }
    .fpd-desc { color: var(--ink-muted); line-height: 1.75; max-width: 520px; }
    .fpd-desc > :first-child { margin-top: 0; } .fpd-desc > :last-child { margin-bottom: 0; }
    .fpd-form { display: grid; gap: 12px; width: 100%; max-width: 420px; }
    .fpd-label { font-size: 13px; }
    .fpd-more { font-size: 13px; text-decoration: underline; text-underline-offset: 3px; color: var(--ink-muted); }
    @media (max-width: 760px) { .fpd { grid-template-columns: 1fr; } .fpd.reverse .fpd-media { order: 0; } }
</style>
@endpush
@push('scripts')
<script>
lumeeSection('.featured-product', function (sec) {
    const main = sec.querySelector('[data-fpd-main]'), thumbs = sec.querySelectorAll('.fpd-thumb');
    thumbs.forEach(function (t) {
        t.addEventListener('click', function () {
            if (main) { main.removeAttribute('srcset'); main.src = t.dataset.src; }
            thumbs.forEach(function (x) { x.setAttribute('aria-current', x === t ? 'true' : 'false'); });
        });
    });
    const select = sec.querySelector('.fpd-form select'), price = sec.querySelector('[data-fpd-price]');
    if (select && price) select.addEventListener('change', function () { price.textContent = select.selectedOptions[0].dataset.price; });
});
</script>
@endpush
@endonce
@endif
