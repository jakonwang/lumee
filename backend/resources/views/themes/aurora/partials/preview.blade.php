{{--
    Theme editor preview helper (only rendered with a valid preview token):
    - keeps the preview token on internal links so navigation stays in draft mode
    - preserves scroll position across the editor's reloads
    - highlights a section when the editor selects it, and tells the editor when one is clicked
    - applies live colors / fonts / style from the editor ("lumee:css") without reloading the page
    - a small toolbar on the hovered section (move up / down, duplicate, hide, delete) that asks the editor to do it
    Shopper-facing file: English only (the editor sends the section names and button titles in the admin's language).
--}}
<style>
    [data-section-id] { position: relative; }
    [data-section-id].lumee-hover::after,
    [data-section-id].lumee-selected::after { content: ''; position: absolute; inset: 0; pointer-events: none; z-index: 5; }
    [data-section-id].lumee-hover::after { outline: 2px dashed rgba(176, 138, 120, .6); outline-offset: -2px; }
    [data-section-id].lumee-selected::after { outline: 2px solid #B08A78; outline-offset: -2px; }
    #lumee-section-bar { position: absolute; z-index: 2147483000; display: none; align-items: center; gap: 2px; padding: 3px; border-radius: 8px; background: #fff; color: #1F2933; box-shadow: 0 4px 16px rgba(0, 0, 0, .16); font: 500 12px/1 -apple-system, 'Segoe UI', Roboto, sans-serif; letter-spacing: 0; text-transform: none; }
    #lumee-section-bar.on { display: flex; }
    #lumee-section-bar .lsb-name { padding: 0 8px 0 6px; max-width: 180px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    #lumee-section-bar button { all: unset; box-sizing: border-box; width: 26px; height: 26px; display: inline-flex; align-items: center; justify-content: center; border-radius: 6px; cursor: pointer; color: #52606D; }
    #lumee-section-bar button:hover, #lumee-section-bar button:focus-visible { background: #E7F6EF; color: #0E8A5F; }
    #lumee-section-bar button[data-action="delete"]:hover { background: #FDECEC; color: #C62828; }
    #lumee-section-bar button[hidden] { display: none; }
    #lumee-section-bar svg { width: 15px; height: 15px; }
</style>
<script>
(function () {
    const token = new URLSearchParams(location.search).get('_preview');
    if (!token) return;

    // Keep draft mode when navigating inside the preview (forms are disabled — preview is read-only)
    document.querySelectorAll('a[href]').forEach(function (a) {
        const url = new URL(a.getAttribute('href'), location.href);
        if (url.origin !== location.origin) { a.target = '_blank'; return; }
        url.searchParams.set('_preview', token);
        a.href = url.pathname + url.search + url.hash;
    });
    document.querySelectorAll('form').forEach(function (f) {
        f.addEventListener('submit', function (e) { e.preventDefault(); });
    });

    // Restore scroll after the editor reloads this frame
    const key = 'lumee-preview-scroll:' + location.pathname;
    try { const y = sessionStorage.getItem(key); if (y) window.scrollTo(0, Number(y)); } catch (e) {}
    let t;
    window.addEventListener('scroll', function () {
        clearTimeout(t);
        t = setTimeout(function () { try { sessionStorage.setItem(key, String(window.scrollY)); } catch (e) {} }, 100);
    }, { passive: true });

    function select(id, scroll) {
        document.querySelectorAll('.lumee-selected').forEach(function (el) { el.classList.remove('lumee-selected'); });
        const el = id && document.querySelector('[data-section-id="' + CSS.escape(id) + '"]');
        if (!el) return;
        el.classList.add('lumee-selected');
        if (scroll) el.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }

    // ── Live CSS: the page's own variables / style tags are rewritten in place, so theme overrides keep winning ──
    const squash = function (s) { return String(s).replace(/\s+/g, ''); };
    const initialVars = squash(':root { ' + @json($theme->cssVariables()) + ' }');
    const initialStyle = squash(@json($theme->styleCss()));
    const initialFonts = @json($theme->fontsUrl());
    let varsTag = null, styleTag = null;
    document.querySelectorAll('head style').forEach(function (el) {
        const text = squash(el.textContent);
        if (!varsTag && text === initialVars) varsTag = el;
        else if (text === initialStyle) styleTag = el;   // the last match: style settings come after the theme's own styles
    });
    let fontsLink = Array.prototype.find.call(document.querySelectorAll('link[rel="stylesheet"]'), function (l) { return l.getAttribute('href') === initialFonts; }) || null;

    function applyCss(d) {
        if (typeof d.variables === 'string' && typeof d.style === 'string' && varsTag && styleTag) {
            varsTag.textContent = ':root { ' + d.variables + ' }';
            styleTag.textContent = d.style;
        } else if (typeof d.css === 'string') {
            // Fallback: the page's tags weren't found — add the whole CSS at the end of the page
            let live = document.getElementById('lumee-live-css');
            if (!live) { live = document.createElement('style'); live.id = 'lumee-live-css'; document.body.appendChild(live); }
            live.textContent = d.css;
        }
        if (typeof d.fonts_url === 'string' && /^https:\/\/fonts\.googleapis\.com\//.test(d.fonts_url) && (!fontsLink || fontsLink.getAttribute('href') !== d.fonts_url)) {
            // The new fonts load next to the old ones, which go once the new ones are in (no flash of fallback text)
            const link = document.createElement('link');
            link.rel = 'stylesheet';
            link.href = d.fonts_url;
            const old = fontsLink;
            link.onload = function () { if (old && old.parentNode) old.parentNode.removeChild(old); };
            (old && old.parentNode ? old.parentNode : document.head).insertBefore(link, old ? old.nextSibling : null);
            fontsLink = link;
        }
    }

    // ── Section toolbar ──
    const icons = {
        up: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 19V5M5 12l7-7 7 7"/></svg>',
        down: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14M19 12l-7 7-7-7"/></svg>',
        duplicate: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V6a2 2 0 0 1 2-2h8"/></svg>',
        hide: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3l18 18M10.6 10.6a2 2 0 0 0 2.8 2.8M9.9 5.1A10 10 0 0 1 12 5c6 0 9.5 7 9.5 7a17 17 0 0 1-3.2 4.1M6.1 6.1C3.8 7.7 2.5 12 2.5 12S6 19 12 19a9.6 9.6 0 0 0 4.2-1"/></svg>',
        delete: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/></svg>',
    };
    let meta = { labels: {}, actions: {}, titles: { up: 'Move up', down: 'Move down', duplicate: 'Duplicate', hide: 'Hide', delete: 'Delete' } };
    const bar = document.createElement('div');
    bar.id = 'lumee-section-bar';
    bar.setAttribute('role', 'toolbar');
    const name = document.createElement('span');
    name.className = 'lsb-name';
    bar.appendChild(name);
    const buttons = {};
    ['up', 'down', 'duplicate', 'hide', 'delete'].forEach(function (action) {
        const b = document.createElement('button');
        b.type = 'button';
        b.dataset.action = action;
        b.innerHTML = icons[action];
        b.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (bar.dataset.id) window.parent.postMessage({ type: 'lumee:section-action', id: bar.dataset.id, action: action }, '*');
        });
        buttons[action] = b;
        bar.appendChild(b);
    });
    document.body.appendChild(bar);

    let current = null;
    function showBar(el) {
        const id = el.dataset.sectionId;
        const allowed = meta.actions[id];
        if (!allowed || !allowed.length) { hideBar(); return; }   // the editor hasn't told us about this section
        current = el;
        bar.dataset.id = id;
        name.textContent = meta.labels[id] || '';
        Object.keys(buttons).forEach(function (a) {
            buttons[a].hidden = allowed.indexOf(a) < 0;
            buttons[a].title = meta.titles[a] || a;
            buttons[a].setAttribute('aria-label', meta.titles[a] || a);
        });
        const r = el.getBoundingClientRect();
        bar.classList.add('on');
        const top = Math.max(r.top, 0) + window.scrollY + 8;
        bar.style.top = top + 'px';
        bar.style.left = Math.max(r.right + window.scrollX - bar.offsetWidth - 8, window.scrollX + 8) + 'px';
    }
    function hideBar() {
        current = null;
        bar.classList.remove('on');
        delete bar.dataset.id;
    }
    bar.addEventListener('mouseleave', function (e) {
        if (!current || !current.contains(e.relatedTarget)) {
            if (current) current.classList.remove('lumee-hover');
            hideBar();
        }
    });
    window.addEventListener('scroll', function () { if (current) showBar(current); }, { passive: true });

    window.addEventListener('message', function (e) {
        if (e.source !== window.parent || !e.data || typeof e.data !== 'object') return;
        if (e.data.type === 'lumee:select-section') select(e.data.id, true);
        if (e.data.type === 'lumee:css') applyCss(e.data);
        if (e.data.type === 'lumee:section-meta') {
            meta = {
                labels: e.data.labels || {},
                actions: e.data.actions || {},
                titles: Object.assign({}, meta.titles, e.data.titles || {}),
            };
            if (current) showBar(current);
        }
    });

    document.querySelectorAll('[data-section-id]').forEach(function (el) {
        el.addEventListener('mouseenter', function () { el.classList.add('lumee-hover'); showBar(el); });
        el.addEventListener('mouseleave', function (e) {
            if (bar.contains(e.relatedTarget)) return;   // moving onto the toolbar keeps it open
            el.classList.remove('lumee-hover');
            if (current === el) hideBar();
        });
        el.addEventListener('click', function () {
            select(el.dataset.sectionId, false);
            window.parent.postMessage({ type: 'lumee:section-clicked', id: el.dataset.sectionId }, '*');
        });
    });

    window.parent.postMessage({ type: 'lumee:preview-ready', path: location.pathname }, '*');
})();
</script>
