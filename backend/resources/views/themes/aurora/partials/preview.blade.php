{{--
    Theme editor preview helper (only rendered with a valid preview token):
    - keeps the preview token on internal links so navigation stays in draft mode
    - preserves scroll position across the editor's reloads
    - highlights a section when the editor selects it, and tells the editor when one is clicked
    - applies live colors / fonts / style from the editor ("lumee:css") without reloading the page
    - a small toolbar on the hovered section (move up / down, duplicate, hide, delete) that asks the editor to do it
    - blocks ([data-block-id]) can be clicked and highlighted; the header / footer can be selected (no toolbar)
    - "lumee:section-refresh": renders one section again (?_section=id) and swaps it in between its
      <!--lumee:section:id--> markers, without reloading the page (contract C6 / C7)
    - inline text editing (phase 3, contract K5): once the editor sends {type:'lumee:inline-edit-enable', enabled:true},
      elements marked data-lumee-edit="field" (ThemeContext::editable, preview only) become plain-text editable;
      changes go back as {type:'lumee:inline-edit', sectionId, blockId, field, value} (300 ms after typing, and on blur)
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
    [data-block-id].lumee-block-hover { outline: 1px dashed rgba(176, 138, 120, .7); outline-offset: 2px; }
    [data-block-id].lumee-block-selected { outline: 2px solid #B08A78; outline-offset: 2px; }
    [data-lumee-edit].lumee-editable { cursor: text; }
    [data-lumee-edit].lumee-editable:hover, [data-lumee-edit].lumee-editable:focus { outline: 1px dashed #B08A78; outline-offset: 3px; }
    [data-lumee-edit].lumee-editable:focus { outline-style: solid; }
</style>
<script>
(function () {
    const token = new URLSearchParams(location.search).get('_preview');
    if (!token) return;

    // Keep draft mode when navigating inside the preview (forms are disabled — preview is read-only)
    function fixLinks(root) {
        const links = root.matches && root.matches('a[href]') ? [root] : [];
        Array.prototype.push.apply(links, root.querySelectorAll ? root.querySelectorAll('a[href]') : []);
        links.forEach(function (a) {
            let url;
            try { url = new URL(a.getAttribute('href'), location.href); } catch (e) { return; }
            if (url.protocol !== 'http:' && url.protocol !== 'https:') return;
            if (url.origin !== location.origin) { a.target = '_blank'; return; }
            url.searchParams.set('_preview', token);
            url.searchParams.delete('_section');
            a.href = url.pathname + url.search + url.hash;
        });
    }
    fixLinks(document);
    document.addEventListener('submit', function (e) { e.preventDefault(); }, true);

    // Restore scroll after the editor reloads this frame
    const key = 'lumee-preview-scroll:' + location.pathname;
    try { const y = sessionStorage.getItem(key); if (y) window.scrollTo(0, Number(y)); } catch (e) {}
    let t;
    window.addEventListener('scroll', function () {
        clearTimeout(t);
        t = setTimeout(function () { try { sessionStorage.setItem(key, String(window.scrollY)); } catch (e) {} }, 100);
    }, { passive: true });

    let selectedId = null, selectedBlock = null;
    const sectionEl = function (id) { return id ? document.querySelector('[data-section-id="' + CSS.escape(id) + '"]') : null; };
    function select(id, scroll) {
        selectedId = id || null;
        document.querySelectorAll('.lumee-selected').forEach(function (el) { el.classList.remove('lumee-selected'); });
        const el = sectionEl(id);
        if (!el) return;
        el.classList.add('lumee-selected');
        if (scroll) el.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
    function clearBlock() {
        selectedBlock = null;
        document.querySelectorAll('.lumee-block-selected').forEach(function (el) { el.classList.remove('lumee-block-selected'); });
    }
    // Highlight a block, let the section bring it into view (carousels listen for lumee:block-select), then scroll to it
    function selectBlock(sectionId, blockId, scroll) {
        clearBlock();
        const sec = sectionEl(sectionId);
        const el = sec && blockId ? sec.querySelector('[data-block-id="' + CSS.escape(blockId) + '"]') : null;
        if (!el) return;
        selectedBlock = { sectionId: sectionId, blockId: blockId };
        el.classList.add('lumee-block-selected');
        document.dispatchEvent(new CustomEvent('lumee:block-select', { detail: { sectionId: sectionId, blockId: blockId, el: el } }));
        if (scroll) setTimeout(function () { el.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'nearest' }); }, 60);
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

    function applyCustomCss(css) {
        let tag = document.getElementById('lumee-custom-css');
        if (!tag) { tag = document.createElement('style'); tag.id = 'lumee-custom-css'; document.head.appendChild(tag); }
        tag.textContent = css;
    }

    function applyCss(d) {
        if (typeof d.custom_css === 'string') applyCustomCss(d.custom_css);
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
        if (id === 'header' || id === 'footer') { hideBar(); return; }   // selectable, but no section actions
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
        // scroll: false = keep the scroll position (re-selecting after a section refresh)
        if (e.data.type === 'lumee:select-section') {
            clearBlock();
            select(e.data.id, e.data.scroll !== false);
        }
        if (e.data.type === 'lumee:select-block' && typeof e.data.sectionId === 'string' && typeof e.data.blockId === 'string') {
            select(e.data.sectionId, false);
            selectBlock(e.data.sectionId, e.data.blockId, e.data.scroll !== false);
        }
        if (e.data.type === 'lumee:section-refresh' && typeof e.data.id === 'string') refreshSection(e.data.id, e.data.nonce);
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

    // Hover and click are delegated from the document, so sections swapped in later work the same way
    let hoverSection = null, hoverBlock = null;
    const outermostSection = function (node) {
        // The section root under the pointer (header / footer included)
        return node && node.closest ? node.closest('[data-section-id]') : null;
    };
    document.addEventListener('mouseover', function (e) {
        if (bar.contains(e.target)) return;
        const sec = outermostSection(e.target);
        if (sec !== hoverSection) {
            if (hoverSection) hoverSection.classList.remove('lumee-hover');
            hoverSection = sec;
            if (sec) { sec.classList.add('lumee-hover'); showBar(sec); } else hideBar();
        }
        const blk = e.target.closest ? e.target.closest('[data-block-id]') : null;
        if (blk !== hoverBlock) {
            if (hoverBlock) hoverBlock.classList.remove('lumee-block-hover');
            hoverBlock = blk && sec && sec.contains(blk) ? blk : null;
            if (hoverBlock) hoverBlock.classList.add('lumee-block-hover');
        }
    });
    document.documentElement.addEventListener('mouseleave', function () {
        if (hoverSection) hoverSection.classList.remove('lumee-hover');
        if (hoverBlock) hoverBlock.classList.remove('lumee-block-hover');
        hoverSection = hoverBlock = null;
        hideBar();
    });
    function pick(e) {
        if (bar.contains(e.target)) return;
        const sec = outermostSection(e.target);
        if (!sec) return;
        const id = sec.dataset.sectionId;
        const blk = e.target.closest('[data-block-id]');
        if (blk && sec.contains(blk)) {
            // A block: select it (the section click doesn't also fire)
            e.stopPropagation();
            select(id, false);
            selectBlock(id, blk.dataset.blockId, false);
            window.parent.postMessage({ type: 'lumee:block-clicked', sectionId: id, blockId: blk.dataset.blockId }, '*');
            return;
        }
        clearBlock();
        select(id, false);
        window.parent.postMessage({ type: 'lumee:section-clicked', id: id }, '*');
    }
    document.addEventListener('click', pick);

    // ── Inline text editing (K5) ──
    let inlineOn = false;
    const plainOnly = (function () {
        try { const d = document.createElement('div'); d.contentEditable = 'plaintext-only'; return d.contentEditable === 'plaintext-only'; } catch (err) { return false; }
    })();
    const editables = function (root) {
        if (!root || !root.querySelectorAll) return [];
        const list = Array.prototype.slice.call(root.querySelectorAll('[data-lumee-edit]'));
        if (root.matches && root.matches('[data-lumee-edit]')) list.unshift(root);
        return list;
    };
    const editableOf = function (node) {
        const el = node && node.nodeType === 1 ? node : node && node.parentElement;
        const hit = el && el.closest ? el.closest('[data-lumee-edit]') : null;
        return hit && hit.classList.contains('lumee-editable') ? hit : null;
    };
    function applyInline(root) {
        editables(root).forEach(function (el) {
            if (inlineOn) {
                el.setAttribute('contenteditable', plainOnly ? 'plaintext-only' : 'true');
                el.setAttribute('spellcheck', 'false');
                el.classList.add('lumee-editable');
            } else {
                if (el === document.activeElement) el.blur();
                el.removeAttribute('contenteditable');
                el.removeAttribute('spellcheck');
                el.classList.remove('lumee-editable');
            }
        });
    }
    const timers = new Map();
    function sendEdit(el) {
        clearTimeout(timers.get(el));
        timers.delete(el);
        const field = el.getAttribute('data-lumee-edit') || '';
        if (!/^[a-z0-9_]{1,40}$/.test(field)) return;
        const sec = el.closest('[data-section-id]');
        if (!sec) return;
        const blk = el.closest('[data-block-id]');
        let value = el.innerText;
        if (!el.hasAttribute('data-lumee-multiline')) value = value.replace(/[\r\n]+/g, ' ');
        window.parent.postMessage({
            type: 'lumee:inline-edit',
            sectionId: sec.dataset.sectionId,
            blockId: blk && sec.contains(blk) ? blk.dataset.blockId : null,
            field: field,
            value: value,
        }, '*');
    }
    // A click inside an editable text places the caret: no link, no form, no carousel — but it still selects
    document.addEventListener('click', function (e) {
        if (!editableOf(e.target)) return;
        e.preventDefault();
        e.stopPropagation();
        pick(e);
    }, true);
    ['mousedown', 'pointerdown', 'touchstart', 'dragstart'].forEach(function (type) {
        document.addEventListener(type, function (e) {
            if (editableOf(e.target)) e.stopPropagation();
            if (type === 'dragstart' && editableOf(e.target)) e.preventDefault();
        }, { capture: true, passive: type !== 'dragstart' });
    });
    document.addEventListener('keydown', function (e) {
        const el = editableOf(e.target);
        if (!el) return;
        e.stopPropagation();   // the page's own shortcuts and carousels don't see typing
        if (e.key === 'Enter' && !el.hasAttribute('data-lumee-multiline')) { e.preventDefault(); el.blur(); }
        if (e.key === 'Escape') el.blur();
    }, true);
    document.addEventListener('paste', function (e) {
        const el = editableOf(e.target);
        if (!el) return;
        e.preventDefault();
        let text = (e.clipboardData || window.clipboardData).getData('text/plain') || '';
        if (!el.hasAttribute('data-lumee-multiline')) text = text.replace(/[\r\n]+/g, ' ');
        if (!document.execCommand || !document.execCommand('insertText', false, text)) {
            const sel = window.getSelection();
            if (!sel || !sel.rangeCount) return;
            const range = sel.getRangeAt(0);
            range.deleteContents();
            range.insertNode(document.createTextNode(text));
            range.collapse(false);
            el.dispatchEvent(new Event('input', { bubbles: true }));
        }
    }, true);
    document.addEventListener('drop', function (e) { if (editableOf(e.target)) e.preventDefault(); }, true);
    document.addEventListener('input', function (e) {
        const el = editableOf(e.target);
        if (!el) return;
        clearTimeout(timers.get(el));
        timers.set(el, setTimeout(function () { sendEdit(el); }, 300));
    }, true);
    document.addEventListener('focusout', function (e) {
        const el = editableOf(e.target);
        if (el && el === e.target) sendEdit(el);
    }, true);
    window.addEventListener('message', function (e) {
        if (e.source !== window.parent || !e.data || e.data.type !== 'lumee:inline-edit-enable') return;
        inlineOn = e.data.enabled === true;
        applyInline(document);
    });
    document.addEventListener('lumee:section-load', function (e) {
        const d = e.detail || {};
        if (inlineOn) applyInline(d.el || (d.id ? sectionEl(d.id) : null) || document);
    });

    // ── Single-section refresh ──
    function markers(id) {
        const open = 'lumee:section:' + id, close = '/lumee:section:' + id;
        const walker = document.createTreeWalker(document.documentElement, NodeFilter.SHOW_COMMENT);
        let start = null, node;
        while ((node = walker.nextNode())) {
            const v = node.nodeValue.trim();
            if (!start && v === open) start = node;
            else if (start && v === close) return { start: start, end: node };
        }
        return null;
    }
    const latest = {};
    async function refreshSection(id, nonce) {
        const reply = function (ok) { window.parent.postMessage({ type: 'lumee:section-refreshed', id: id, nonce: nonce, ok: ok }, '*'); };
        if (!/^[a-z0-9_-]{1,40}$/.test(id)) return reply(false);
        latest[id] = nonce;
        try {
            if (!markers(id)) return reply(false);
            const url = new URL(location.href);
            url.hash = '';
            url.searchParams.set('_preview', token);
            url.searchParams.set('_section', id);
            const res = await fetch(url.toString(), { credentials: 'same-origin', headers: { Accept: 'text/html' }, cache: 'no-store' });
            if (!res.ok) return reply(false);
            const html = await res.text();
            if (latest[id] !== nonce) return reply(true);   // a newer refresh of this section is on its way
            const m = markers(id);   // look again: the page may have changed while fetching
            if (!m) return reply(false);
            const tpl = document.createElement('template');
            tpl.innerHTML = html;
            const oldEl = (function () {
                for (let n = m.start.nextSibling; n && n !== m.end; n = n.nextSibling) if (n.nodeType === 1) return n.matches('[data-section-id]') ? n : (n.querySelector('[data-section-id]') || n);
                return null;
            })();
            // A block that rendered nothing before never pushed its styles / scripts (@once … @endif): reload the page
            if (!(oldEl && oldEl.matches('[data-section-id]')) && tpl.content.querySelector('[data-section-id]')) return reply(false);
            document.dispatchEvent(new CustomEvent('lumee:section-unload', { detail: { id: id, el: oldEl } }));
            if (hoverSection && oldEl && oldEl.contains(hoverSection)) { hoverSection = null; hideBar(); }
            if (hoverBlock && oldEl && oldEl.contains(hoverBlock)) hoverBlock = null;
            while (m.start.nextSibling && m.start.nextSibling !== m.end) m.start.parentNode.removeChild(m.start.nextSibling);
            const nodes = Array.prototype.slice.call(tpl.content.childNodes);
            m.end.parentNode.insertBefore(tpl.content, m.end);
            let newEl = null;
            nodes.forEach(function (n) {
                if (n.nodeType !== 1) return;
                fixLinks(n);
                if (!newEl) newEl = n.matches('[data-section-id]') ? n : (n.querySelector('[data-section-id]') || n);
            });
            if (selectedId) select(selectedId, false);
            if (selectedBlock && selectedBlock.sectionId === id) selectBlock(selectedBlock.sectionId, selectedBlock.blockId, false);
            document.dispatchEvent(new CustomEvent('lumee:section-load', { detail: { id: id, el: newEl } }));
            reply(true);
        } catch (err) {
            reply(false);
        }
    }

    window.parent.postMessage({ type: 'lumee:preview-ready', path: location.pathname }, '*');
})();
</script>
