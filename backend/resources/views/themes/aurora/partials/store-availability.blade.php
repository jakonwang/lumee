{{--
    In-store availability on the product page: "Pick up today at X" for the chosen variant, and a "check other stores"
    dialog. Loaded with fetch (GET /products/{handle}/availability?variant=ID) on load and whenever the variant changes
    (the "lumee:variant" event from the variant picker), so cached product pages stay correct. Shown only when this
    site has pickup shops. Stock is shown as a bucket (in stock / low / out), never an exact count unless allowed.
--}}
@php
    $saShops = \App\Inventory\Locations::onSite(\App\Inventory\Locations::pickupFor(null, $store->id), app(\App\Markets\MarketContext::class)->market(), $store->id);
@endphp
@if ($saShops->isNotEmpty() && $product->variants->isNotEmpty() && ! $product->digital && ! $product->is_gift_card)
    @php
        $saStrings = json_encode([
            'today' => __('Pick up today at :store'),
            'avail' => __('Available for pickup at :store · ready in ~:hours h'),
            'low' => __('Only a few left'),
            'none' => __('Not available for pickup nearby right now'),
            'in_stock' => __('In stock'),
            'out' => __('Out of stock'),
            'qty' => __(':count available'),
            'ready' => __('ready in ~:hours h'),
            'directions' => __('Directions'),
            'details' => __('Store details'),
        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);
    @endphp
    <div class="sa" id="store-availability" data-api="{{ app(\App\I18n\Localization::class)->url('/products/'.$product->handle.'/availability') }}"
         data-variant="{{ $selected?->id }}" aria-live="polite" hidden>
        <svg class="sa-ico" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M3 9.5 12 4l9 5.5V20H3z"/><path d="M9 20v-6h6v6"/></svg>
        <div class="sa-body">
            <div class="sa-line" id="sa-line"></div>
            <div class="sa-sub" id="sa-sub"></div>
            <button type="button" class="sa-more" id="sa-more">{{ __('Check other stores') }}</button>
        </div>
    </div>
    <dialog class="sa-dialog" id="sa-dialog" aria-labelledby="sa-title">
        <div class="sa-dialog-head">
            <h3 id="sa-title" class="display">{{ __('Availability in our stores') }}</h3>
            <button type="button" class="sa-close" id="sa-close" aria-label="{{ __('Close') }}">×</button>
        </div>
        <ul class="sa-list" id="sa-list" role="list"></ul>
        <p class="sa-note">{{ __('Stock changes quickly. Choose “Pick up in store” at checkout to reserve it.') }}</p>
    </dialog>
    @once
    @push('head')
    <style>
        .sa { display: flex; gap: 12px; align-items: flex-start; margin: 16px 0; padding: 14px 16px; border: 1px solid var(--border); border-radius: var(--radius-card, 12px); font-size: 14px; }
        .sa-ico { flex: none; margin-top: 2px; color: var(--ink); }
        .sa-body { display: grid; gap: 4px; min-width: 0; }
        .sa-line { font-weight: 500; }
        .sa-line .ok { color: #1F7A4D; }
        .sa-sub { color: var(--ink-muted); font-size: 13px; }
        .sa-more { justify-self: start; background: none; border: 0; padding: 0; font: inherit; font-size: 13px; text-decoration: underline; text-underline-offset: 3px; cursor: pointer; color: var(--ink); }
        .sa-dialog { width: min(560px, calc(100vw - 32px)); max-height: min(80vh, 720px); border: 0; border-radius: var(--radius-card, 12px); padding: 24px; background: var(--surface, #fff); color: var(--ink); }
        .sa-dialog::backdrop { background: rgba(0, 0, 0, .35); }
        .sa-dialog-head { display: flex; justify-content: space-between; align-items: center; gap: 12px; margin-bottom: 12px; }
        .sa-dialog-head h3 { margin: 0; font-size: 22px; }
        .sa-close { background: none; border: 0; font-size: 28px; line-height: 1; cursor: pointer; color: var(--ink); }
        .sa-list { list-style: none; margin: 0; padding: 0; }
        .sa-list li { display: grid; grid-template-columns: 1fr auto; gap: 4px 16px; padding: 14px 0; border-bottom: 1px solid var(--border); }
        .sa-list .n { font-weight: 500; }
        .sa-list .a, .sa-list .h { grid-column: 1; color: var(--ink-muted); font-size: 13px; }
        .sa-list .links { grid-column: 1 / -1; display: flex; gap: 16px; font-size: 13px; }
        .sa-list .links a { text-decoration: underline; text-underline-offset: 3px; }
        .sa-badge { font-size: 12px; white-space: nowrap; align-self: start; }
        .sa-badge::before { content: ''; display: inline-block; width: 7px; height: 7px; border-radius: 50%; margin-inline-end: 6px; vertical-align: 1px; background: currentColor; }
        .sa-badge.in_stock { color: #1F7A4D; }
        .sa-badge.low { color: #A15C07; }
        .sa-badge.out { color: var(--ink-muted); }
        .sa-note { margin: 14px 0 0; font-size: 12px; color: var(--ink-muted); }
    </style>
    @endpush
    @push('scripts')
    <script>
    (function () {
        const box = document.getElementById('store-availability');
        if (!box || !window.fetch) return;
        const t = {!! $saStrings !!};
        const dlg = document.getElementById('sa-dialog');
        const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        let rows = [];
        let seq = 0;
        function render() {
            const line = document.getElementById('sa-line'), sub = document.getElementById('sa-sub');
            const best = rows.find((r) => r.status !== 'out');
            if (!rows.length) { box.hidden = true; return; }
            box.hidden = false;
            if (best) {
                line.innerHTML = '<span class="ok">✓</span> ' + esc((best.today_possible ? t.today : t.avail).replace(':store', best.name).replace(':hours', best.ready_hours));
                sub.textContent = [best.status === 'low' ? t.low : null, best.open_label].filter(Boolean).join(' · ');
            } else {
                line.textContent = t.none;
                sub.textContent = '';
            }
            document.getElementById('sa-list').innerHTML = rows.map((r) => '<li>'
                + '<span class="n">' + esc(r.name) + '</span>'
                + '<span class="sa-badge ' + r.status + '">' + esc(r.quantity != null && r.status !== 'out' ? t.qty.replace(':count', r.quantity) : t[r.status === 'low' ? 'low' : r.status]) + '</span>'
                + (r.address ? '<span class="a">' + esc(r.address) + '</span>' : '')
                + '<span class="h">' + esc([r.open_label, t.ready.replace(':hours', r.ready_hours)].filter(Boolean).join(' · ')) + '</span>'
                + '<span class="links"><a href="' + esc(r.directions) + '" target="_blank" rel="noopener">' + esc(t.directions) + ' ↗</a><a href="' + esc(r.url) + '">' + esc(t.details) + '</a></span>'
                + '</li>').join('');
        }
        function load(variant) {
            if (!variant) { box.hidden = true; return; }
            const mine = ++seq;
            fetch(box.dataset.api + '?variant=' + encodeURIComponent(variant), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
                .then((r) => r.ok ? r.json() : null)
                .then((d) => { if (mine === seq && d) { rows = d.locations || []; render(); } })
                .catch(() => {});
        }
        document.getElementById('sa-more').addEventListener('click', () => { if (dlg.showModal) dlg.showModal(); else dlg.setAttribute('open', ''); });
        document.getElementById('sa-close').addEventListener('click', () => dlg.close ? dlg.close() : dlg.removeAttribute('open'));
        dlg.addEventListener('click', (e) => { if (e.target === dlg) dlg.close(); });
        document.addEventListener('lumee:variant', (e) => load(e.detail && e.detail.id));
        load(box.dataset.variant);
    })();
    </script>
    @endpush
    @endonce
@endif
