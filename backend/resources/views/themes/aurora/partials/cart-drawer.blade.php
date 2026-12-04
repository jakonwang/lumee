{{--
    Cart drawer (theme settings › shopping bag › type "drawer"): a panel from the side with the bag's lines (quantity
    stepper, remove), the free-shipping progress (when on and a free-shipping rate exists), subtotal and checkout.
    Filled from GET /cart.json; product forms (action …/cart/add) are sent with fetch and open it. Without JavaScript
    the bag link and forms work as before (the /cart page). Focus stays inside while open; Escape or the backdrop closes it.
--}}
@php
    $cdL10n = app(\App\I18n\Localization::class);
    $cdText = [
        'remove' => __('Remove'), 'decrease' => __('Decrease quantity'), 'increase' => __('Increase quantity'),
        'quantity' => __('Quantity'), 'away' => __("You're :amount away from free shipping"), 'unlocked' => __("You've unlocked free shipping"),
        'error' => __('Something went wrong. Please try again.'),
    ];
@endphp
<div class="cd-backdrop" hidden></div>
<aside class="cart-drawer" id="cart-drawer" role="dialog" aria-modal="true" aria-labelledby="cd-title" hidden
       data-url="{{ $cdL10n->url('/cart.json') }}" data-update="{{ $cdL10n->url('/cart/items/') }}" data-free-bar="{{ $theme->setting('cart.free_shipping_bar') === false ? '0' : '1' }}"
       data-text="{{ json_encode($cdText, JSON_UNESCAPED_UNICODE) }}">
    <div class="cd-head">
        <h2 class="cd-title" id="cd-title">{{ __('Your bag') }} <span class="cd-count"></span></h2>
        <button type="button" class="cd-close" aria-label="{{ __('Close') }}">&times;</button>
    </div>
    <div class="cd-ship" hidden>
        <p class="cd-ship-text"></p>
        <div class="cd-bar" aria-hidden="true"><span></span></div>
    </div>
    <div class="cd-body">
        <ul class="cd-items" role="list"></ul>
        <div class="cd-empty" hidden>
            <p>{{ __('Your bag is empty.') }}</p>
            <a class="btn btn-ghost" href="{{ $cdL10n->url('/collections/all') }}">{{ __('Continue shopping') }}</a>
        </div>
        <p class="cd-error" role="alert" hidden></p>
    </div>
    <div class="cd-foot" hidden>
        <div class="cd-sub"><span>{{ __('Subtotal') }}</span><strong class="cd-subtotal money"></strong></div>
        <p class="cd-note">{{ __('Shipping and taxes calculated at checkout') }}</p>
        <a class="btn btn-block cd-checkout" href="{{ $cdL10n->url('/checkout') }}">{{ __('Checkout') }}</a>
        <a class="cd-view" href="{{ $cdL10n->url('/cart') }}">{{ __('View bag') }}</a>
    </div>
</aside>
<style>
    .cd-backdrop { position: fixed; inset: 0; z-index: 70; background: rgba(0,0,0,.35); }
    .cart-drawer { position: fixed; z-index: 71; top: 0; bottom: 0; inset-inline-end: 0; width: min(420px, 100vw); display: flex; flex-direction: column; background: var(--surface); color: var(--ink); box-shadow: -20px 0 50px rgba(0,0,0,.15); }
    .cart-drawer[hidden], .cd-backdrop[hidden] { display: none; }
    @media (prefers-reduced-motion: no-preference) { .cart-drawer:not([hidden]) { animation: cd-in .28s cubic-bezier(.2,.7,.2,1); } }
    @keyframes cd-in { from { transform: translateX(100%); } to { transform: none; } }
    [dir="rtl"] .cart-drawer:not([hidden]) { animation-name: cd-in-rtl; }
    @keyframes cd-in-rtl { from { transform: translateX(-100%); } to { transform: none; } }
    .cd-head { display: flex; align-items: center; justify-content: space-between; padding: 18px 20px; border-bottom: 1px solid var(--border); }
    .cd-title { margin: 0; font-family: var(--font-display); font-size: 22px; font-weight: 400; }
    .cd-count { font-family: var(--font-body); font-size: 13px; color: var(--ink-muted); }
    .cd-close { width: 40px; height: 40px; border: 0; background: none; font-size: 28px; line-height: 1; color: var(--ink); cursor: pointer; }
    .cd-ship { padding: 14px 20px; border-bottom: 1px solid var(--border); font-size: 13px; }
    .cd-ship p { margin: 0 0 8px; }
    .cd-bar { height: 4px; border-radius: 2px; background: var(--surface-muted); overflow: hidden; }
    .cd-bar span { display: block; height: 100%; width: 0; background: var(--rose-gold-500); transition: width .4s ease; }
    .cd-body { flex: 1; overflow-y: auto; padding: 8px 20px; }
    .cd-items { list-style: none; margin: 0; padding: 0; }
    .cd-line { display: grid; grid-template-columns: 72px minmax(0, 1fr) auto; gap: 14px; padding: 16px 0; border-bottom: 1px solid var(--border); }
    .cd-img { width: 72px; aspect-ratio: 4 / 5; border-radius: 8px; overflow: hidden; background: var(--surface-muted); display: block; }
    .cd-img img { width: 100%; height: 100%; object-fit: cover; display: block; }
    .cd-name { font-size: 14px; line-height: 1.4; display: block; }
    .cd-name:hover { text-decoration: underline; text-underline-offset: 3px; }
    .cd-variant, .cd-unit { display: block; font-size: 12.5px; color: var(--ink-muted); }
    .cd-qty { display: inline-flex; align-items: center; margin-top: 10px; border: 1px solid var(--border); border-radius: 999px; }
    .cd-qty button { width: 32px; height: 32px; border: 0; background: none; color: var(--ink); font-size: 16px; cursor: pointer; }
    .cd-qty output { min-width: 26px; text-align: center; font-size: 13px; }
    .cd-remove { display: block; margin-top: 8px; border: 0; background: none; padding: 0; font-size: 12px; color: var(--ink-muted); text-decoration: underline; cursor: pointer; }
    .cd-total { font-size: 14px; font-variant-numeric: tabular-nums; }
    .cd-empty { text-align: center; padding: 48px 0; color: var(--ink-muted); }
    .cd-error { color: var(--danger, #B42318); font-size: 13px; }
    .cd-foot { padding: 18px 20px calc(18px + env(safe-area-inset-bottom)); border-top: 1px solid var(--border); display: grid; gap: 10px; }
    .cd-sub { display: flex; justify-content: space-between; font-size: 15px; }
    .cd-note { margin: 0; font-size: 12.5px; color: var(--ink-muted); }
    .cd-view { text-align: center; font-size: 13px; text-decoration: underline; text-underline-offset: 3px; }
    .cart-drawer[aria-busy="true"] .cd-body { opacity: .6; }
</style>
<script>
(function () {
    const drawer = document.getElementById('cart-drawer');
    if (!drawer || window.lumeeCart) return;
    const backdrop = document.querySelector('.cd-backdrop');
    const t = JSON.parse(drawer.dataset.text || '{}');
    const list = drawer.querySelector('.cd-items'), empty = drawer.querySelector('.cd-empty'), foot = drawer.querySelector('.cd-foot');
    const ship = drawer.querySelector('.cd-ship'), err = drawer.querySelector('.cd-error');
    let opener = null;
    const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; };

    function render(cart) {
        list.textContent = '';
        err.hidden = true;
        (cart.items || []).forEach(function (it) {
            const li = el('li', 'cd-line');
            const img = el('a', 'cd-img'); img.href = it.url; img.tabIndex = -1;
            if (it.image) { const i = el('img'); i.src = it.image; i.alt = ''; i.loading = 'lazy'; img.appendChild(i); }
            const mid = el('div');
            const name = el('a', 'cd-name', it.title); name.href = it.url; mid.appendChild(name);
            if (it.variant_title) mid.appendChild(el('span', 'cd-variant', it.variant_title));
            mid.appendChild(el('span', 'cd-unit money', it.price));
            const qty = el('div', 'cd-qty'); qty.setAttribute('role', 'group'); qty.setAttribute('aria-label', t.quantity + ': ' + it.title);
            const minus = el('button', '', '−'); minus.type = 'button'; minus.setAttribute('aria-label', t.decrease); minus.dataset.qty = String(it.quantity - 1); minus.dataset.item = it.id;
            const out = el('output', '', String(it.quantity)); out.setAttribute('aria-live', 'polite');
            const plus = el('button', '', '+'); plus.type = 'button'; plus.setAttribute('aria-label', t.increase); plus.dataset.qty = String(it.quantity + 1); plus.dataset.item = it.id;
            qty.append(minus, out, plus); mid.appendChild(qty);
            const rm = el('button', 'cd-remove', t.remove); rm.type = 'button'; rm.dataset.qty = '0'; rm.dataset.item = it.id; mid.appendChild(rm);
            li.append(img, mid, el('div', 'cd-total money', it.line_total));
            list.appendChild(li);
        });
        const has = (cart.items || []).length > 0;
        empty.hidden = has; foot.hidden = !has;
        drawer.querySelector('.cd-count').textContent = has ? '(' + cart.count + ')' : '';
        drawer.querySelector('.cd-subtotal').textContent = cart.subtotal || '';
        const fs = cart.free_shipping;
        ship.hidden = !(drawer.dataset.freeBar === '1' && fs && has);
        if (!ship.hidden) {
            drawer.querySelector('.cd-ship-text').textContent = fs.unlocked ? '✦ ' + t.unlocked : t.away.replace(':amount', fs.remaining);
            drawer.querySelector('.cd-bar span').style.width = Math.max(0, Math.min(100, fs.progress)) + '%';
        }
        window.lumeeCartCount(cart.count);
    }
    function focusables() { return [].filter.call(drawer.querySelectorAll('a[href], button:not([disabled]), input, select, textarea, [tabindex]:not([tabindex="-1"])'), (n) => n.offsetParent !== null); }
    function open() {
        if (!drawer.hidden) return;
        opener = document.activeElement;
        drawer.hidden = backdrop.hidden = false;
        document.body.style.overflow = 'hidden';
        drawer.querySelector('.cd-close').focus();
    }
    function close() {
        if (drawer.hidden) return;
        drawer.hidden = backdrop.hidden = true;
        document.body.style.overflow = '';
        if (opener && opener.focus) opener.focus();
    }
    function load() {
        drawer.setAttribute('aria-busy', 'true');
        return fetch(drawer.dataset.url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then((r) => r.json()).then(render).catch(() => { err.hidden = false; err.textContent = t.error; })
            .finally(() => drawer.removeAttribute('aria-busy'));
    }
    window.lumeeCart = { open: function () { open(); return load(); }, show: function (cart) { render(cart); open(); }, close: close };

    drawer.querySelector('.cd-close').addEventListener('click', close);
    backdrop.addEventListener('click', close);
    drawer.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { e.preventDefault(); close(); return; }
        if (e.key !== 'Tab') return;
        const f = focusables(); if (!f.length) return;
        if (e.shiftKey && document.activeElement === f[0]) { e.preventDefault(); f[f.length - 1].focus(); }
        else if (!e.shiftKey && document.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
    });
    // Quantity stepper and remove
    drawer.addEventListener('click', function (e) {
        const b = e.target.closest('button[data-item]');
        if (!b) return;
        const fd = new FormData(); fd.append('quantity', b.dataset.qty);
        drawer.setAttribute('aria-busy', 'true');
        window.lumeePost(drawer.dataset.update + b.dataset.item, fd).then(render)
            .catch((m) => { err.hidden = false; err.textContent = m || t.error; })
            .finally(() => drawer.removeAttribute('aria-busy'));
    });
    // The bag icon opens the drawer (the link still goes to /cart without JavaScript)
    document.addEventListener('click', function (e) {
        const a = e.target.closest && e.target.closest('[data-cart-open]');
        if (!a || e.metaKey || e.ctrlKey || e.shiftKey) return;
        e.preventDefault();
        window.lumeeCart.open();
    });
    // Product forms: added with fetch, then the drawer shows the bag (falls back to the normal post on any error)
    document.addEventListener('submit', function (e) {
        const form = e.target;
        if (!form.matches || !form.matches('form[action$="/cart/add"]') || form.hasAttribute('data-no-drawer') || e.defaultPrevented) return;
        e.preventDefault();
        const btn = e.submitter || form.querySelector('[type="submit"]');
        if (btn) btn.setAttribute('aria-busy', 'true');
        window.lumeeAddToCart(new FormData(form)).then(function (cart) { window.lumeeCart.show(cart); })
            .catch(function () { HTMLFormElement.prototype.submit.call(form); })
            .finally(function () { if (btn) btn.removeAttribute('aria-busy'); });
    });
})();
</script>
