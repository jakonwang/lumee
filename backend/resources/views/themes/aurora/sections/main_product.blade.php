{{--
    Product page › product info: the gallery, then the info blocks in the merchant's order (title, price, variant
    picker, buy buttons, perks, description, custom text, accordions, "complete the look"). Uses the variables
    prepared in product.blade.php. Designs saved before blocks get [title, price, variant picker, buy buttons, perks]
    (App\Themes\ThemeService migration), which renders exactly the original markup: the product description then
    follows the price (and, by CSS order, ends up last), and the variant picker shares the buy form. When the picker
    and the buy buttons are apart, the buy form lives with the buttons and the picker's fields join it with form="buy".
    Gallery layouts: thumbs_below (original), thumbs_left (a vertical thumbnail rail), stacked (every picture stacked
    on computers, the swipe gallery on phones).
    Page layout (page_layout): standard (the original markup, byte for byte) or editorial (class pdp-editorial: a 58 / 42
    split, the gallery column sticky and fitted to the screen, a larger serif title and hairlines between the info blocks;
    phones keep the normal stacked page).
--}}
@php
    // Pictures for the full-screen viewer and the phone swipe gallery (videos stay thumbnails with a play icon)
    $stills = $images->reject(fn ($i) => $i->isVideo())->values();
    $lbList = $stills->map(fn ($i) => ['key' => $i->url(), 'src' => \App\Media\Img::url($i->url(), 1920), 'alt' => $i->alt ?: $product->title])->all();
    $galleryLayout = in_array($s['gallery_layout'] ?? 'thumbs_below', ['thumbs_left', 'stacked'], true) ? $s['gallery_layout'] : 'thumbs_below';
    // Page layout: "editorial" = a wide gallery column that stays in view while the info column scrolls (computers)
    $pdpEditorial = ($s['page_layout'] ?? 'standard') === 'editorial';
    $pdpBlocks = array_values($section['blocks'] ?? []);
    if (! $pdpBlocks && ! array_key_exists('blocks', $section)) {
        // Rendered without blocks (e.g. a theme package from before): the original product info
        foreach (['title', 'price', 'variant_picker', 'buy_buttons', 'perks'] as $t) {
            $pdpBlocks[] = ['id' => $t.'-1', 'type' => $t, 'enabled' => true, 'settings' => []];
        }
    }
    // The variant picker and the buy buttons are always there (one each)
    foreach (['variant_picker', 'buy_buttons'] as $t) {
        if (! collect($pdpBlocks)->contains('type', $t)) {
            $pdpBlocks[] = ['id' => $t.'-1', 'type' => $t, 'enabled' => true, 'settings' => []];
        }
    }
    $pdpTypes = array_column($pdpBlocks, 'type');
    $vpAt = array_search('variant_picker', $pdpTypes, true);
    $bbAt = array_search('buy_buttons', $pdpTypes, true);
    $formJoined = $bbAt === $vpAt + 1;   // picker right before the buttons: one form around both (the original markup)
    $fa = $formJoined ? '' : ' form="buy"';
    $hasDescBlock = in_array('description', $pdpTypes, true);
    $descAfter = in_array('price', $pdpTypes, true) ? 'price' : null;   // no description block: it follows the price
    $b2b = app(\App\B2B\B2B::class);
    $hidePrices = $b2b->hidePrices();
    $rules = $selected && $b2b->isBusiness() ? app(\App\Pricing\PriceLists::class)->rules($selected->id) : null;
@endphp
<div class="wrap pdp{{ $galleryLayout !== 'thumbs_below' ? ' gl-'.$galleryLayout : '' }}{{ $pdpEditorial ? ' pdp-editorial' : '' }}" data-section-id="{{ $section['id'] ?? 'main' }}">
    <div class="gallery">
        <div class="main-img {{ $mainImage ? 'zoomable' : '' }}" id="main-box">
            @if ($mainImage)
                <img id="main-img" {{ \App\Media\Img::attrs($mainImage->url(), 'product') }} data-key="{{ $mainImage->url() }}" alt="{{ $mainImage->alt ?: $product->title }}" fetchpriority="high">
                <button type="button" class="zoom-btn" data-open-lb aria-label="{{ __('Enlarge image') }}" title="{{ __('Enlarge image') }}">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="M16 16l4.5 4.5M11 8.5v5M8.5 11h5"/></svg>
                </button>
            @else
                <img class="ph" src="{{ $theme->placeholderUrl() }}" alt="">
            @endif
        </div>
        @if ($stills->count() > 1)
            {{-- Phones: swipe through the pictures (scroll snap); tap one to open the viewer --}}
            <div class="m-track" id="m-track" aria-label="{{ __('Product images') }}">
                @foreach ($stills as $img)
                    <img {{ \App\Media\Img::attrs($img->url(), 'product') }} data-key="{{ $img->url() }}" data-index="{{ $loop->index }}" alt="{{ $img->alt ?: $product->title }}" @if (! $loop->first) loading="lazy" @endif>
                @endforeach
            </div>
            <div class="m-dots" aria-hidden="true">@foreach ($stills as $img)<span @if ($loop->first) class="on" @endif></span>@endforeach</div>
            @if ($galleryLayout === 'stacked')
                {{-- Computers: every picture stacked; a click opens the full-screen viewer at that picture --}}
                <div class="g-stack">
                    @foreach ($stills as $img)
                        <button type="button" data-lb-key="{{ $img->url() }}" aria-label="{{ __('Enlarge image') }}"><img {{ \App\Media\Img::attrs($img->url(), 'product') }} alt="{{ $img->alt ?: $product->title }}" @if (! $loop->first) loading="lazy" @endif></button>
                    @endforeach
                </div>
            @endif
        @endif
        @if ($images->count() > 1)
            <div class="thumbs" role="list">
                @foreach ($images as $img)
                    @if ($img->isVideo())
                        @if ($embed = $img->embedUrl())
                            <button type="button" class="thumb thumb-video" role="listitem" data-image-id="{{ $img->id }}" data-video="{{ $embed }}"
                                    aria-label="{{ $img->alt ?: __('Play video') }}" aria-current="false">
                                <img {{ \App\Media\Img::attrs($img->url(), 'thumb') }} alt="" loading="lazy">
                                <span class="play" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="currentColor"><path d="M8 5.5v13l11-6.5z"/></svg></span>
                            </button>
                        @endif
                        @continue
                    @endif
                    <button type="button" class="thumb" role="listitem" data-image-id="{{ $img->id }}" data-src="{{ $img->url() }}" data-main="{{ \App\Media\Img::url($img->url(), 960) }}" data-srcset="{{ \App\Media\Img::path($img->url()) ? collect(\App\Media\Img::PRESETS['product'][0])->map(fn ($w) => \App\Media\Img::url($img->url(), $w).' '.$w.'w')->implode(', ') : '' }}"
                            aria-label="{{ __('Show image :n', ['n' => $loop->iteration]) }}" aria-current="{{ $img->id === $mainImage?->id ? 'true' : 'false' }}">
                        <img {{ \App\Media\Img::attrs($img->url(), 'thumb') }} alt="" loading="lazy">
                    </button>
                @endforeach
            </div>
        @endif
    </div>

    @if ($lbList)
        {{-- Full-screen viewer: arrows / swipe to move, scroll / pinch / double-tap to zoom, drag to pan, Esc to close --}}
        <dialog class="lb" id="lb" aria-label="{{ __('Product images') }}" data-images='@json($lbList)'>
            <div class="lb-stage"><img class="lb-img" alt="" draggable="false"></div>
            <button type="button" class="lb-close" aria-label="{{ __('Close') }}">&times;</button>
            @if (count($lbList) > 1)
                <button type="button" class="lb-nav lb-prev" aria-label="{{ __('Previous image') }}">&#8249;</button>
                <button type="button" class="lb-nav lb-next" aria-label="{{ __('Next image') }}">&#8250;</button>
            @endif
            <div class="lb-count" aria-live="polite"></div>
        </dialog>
    @endif

    <div>
        @foreach ($pdpBlocks as $blk)
        @switch($blk['type'])
        @case('title')
        @php
            $pdpLine = $product->relationLoaded('line') && $product->line?->published ? $product->line : null;
        @endphp
        @if ($blk['settings']['show_eyebrow'] ?? true)
        @if ($pdpLine)
            <a class="eyebrow pdp-line" data-block-id="{{ $blk['id'] }}" href="{{ $pdpLine->url() }}">{{ $pdpLine->parent?->published ? $pdpLine->parent->title.' · ' : '' }}{{ $pdpLine->title }}</a>
        @else
            <div class="eyebrow" data-block-id="{{ $blk['id'] }}">{{ $product->product_type ?: $store->name }}</div>
        @endif
        @endif
        {{-- A long marketplace-style title ("Name – 925 Silver … | Style") is kept whole for search, with the part
             after the first dash marked up so themes can set it as a quiet subtitle --}}
        @php
            [$pdpT1, $pdpT2] = array_pad(preg_split('/\s+[–—|]\s+/u', $product->title, 2), 2, null);
        @endphp
        <h1 class="display" data-block-id="{{ $blk['id'] }}">@if ($pdpT2 !== null && $pdpT1 !== '')<span class="t-main">{{ $pdpT1 }}</span><span class="t-sep"> – </span><span class="t-sub">{{ str_replace(' | ', ' · ', $pdpT2) }}</span>@else{{ $product->title }}@endif</h1>
        @if (($blk['settings']['show_rating'] ?? true) && ($reviewSettings['enabled'] ?? false) && $product->rating_count)
            <a href="#reviews" class="pdp-rating" data-block-id="{{ $blk['id'] }}">{{ str_repeat('★', (int) round($product->rating_avg)).str_repeat('☆', 5 - (int) round($product->rating_avg)) }} <span>{{ number_format($product->rating_avg, 1) }} · {{ trans_choice(':count review|:count reviews', $product->rating_count, ['count' => $product->rating_count]) }}</span></a>
        @endif
        @break

        @case('price')
        @if ($hidePrices)
            <p class="b2b-signin" data-block-id="{{ $blk['id'] }}"><a href="/account/login?return={{ urlencode('/products/'.$product->handle) }}">{{ __('Sign in to see prices and order') }}</a></p>
        @endif
        <div class="price" data-block-id="{{ $blk['id'] }}" @if ($hidePrices) hidden @endif>
            <span id="price">{{ $m($selected?->price) }}</span>
            <span class="was" id="was">{{ $selected?->compare_at_price > $selected?->price ? $m($selected->compare_at_price) : '' }}</span>
            <span class="save" id="save">{{ $selected?->compare_at_price > $selected?->price ? __('Save :percent%', ['percent' => round(100 - $selected->price / $selected->compare_at_price * 100)]) : '' }}</span>
        </div>
        @if (isset($lowest) && $lowest && ! $hidePrices)
            {{-- EU: lowest price of the 30 days before the discount (Omnibus directive) --}}
            @php $low = $selected ? ($lowest[$selected->id] ?? null) : null; @endphp
            <p class="lowest" id="lowest" data-block-id="{{ $blk['id'] }}" data-text="{{ __('Lowest price in the 30 days before the discount: :price', ['price' => '__P__']) }}" @if (! $low || ! ($selected->compare_at_price > $selected->price)) hidden @endif>{{ $low ? __('Lowest price in the 30 days before the discount: :price', ['price' => $m($low)]) : '' }}</p>
        @endif
        @php
            $installments = \App\Payments\Installments::settings();
            $offer = $selected && ! $hidePrices ? \App\Payments\Installments::offer((int) $selected->price) : null;
        @endphp
        @if ($installments && ! $hidePrices)
            {{-- Card installments (MSI / parcelamento): updated when the variant changes --}}
            <p class="installments" id="installments" data-block-id="{{ $blk['id'] }}" data-count="{{ $installments['months'] }}" data-min="{{ $installments['min'] }}"
               data-free="{{ __('or :count interest-free installments of :amount', ['count' => '__N__', 'amount' => '__A__']) }}"
               data-paid="{{ __('or :count installments of :amount', ['count' => '__N__', 'amount' => '__A__']) }}"
               data-interest-free="{{ $installments['interest_free'] ? '1' : '0' }}" @if (! $offer) hidden @endif>
                @if ($offer){{ $offer['interest_free'] ? __('or :count interest-free installments of :amount', ['count' => $offer['count'], 'amount' => $m($offer['each'])]) : __('or :count installments of :amount', ['count' => $offer['count'], 'amount' => $m($offer['each'])]) }}@endif
            </p>
            @push('head')
            <style>.installments { margin: -4px 0 12px; font-size: 14px; color: var(--ink-muted); }</style>
            @endpush
        @endif
        @php
            $sale = $selected ? app(\App\Promotions\Promotions::class)->saleFor($product->id, (int) $selected->getRawOriginal('price')) : null;
        @endphp
        @if ($sale)
            <div class="sale-banner" data-block-id="{{ $blk['id'] }}">
                <strong>{{ $sale->title }}</strong>
                @if ($sale->ends_at && ($sale->config['countdown'] ?? false))
                    · {{ __('Ends in') }} <span class="countdown" data-ends="{{ $sale->ends_at->toIso8601String() }}" data-day="{{ __('d') }}">{{ $sale->ends_at->diffForHumans(null, true) }}</span>
                @endif
            </div>
        @endif
        @break

        @case('variant_picker')
        @if ($formJoined)
        <form method="post" action="/cart/add" class="buy" id="buy" data-block-id="{{ $pdpBlocks[$bbAt]['id'] }}">
            @csrf
        @endif
            @if ($multi)
                @php
                    // Colour option with variant pictures → round picture swatches (App\Catalog\Swatches)
                    $swatches = \App\Catalog\Swatches::forProduct($product);
                @endphp
                @foreach ($product->options as $opt)
                    @php
                        $optSwatches = $swatches && $swatches['option'] === $opt->name ? $swatches['images'] : [];
                    @endphp
                    <fieldset data-block-id="{{ $blk['id'] }}" class="opt {{ $optSwatches ? 'opt-swatch' : '' }}" data-option="{{ $opt->name }}">
                        <legend>{{ $opt->name }}<span data-selected-label>{{ $selected?->options[$opt->name] ?? '' }}</span></legend>
                        <div class="pills">
                            @foreach ($opt->values as $val)
                                @if (isset($optSwatches[$val]))
                                <label class="pill swatch" title="{{ $val }}">
                                    <input{!! $fa !!} type="radio" name="opt_{{ $loop->parent->index }}" value="{{ $val }}" @checked(($selected?->options[$opt->name] ?? null) === $val)>
                                    <span><img src="{{ $optSwatches[$val]['thumb'] }}" alt="{{ $val }}" width="44" height="44" loading="lazy"></span>
                                </label>
                                @continue
                                @endif
                                <label class="pill">
                                    <input{!! $fa !!} type="radio" name="opt_{{ $loop->parent->index }}" value="{{ $val }}" @checked(($selected?->options[$opt->name] ?? null) === $val)>
                                    <span>{{ $val }}@if ($sizeOption === $opt->name && $sizeSystem && ($local = \App\Catalog\SizeCharts::convert($product->size_chart, $val, $sizeSystem)))<small class="local-size"> · {{ $sizeSystem }} {{ $local }}</small>@endif</span>
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                @endforeach
                @if ($sizeGuide)
                    {{-- Size guide: the US sizes this product comes in, in every system (the shopper's first) --}}
                    <details class="size-guide" data-block-id="{{ $blk['id'] }}">
                        <summary>{{ __('Size guide') }}</summary>
                        <table>
                            <thead><tr>@foreach ($sizeGuide['systems'] as $sys)<th>{{ $sys }}</th>@endforeach</tr></thead>
                            <tbody>@foreach ($sizeGuide['rows'] as $row)<tr>@foreach ($sizeGuide['systems'] as $sys)<td>{{ $row[$sys] }}</td>@endforeach</tr>@endforeach</tbody>
                        </table>
                        <p>{{ __('Standard conversions — sizes can vary slightly between makers.') }}</p>
                    </details>
                    <style>
                        .size-guide { margin: 4px 0 14px; font-size: 14px; }
                        .size-guide summary { cursor: pointer; color: var(--ink-muted); text-decoration: underline; }
                        .size-guide table { border-collapse: collapse; margin-top: 8px; width: 100%; max-width: 420px; }
                        .size-guide th, .size-guide td { border: 1px solid var(--border); padding: 4px 8px; text-align: center; }
                        .size-guide th { background: var(--surface-muted, #f6f6f6); font-weight: 600; }
                        .size-guide p { font-size: 12px; color: var(--ink-muted); margin: 6px 0 0; }
                        .local-size { opacity: .7; }
                    </style>
                @endif
                {{-- No-JS fallback; hidden once JS takes over --}}
                <select{!! $fa !!} name="variant_id" class="field variant-select" data-block-id="{{ $blk['id'] }}" aria-label="{{ __('Choose an option') }}">
                    @foreach ($variants as $v)
                        <option value="{{ $v->id }}" @selected($v->id === $selected?->id) @disabled($sellable($v) <= 0)>
                            {{ $v->title }} — {{ $m($v->price) }}{{ $isPre($v) ? ' ('.__('Pre-order').')' : ($v->inventory_quantity <= 0 ? ' ('.__('Sold out').')' : '') }}
                        </option>
                    @endforeach
                </select>
            @else
                <input{!! $fa !!} type="hidden" name="variant_id" value="{{ $selected?->id }}" data-block-id="{{ $blk['id'] }}">
            @endif

            @php
                $sub = \App\Subscriptions\Plans::config($product);
            @endphp
            @if ($sub['enabled'])
                <fieldset class="purchase-options" data-block-id="{{ $blk['id'] }}">
                    <legend class="sr">{{ __('Purchase options') }}</legend>
                    @unless ($sub['only'])
                        <label class="po"><input{!! $fa !!} type="radio" name="plan" value="" checked> <span>{{ __('One-time purchase') }}</span></label>
                    @endunless
                    @foreach ($sub['intervals'] as $i => $plan)
                        <label class="po"><input{!! $fa !!} type="radio" name="plan" value="{{ $plan }}" @checked($sub['only'] && $i === 0)>
                            <span>{{ \App\Subscriptions\Plans::label($plan) }}@if ($sub['discount'] > 0) <strong class="save">{{ __('Save :percent%', ['percent' => rtrim(rtrim(number_format($sub['discount'], 2), '0'), '.')]) }}</strong>@endif</span></label>
                    @endforeach
                    <p class="po-note">{{ __('Subscriptions renew automatically. Skip, pause or cancel any time.') }}</p>
                </fieldset>
                @once
                @push('head')
                <style>
                    .purchase-options { border: 1px solid var(--border); border-radius: var(--radius-card, 12px); padding: 8px 14px; margin: 16px 0; display: grid; gap: 2px; }
                    .po { display: flex; align-items: center; gap: 10px; padding: 8px 0; cursor: pointer; font-size: 15px; }
                    .po + .po { border-top: 1px solid var(--border); }
                    .po .save { color: var(--rose-gold-600, var(--rose-gold-500)); font-weight: 600; margin-inline-start: 6px; }
                    .po-note { margin: 4px 0 6px; font-size: 13px; color: var(--ink-muted); }
                    .line-meta.plan { color: var(--rose-gold-600, var(--rose-gold-500)); }
                </style>
                @endpush
                @endonce
            @endif

            @if ($product->is_gift_card)
                {{-- Gift card for someone else: we email it to them with the buyer's message --}}
                <details class="gift-to" data-block-id="{{ $blk['id'] }}" @if (old('gift.email')) open @endif>
                    <summary>{{ __('Send it to someone as a gift') }}</summary>
                    <div class="gift-fields">
                        <input{!! $fa !!} class="field" type="email" name="gift[email]" value="{{ old('gift.email') }}" maxlength="255" placeholder="{{ __('Recipient email') }}" aria-label="{{ __('Recipient email') }}">
                        <input{!! $fa !!} class="field" name="gift[name]" value="{{ old('gift.name') }}" maxlength="100" placeholder="{{ __('Recipient name (optional)') }}" aria-label="{{ __('Recipient name (optional)') }}">
                        <textarea{!! $fa !!} class="field" name="gift[message]" maxlength="500" rows="3" placeholder="{{ __('Message (optional)') }}" aria-label="{{ __('Message (optional)') }}">{{ old('gift.message') }}</textarea>
                        <p class="gift-note">{{ __('We email the gift card to them once your order is paid. Leave this empty to receive it yourself.') }}</p>
                    </div>
                </details>
                @push('head')
                <style>
                    .gift-to { border: 1px solid var(--border); border-radius: var(--radius-card, 12px); padding: 10px 14px; margin: 16px 0; }
                    .gift-to summary { cursor: pointer; font-size: 15px; }
                    .gift-fields { display: grid; gap: 8px; margin-top: 10px; }
                    .gift-fields .field { width: 100%; box-sizing: border-box; padding: 10px 12px; border: 1px solid var(--border); border-radius: 8px; font: inherit; background: transparent; color: inherit; }
                    .gift-note { margin: 0; font-size: 13px; color: var(--ink-muted); }
                </style>
                @endpush
            @endif
        @break

        @case('buy_buttons')
        @unless ($formJoined)
        <form method="post" action="/cart/add" class="buy" id="buy" data-block-id="{{ $blk['id'] }}">
            @csrf
        @endunless

            @php
                $stock = $selected ? $sellable($selected) : 0;
                $selPre = $selected && $isPre($selected);
            @endphp
            <div id="stock" data-block-id="{{ $blk['id'] }}" class="stock {{ $selPre ? 'pre' : ($stock <= 0 ? 'out' : ($stock <= 5 ? 'low' : '')) }}">
                @if ($selPre)● {{ $preNote }}@if ($pre['note']) · {{ $pre['note'] }}@endif
                @else{{ $stock <= 0 ? '● '.__('Sold out') : ($stock <= 5 ? '● '.__('Only :count left', ['count' => $stock]) : '● '.__('In stock, ready to ship')) }}@endif
            </div>

            @if ($rules && ($rules['tiers'] || $rules['min'] > 1 || $rules['step'] > 1))
                <div class="b2b-rules" data-block-id="{{ $blk['id'] }}">
                    @if ($rules['min'] > 1 || $rules['step'] > 1)
                        <div>{{ $rules['min'] > 1 ? __('Minimum order: :count', ['count' => $rules['min']]) : '' }}{{ $rules['min'] > 1 && $rules['step'] > 1 ? ' · ' : '' }}{{ $rules['step'] > 1 ? __('Sold in multiples of :count', ['count' => $rules['step']]) : '' }}</div>
                    @endif
                    @if ($rules['tiers'])
                        <table>
                            <thead><tr><th>{{ __('Quantity') }}</th><th>{{ __('Price each') }}</th></tr></thead>
                            <tbody>
                                <tr><td>{{ $rules['min'] }}+</td><td>{{ $m($selected->price) }}</td></tr>
                                @foreach ($rules['tiers'] as $tier)
                                    <tr><td>{{ $tier['min'] }}+</td><td>{{ $m(min($tier['price'], $selected->price)) }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </div>
            @endif

            @if ($hidePrices)
                <a class="btn" data-block-id="{{ $blk['id'] }}" href="/account/login?return={{ urlencode('/products/'.$product->handle) }}">{{ __('Sign in to order') }}</a>
            @else
            <div class="buy-row" data-block-id="{{ $blk['id'] }}">
                <input class="field qty" id="qty" type="number" name="quantity" value="{{ $rules['min'] ?? 1 }}" min="{{ $rules['min'] ?? 1 }}" step="{{ $rules['step'] ?? 1 }}"
                    max="{{ max(1, $rules ? $stock : min(99, $stock)) }}" aria-label="{{ __('Quantity') }}">
                <button class="btn" id="add" type="submit" @disabled($stock <= 0)>{{ $stock <= 0 ? __('Sold out') : ($selPre ? __('Pre-order') : __('Add to bag')) }}</button>
                <button type="button" class="wish-btn" data-wish="{{ $product->handle }}" aria-pressed="false" aria-label="{{ __('Save to wishlist') }}" title="{{ __('Save to wishlist') }}">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M12 20s-7-4.4-9.2-9A5 5 0 0 1 12 6a5 5 0 0 1 9.2 5C19 15.6 12 20 12 20Z"/></svg>
                </button>
            </div>
            @endif
        </form>
        @php
            $soldOutVariants = $product->variants->filter(fn ($v) => $sellable($v) <= 0);
        @endphp
        @if ($soldOutVariants->isNotEmpty() && ! ($hidePrices ?? false))
            <form method="post" action="/products/{{ $product->handle }}/notify" class="notify-me" id="notify" data-block-id="{{ $blk['id'] }}">
                @csrf
                @if (session('notify_status'))
                    <p class="notify-ok" role="status">✓ {{ session('notify_status') }}</p>
                @else
                    <p class="notify-title">{{ $soldOutVariants->count() === $product->variants->count() ? __('Sold out — get an email when it’s back') : __('Option sold out? Get an email when it’s back') }}</p>
                    @if ($soldOutVariants->count() > 1 || $product->variants->count() > 1)
                        <select class="field" name="variant_id" aria-label="{{ __('Choose an option') }}">
                            @foreach ($soldOutVariants as $v)<option value="{{ $v->id }}" @selected($v->id === $selected?->id)>{{ $v->title }}</option>@endforeach
                        </select>
                    @else
                        <input type="hidden" name="variant_id" value="{{ $soldOutVariants->first()->id }}">
                    @endif
                    <div class="notify-row">
                        <input class="field" type="email" name="email" required placeholder="{{ __('Your email') }}" value="{{ \App\Customers\CustomerSession::user()?->email }}" aria-label="{{ __('Your email') }}">
                        <button class="btn btn-ghost" type="submit">{{ __('Notify me') }}</button>
                    </div>
                    @error('email')<p class="notify-err">{{ $message }}</p>@enderror
                @endif
            </form>
        @endif
        @once
        @push('head')
        <style>
            .notify-me { margin: 16px 0; padding: 14px; border: 1px dashed var(--border); border-radius: var(--radius-card, 12px); display: grid; gap: 8px; }
            .notify-title { margin: 0; font-size: 14px; }
            .notify-row { display: flex; gap: 8px; }
            .notify-row .field { flex: 1; }
            .notify-ok { margin: 0; color: var(--rose-gold-600, var(--rose-gold-500)); font-size: 14px; }
            .notify-err { margin: 0; color: #B42318; font-size: 13px; }
            .b2b-signin { margin: 8px 0 16px; font-size: 16px; }
            .b2b-rules { margin: 14px 0; padding: 12px 14px; border: 1px solid var(--border); border-radius: var(--radius-card, 12px); font-size: 14px; display: grid; gap: 8px; }
            .b2b-rules table { width: 100%; border-collapse: collapse; }
            .b2b-rules th, .b2b-rules td { text-align: start; padding: 4px 0; border-bottom: 1px solid var(--border); }
            .b2b-rules th { font-weight: 500; color: var(--ink-muted); font-size: 13px; }
        </style>
        @endpush
        @endonce

        {{-- Pick up in store: availability of the chosen option at this site's shops (fetched per variant) --}}
        @include($theme->view('partials.store-availability'))

        @if (! $hidePrices && $selected)
            {{-- Phones: a buy bar fixed at the bottom once the buy box scrolls away (mirrors the chosen option, price and button) --}}
            <div class="sticky-buy" id="sticky-buy" data-block-id="{{ $blk['id'] }}" aria-hidden="true">
                @if ($mainImage)<img src="{{ \App\Media\Img::url($mainImage->url(), 160) }}" alt="" width="44" height="55" class="sb-img">@endif
                <div class="sb-info">
                    <div class="sb-title">{{ $product->title }}</div>
                    <div class="sb-price" id="sb-price">{{ $m($selected->price) }}</div>
                </div>
                <button type="button" class="btn sb-add" id="sb-add" tabindex="-1" @disabled($stock <= 0)>{{ $stock <= 0 ? __('Sold out') : ($selPre ? __('Pre-order') : __('Add to bag')) }}</button>
            </div>
        @endif
        @break

        @case('perks')
        @if ($theme->perks())
            <div class="perks" data-block-id="{{ $blk['id'] }}">
                @foreach ($theme->perks() as $perk)
                    <div>✦ {{ $perk }}</div>
                @endforeach
            </div>
        @endif
        @break

        @case('description')
        @if ($product->description)
            <div class="desc in-place" data-block-id="{{ $blk['id'] }}">{!! \App\Support\RichText::html($product->description) !!}</div>
        @endif
        @break

        @case('custom_text')
        @if (trim(strip_tags((string) ($blk['settings']['text'] ?? ''), '<img>')) !== '')
            {{-- Rich text, sanitized by App\Support\SafeHtml when saved and when read --}}
            <div class="pdp-text{{ ($blk['settings']['style'] ?? 'plain') === 'boxed' ? ' boxed' : '' }}" data-block-id="{{ $blk['id'] }}">{!! $blk['settings']['text'] !!}</div>
        @endif
        @break

        @case('accordion')
        @php
            $accBody = ($blk['settings']['source'] ?? 'custom') === 'description'
                ? ($product->description ? \App\Support\RichText::html($product->description) : '')
                : (string) ($blk['settings']['content'] ?? '');
        @endphp
        @if (trim((string) ($blk['settings']['heading'] ?? '')) !== '' && trim(strip_tags($accBody)) !== '')
            <details class="pdp-acc" data-block-id="{{ $blk['id'] }}" @if ($blk['settings']['open'] ?? false) open @endif>
                <summary>{{ $blk['settings']['heading'] }}<span class="faq-icon" aria-hidden="true"></span></summary>
                <div class="pdp-acc-body">{!! $accBody !!}</div>
            </details>
        @endif
        @break

        @case('complementary')
        @php($cmpItems = app(\App\Themes\SectionData::class)->complementary($product, (int) ($blk['settings']['limit'] ?? 3)))
        @if ($cmpItems->isNotEmpty())
            <div class="pdp-cmp" data-block-id="{{ $blk['id'] }}">
                @if (($blk['settings']['heading'] ?? '') !== '')<h2 class="pdp-cmp-h">{{ $blk['settings']['heading'] }}</h2>@endif
                <ul role="list">
                    @foreach ($cmpItems as $cp)
                        @php($cpMin = $cp->variants->min('price'))
                        <li class="cmp-row">
                            <a class="cmp-link" href="{{ route('store.product', $cp->handle, false) }}">
                                <span class="cmp-img">@if ($cp->featured_image)<img {{ \App\Media\Img::attrs($cp->featured_image, 'thumb') }} alt="{{ $cp->title }}" loading="lazy">@else<img class="ph" src="{{ $theme->placeholderUrl() }}" alt="">@endif</span>
                                <span class="cmp-info"><span class="cmp-title">{{ $cp->title }}</span>@unless ($hidePrices)<span class="cmp-price">{{ $cp->variants->max('price') > $cpMin ? __('From :price', ['price' => $m($cpMin)]) : $m($cpMin) }}</span>@endunless</span>
                            </a>
                            @include($theme->view('partials.quick-add'), ['qaProduct' => $cp, 'qaCompact' => true])
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
        @break
        @endswitch

        @if ($descAfter === $blk['type'] && ! $hasDescBlock)

        @if ($product->description)
            <div class="desc">{!! \App\Support\RichText::html($product->description) !!}</div>
        @endif
        @endif
        @endforeach
        @if (! $descAfter && ! $hasDescBlock && $product->description)
            <div class="desc">{!! \App\Support\RichText::html($product->description) !!}</div>
        @endif
    </div>
</div>

@once
@push('head')
<style>
    /* Description placed by its own block stays where the merchant put it */
    .pdp > div:not(.gallery) > .desc.in-place { order: 0; margin: 20px 0; }
    .pdp-text { margin: 16px 0 18px; font-size: 14.5px; line-height: 1.75; color: var(--ink-muted); }
    .pdp-text > :first-child { margin-top: 0; } .pdp-text > :last-child { margin-bottom: 0; }
    .pdp-text a, .pdp-acc-body a { color: var(--ink); text-decoration: underline; }
    .pdp-text.boxed { padding: 14px 16px; border: 1px solid var(--border); border-radius: var(--radius-card, 12px); background: var(--surface-muted); }
    .pdp-acc { border-bottom: 1px solid var(--border); }
    .pdp-acc:not(.pdp-acc + .pdp-acc) { border-top: 1px solid var(--border); margin-top: 18px; }
    .pdp-acc summary { list-style: none; cursor: pointer; display: flex; justify-content: space-between; align-items: center; gap: 16px; padding: 16px 0; font-size: 13px; letter-spacing: .12em; text-transform: uppercase; }
    .pdp-acc summary::-webkit-details-marker { display: none; }
    .pdp-acc .faq-icon { position: relative; width: 12px; height: 12px; flex: none; }
    .pdp-acc .faq-icon::before, .pdp-acc .faq-icon::after { content: ''; position: absolute; left: 0; top: 5px; width: 12px; height: 1.5px; background: currentColor; transition: transform .2s; }
    .pdp-acc .faq-icon::after { transform: rotate(90deg); }
    .pdp-acc[open] .faq-icon::after { transform: rotate(0); }
    .pdp-acc-body { padding: 0 0 18px; font-size: 14.5px; line-height: 1.75; color: var(--ink-muted); }
    .pdp-acc-body > :first-child { margin-top: 0; }
    .pdp-cmp { margin: 24px 0 8px; }
    .pdp-cmp-h { font-size: 12px; letter-spacing: .16em; text-transform: uppercase; font-weight: 600; margin: 0 0 12px; font-family: var(--font-body); }
    .pdp-cmp ul { list-style: none; margin: 0; padding: 0; display: grid; gap: 10px; }
    .cmp-row { display: flex; align-items: center; gap: 12px; padding: 8px; border: 1px solid var(--border); border-radius: var(--radius-card, 12px); }
    .cmp-link { display: flex; align-items: center; gap: 12px; flex: 1; min-width: 0; }
    .cmp-img { flex: none; width: 56px; aspect-ratio: 4 / 5; border-radius: 8px; overflow: hidden; background: var(--surface-muted); display: flex; align-items: center; justify-content: center; }
    .cmp-img img { width: 100%; height: 100%; object-fit: cover; display: block; }
    .cmp-img img.ph { width: 50%; height: auto; opacity: .5; }
    .cmp-info { display: grid; gap: 2px; min-width: 0; }
    .cmp-title { font-size: 14px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .cmp-price { font-size: 13px; color: var(--rose-gold-700); }
    .cmp-link:hover .cmp-title { text-decoration: underline; text-underline-offset: 3px; }

    /* Gallery: vertical thumbnail rail beside the picture (computers) */
    @media (min-width: 861px) {
        .pdp.gl-thumbs_left .gallery { display: grid; grid-template-columns: 76px minmax(0, 1fr); gap: 12px; align-items: start; }
        .pdp.gl-thumbs_left .gallery > .main-img { grid-column: 2; grid-row: 1; }
        .pdp.gl-thumbs_left .gallery > .thumbs { grid-column: 1; grid-row: 1; flex-direction: column; margin-top: 0; overflow-x: hidden; overflow-y: auto; max-height: min(calc(100vh - 140px), 760px); padding: 0 2px 0 0; position: sticky; top: 96px; }
        .pdp.gl-thumbs_left .thumb { width: 100%; }
        /* Stacked: every picture one under the other; the buy box stays in view */
        .pdp.gl-stacked .gallery { position: static; }
        .pdp.gl-stacked .gallery:has(.g-stack) > .main-img, .pdp.gl-stacked .gallery:has(.g-stack) > .thumbs .thumb:not(.thumb-video) { display: none; }
        .pdp.gl-stacked .gallery:has(.main-img iframe) > .main-img { display: flex; }
        .pdp.gl-stacked > div:not(.gallery) { position: sticky; top: 96px; }
        .g-stack { display: grid; gap: 12px; }
        .g-stack button { padding: 0; border: 0; background: var(--surface-muted); border-radius: var(--radius-card); overflow: hidden; cursor: zoom-in; display: block; width: 100%; }
        .g-stack img { width: 100%; height: auto; aspect-ratio: 4 / 5; object-fit: cover; display: block; }
    }
    @media (max-width: 860px) { .g-stack { display: none; } }
</style>
@endpush
@endonce
@if ($pdpEditorial)
@once
@push('head')
<style>
    /* Editorial product page (page_layout = editorial): computers only, phones keep the stacked page */
    @media (min-width: 861px) {
        .pdp.pdp-editorial { grid-template-columns: minmax(0, 58fr) minmax(0, 42fr); gap: clamp(40px, 5.5vw, 96px); padding-block: 40px 96px; }
        .pdp.pdp-editorial:not(.gl-stacked) .gallery { position: sticky; top: calc(var(--header-h, 72px) + 16px); display: flex; flex-direction: column; max-height: calc(100vh - var(--header-h, 72px) - 32px); }
        .pdp.pdp-editorial:not(.gl-stacked) .gallery > .main-img { flex: 1 1 auto; min-height: 0; aspect-ratio: auto; height: min(calc((100vw - 120px) * .58 * 1.25), calc(100vh - var(--header-h, 72px) - 32px - 104px)); }
        .pdp.pdp-editorial:not(.gl-stacked):not(:has(.thumbs)) .gallery > .main-img { height: min(calc((100vw - 120px) * .58 * 1.25), calc(100vh - var(--header-h, 72px) - 32px)); }
        .pdp.pdp-editorial:not(.gl-stacked) .gallery > .thumbs { flex: none; }
        .pdp.pdp-editorial.gl-thumbs_left .gallery { display: grid; max-height: none; }
        .pdp.pdp-editorial.gl-thumbs_left .gallery > .main-img { height: calc(100vh - var(--header-h, 72px) - 32px); }
        .pdp.pdp-editorial > div:not(.gallery) { padding-top: clamp(8px, 2vw, 32px); }
        .pdp.pdp-editorial h1.display { font-family: var(--font-heading); font-size: clamp(34px, 3.6vw, 56px); line-height: 1.06; font-weight: 400; letter-spacing: -.01em; margin-bottom: 18px; }
        .pdp.pdp-editorial .price { font-size: 18px; }
        .pdp.pdp-editorial :is(.perks, .desc, .pdp-text, .pdp-cmp, .notify-me) { margin-top: 28px; }
        .pdp.pdp-editorial :is(.perks, .desc, .pdp-cmp) { border-top: 1px solid var(--color-border); padding-top: 28px; }
        .pdp.pdp-editorial .buy { margin-top: 8px; }
        .pdp.pdp-editorial .pdp-acc summary { padding-block: 20px; }
        .pdp.pdp-editorial .pdp-acc-body { padding-bottom: 24px; max-width: 60ch; }
        .pdp.pdp-editorial .desc, .pdp.pdp-editorial .pdp-text { line-height: 1.85; max-width: 60ch; }
    }
</style>
@endpush
@endonce
@endif
