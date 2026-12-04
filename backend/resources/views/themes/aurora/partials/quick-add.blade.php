{{--
    Quick add (theme settings › product cards › quick add).
    - On a card ($qaProduct, optional $qaCompact): a button. One option in stock → added straight away (POST /cart/add as
      JSON), then the cart drawer opens (or a short "added" note links to the bag when the drawer is off). Several
      options → a dialog with the option picker, loaded from /products/{handle}/quick-add. No button when prices are
      hidden (B2B) or the product is sold out.
    - $qaModal: the dialog's content (that fragment).
--}}
@php
    $qaHide = app(\App\B2B\B2B::class)->hidePrices();
    $qaVariants = $qaProduct->variants;
    $qaPre = \App\Catalog\Preorders::config($qaProduct)['enabled'];
    $qaSellable = $qaVariants->filter(fn ($v) => $qaPre || (int) $v->inventory_quantity > 0);
@endphp
@if (! empty($qaModal))
    @php
        $qaSel = $qaSellable->first() ?? $qaVariants->first();
        $qaImg = $qaProduct->featured_image;
    @endphp
    <div class="qa-body" data-qa-body>
        <div class="qa-media">
            @if ($qaImg)<img {{ \App\Media\Img::attrs($qaImg, 'card') }} alt="{{ $qaProduct->title }}">@else<img class="ph" src="{{ $theme->placeholderUrl() }}" alt="">@endif
        </div>
        <div class="qa-info">
            <h2 class="display qa-title" id="qa-title">{{ $qaProduct->title }}</h2>
            @if ($qaHide)
                <p><a href="/account/login?return={{ urlencode('/products/'.$qaProduct->handle) }}">{{ __('Sign in to see prices and order') }}</a></p>
            @else
                <div class="qa-price" data-qa-price>{{ $qaSel ? $px->display($qaSel->price) : '' }}</div>
                <form method="post" action="/cart/add" class="qa-form" data-no-drawer>
                    @csrf
                    <input type="hidden" name="quantity" value="1">
                    @if ($qaVariants->count() > 1)
                        <fieldset class="qa-opts">
                            <legend class="qa-legend">{{ $qaProduct->options->pluck('name')->implode(' / ') ?: __('Choose an option') }}</legend>
                            @foreach ($qaVariants as $v)
                                @php($vOk = $qaPre || (int) $v->inventory_quantity > 0)
                                <label class="qa-v {{ $vOk ? '' : 'is-out' }}">
                                    <input type="radio" name="variant_id" value="{{ $v->id }}" data-price="{{ $px->display($v->price) }}" @checked($v->id === $qaSel?->id) @disabled(! $vOk)>
                                    <span>{{ $v->title }}@unless ($vOk)<span class="visually-hidden"> ({{ __('Sold out') }})</span>@endunless</span>
                                </label>
                            @endforeach
                        </fieldset>
                    @else
                        <input type="hidden" name="variant_id" value="{{ $qaSel?->id }}">
                    @endif
                    <button class="btn btn-block" type="submit" @disabled($qaSellable->isEmpty())>{{ $qaSellable->isEmpty() ? __('Sold out') : __('Add to bag') }}</button>
                    <p class="qa-error" role="alert" hidden></p>
                </form>
            @endif
            <a class="qa-more" href="{{ route('store.product', $qaProduct->handle, false) }}">{{ __('View full details') }}</a>
        </div>
    </div>
@elseif ($theme->setting('cards.quick_add') && ! $qaHide && $qaSellable->isNotEmpty())
    @if ($qaVariants->count() === 1)
        <button type="button" class="qa-btn {{ ! empty($qaCompact) ? 'qa-compact' : '' }}" data-qa-variant="{{ $qaSellable->first()->id }}" aria-label="{{ __('Add :product to bag', ['product' => $qaProduct->title]) }}">{{ ! empty($qaCompact) ? '+' : __('Quick add') }}</button>
    @else
        <button type="button" class="qa-btn {{ ! empty($qaCompact) ? 'qa-compact' : '' }}" data-qa-url="{{ app(\App\I18n\Localization::class)->url('/products/'.$qaProduct->handle.'/quick-add') }}" aria-haspopup="dialog" aria-label="{{ __('Choose options for :product', ['product' => $qaProduct->title]) }}">{{ ! empty($qaCompact) ? '+' : __('Quick add') }}</button>
    @endif
    @once
    @push('head')
    <style>
        .qa-btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; margin-top: 10px; min-height: 38px; padding: 8px 16px; border: 1px solid var(--border); border-radius: var(--radius-btn, var(--radius-pill, 999px)); background: var(--surface); color: var(--ink); font-size: 12px; letter-spacing: .12em; text-transform: uppercase; cursor: pointer; transition: border-color .2s, background-color .2s, color .2s; }
        .qa-btn:hover, .qa-btn:focus-visible { border-color: var(--ink); background: var(--ink); color: var(--ivory); }
        .qa-btn[aria-busy="true"] { opacity: .6; pointer-events: none; }
        .qa-btn.qa-compact { margin: 0; width: 38px; height: 38px; padding: 0; font-size: 18px; letter-spacing: 0; flex: none; }
        .card-cell > .qa-btn { width: 100%; }
        @media (hover: hover) and (min-width: 901px) { .grid .card-cell > .qa-btn { opacity: 0; transition: opacity .2s; } .grid .card-cell:hover > .qa-btn, .grid .card-cell > .qa-btn:focus-visible { opacity: 1; } }
        .qa-dialog { width: min(760px, calc(100vw - 32px)); max-height: calc(100vh - 32px); padding: 0; border: 0; border-radius: var(--radius-card, 12px); background: var(--surface); color: var(--ink); box-shadow: 0 30px 80px rgba(0,0,0,.25); }
        .qa-dialog::backdrop { background: rgba(0,0,0,.4); }
        .qa-close { position: absolute; top: 8px; inset-inline-end: 8px; width: 40px; height: 40px; border: 0; background: none; font-size: 26px; line-height: 1; color: var(--ink); cursor: pointer; z-index: 1; }
        .qa-body { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); }
        .qa-media { aspect-ratio: 4 / 5; background: var(--surface-muted); display: flex; align-items: center; justify-content: center; }
        .qa-media img { width: 100%; height: 100%; object-fit: cover; }
        .qa-media img.ph { width: 40%; height: auto; opacity: .5; }
        .qa-info { padding: 36px 28px 28px; display: flex; flex-direction: column; gap: 14px; }
        .qa-title { margin: 0; font-size: 26px; line-height: 1.2; }
        .qa-price { font-size: 18px; color: var(--rose-gold-700); }
        .qa-form { display: grid; gap: 14px; }
        .qa-opts { border: 0; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 8px; }
        .qa-legend { width: 100%; padding: 0; margin-bottom: 8px; font-size: 13px; }
        .qa-v { position: relative; }
        .qa-v input { position: absolute; opacity: 0; pointer-events: none; }
        .qa-v > span { display: inline-block; padding: 8px 16px; border: 1px solid var(--border); border-radius: 999px; font-size: 14px; cursor: pointer; }
        .qa-v input:checked + span { border-color: var(--ink); background: var(--surface-muted); }
        .qa-v input:focus-visible + span { outline: 2px solid var(--rose-gold-500); outline-offset: 2px; }
        .qa-v.is-out > span { color: var(--ink-muted); text-decoration: line-through; cursor: not-allowed; }
        .qa-error { margin: 0; color: var(--danger, #B42318); font-size: 13px; }
        .qa-more { font-size: 13px; text-decoration: underline; text-underline-offset: 3px; color: var(--ink-muted); }
        .lumee-toast { position: fixed; z-index: 80; inset-inline: 0; bottom: 24px; margin: 0 auto; width: max-content; max-width: calc(100vw - 32px); padding: 12px 18px; border-radius: 999px; background: var(--ink); color: var(--ivory); font-size: 14px; box-shadow: 0 10px 30px rgba(0,0,0,.2); }
        .lumee-toast a { text-decoration: underline; margin-inline-start: 10px; }
        @media (max-width: 640px) { .qa-body { grid-template-columns: 1fr; } .qa-media { aspect-ratio: 16 / 11; } .qa-info { padding: 22px 20px; } }
    </style>
    @endpush
    @push('scripts')
    <script>
    (function () {
        const t = {!! json_encode(['added' => __('Added to your bag.'), 'view' => __('View bag'), 'close' => __('Close'), 'error' => __('Something went wrong. Please try again.')], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) !!};
        const cartUrl = @json(app(\App\I18n\Localization::class)->url('/cart'));
        let dialog = null, opener = null;
        function toast() {
            const el = document.createElement('div');
            el.className = 'lumee-toast'; el.setAttribute('role', 'status');
            el.textContent = t.added;
            const a = document.createElement('a'); a.href = cartUrl; a.textContent = t.view; el.appendChild(a);
            document.body.appendChild(el);
            setTimeout(() => el.remove(), 4000);
        }
        function added(json) {
            if (dialog && dialog.open) dialog.close();
            if (window.lumeeCart) window.lumeeCart.show(json); else toast();
        }
        function ensureDialog() {
            if (dialog) return dialog;
            dialog = document.createElement('dialog');
            dialog.className = 'qa-dialog'; dialog.setAttribute('aria-labelledby', 'qa-title');
            dialog.innerHTML = '<button type="button" class="qa-close">&times;</button><div class="qa-slot"></div>';
            dialog.querySelector('.qa-close').setAttribute('aria-label', t.close);
            dialog.querySelector('.qa-close').addEventListener('click', () => dialog.close());
            dialog.addEventListener('click', (e) => { if (e.target === dialog) dialog.close(); });
            dialog.addEventListener('close', () => { if (opener) opener.focus(); });
            dialog.addEventListener('change', (e) => {
                const r = e.target.closest('input[data-price]'), price = dialog.querySelector('[data-qa-price]');
                if (r && price) price.textContent = r.dataset.price;
            });
            dialog.addEventListener('submit', (e) => {
                const form = e.target.closest('.qa-form');
                if (!form) return;
                e.preventDefault();
                const btn = form.querySelector('[type="submit"]'), err = form.querySelector('.qa-error');
                btn.setAttribute('aria-busy', 'true');
                window.lumeeAddToCart(new FormData(form)).then(added).catch((m) => { if (err) { err.hidden = false; err.textContent = m || t.error; } })
                    .finally(() => btn.removeAttribute('aria-busy'));
            });
            document.body.appendChild(dialog);
            return dialog;
        }
        document.addEventListener('click', function (e) {
            const b = e.target.closest && e.target.closest('.qa-btn');
            if (!b) return;
            e.preventDefault();
            opener = b;
            b.setAttribute('aria-busy', 'true');
            if (b.dataset.qaVariant) {
                const fd = new FormData(); fd.append('variant_id', b.dataset.qaVariant); fd.append('quantity', '1');
                window.lumeeAddToCart(fd).then(added).catch(() => { location.href = b.closest('.card-cell, li')?.querySelector('a')?.href || cartUrl; })
                    .finally(() => b.removeAttribute('aria-busy'));
                return;
            }
            fetch(b.dataset.qaUrl, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
                .then((r) => { if (!r.ok) throw new Error(); return r.text(); })
                .then((html) => {
                    const d = ensureDialog();
                    d.querySelector('.qa-slot').innerHTML = html;   // our own server-rendered, escaped fragment
                    d.showModal();
                    const first = d.querySelector('.qa-v input:checked, .qa-form [type="submit"]');
                    if (first) first.focus();
                })
                .catch(() => { location.href = b.dataset.qaUrl.replace(/\/quick-add$/, ''); })
                .finally(() => b.removeAttribute('aria-busy'));
        });
    })();
    </script>
    @endpush
    @endonce
@endif
