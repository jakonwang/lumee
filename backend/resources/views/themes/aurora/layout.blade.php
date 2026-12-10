<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ \App\I18n\Localization::dir() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @php
        // Canonical = the store's primary domain + this language's path (never a preview or alternate host);
        // an untranslated product or a market copy of the store's own site points to the original (Markets\Storefront::canonical)
        $l10n = app(\App\I18n\Localization::class);
        $seoPath = '/'.ltrim(preg_replace('#^'.preg_quote(ltrim($l10n->prefix(), '/'), '#').'(/|$)#', '', request()->path() === '/' ? '' : request()->path()), '/');
        $seoQuery = (int) request()->query('page') > 1 ? '?page='.(int) request()->query('page') : '';
        $seoCanonical = \App\Markets\Storefront::canonical($store, $seoPath).$seoQuery;
        $seoLanguages = \App\Markets\Storefront::languages($store);   // this market's languages (or the store's)
        $seoAlternates = \App\Markets\Storefront::alternates($store, $seoPath, request()->attributes->get(\App\Markets\Storefront::PRODUCT));
        $seoAbs = fn ($u) => $u && str_starts_with($u, '/') && ! str_starts_with($u, '//') ? $store->storefrontUrl().$u : $u;
        $seoImage = $seoAbs(trim($__env->yieldContent('og_image')));
    @endphp
    <title>@yield('title', $store->name)</title>
    <meta name="description" content="@yield('description', $store->name)">
    @if ($theme->preview || $__env->hasSection('noindex'))<meta name="robots" content="noindex">@endif
    <link rel="canonical" href="{{ $seoCanonical }}">
    {{-- Same page in every published language and every market (search engines show shoppers the right one) --}}
    {{-- …not on noindex pages (cart, account, empty lists): alternates there only lead crawlers to more of them --}}
    @unless ($__env->hasSection('single_site') || $__env->hasSection('noindex') || $theme->preview)   {{-- single_site: pages that exist on one site only (SEO landing pages) --}}
    @foreach ($seoAlternates as $alt)
        <link rel="alternate" hreflang="{{ $alt['hreflang'] }}" href="{{ $alt['href'].$seoQuery }}">
    @endforeach
    @endunless
    <meta property="og:site_name" content="{{ $store->name }}">
    <meta property="og:type" content="@yield('og_type', 'website')">
    <meta property="og:url" content="{{ $seoCanonical }}">
    <meta property="og:title" content="@yield('title', $store->name)">
    <meta property="og:description" content="@yield('description', $store->name)">
    @if ($seoImage)<meta property="og:image" content="{{ $seoImage }}">@endif
    <meta name="twitter:card" content="{{ $seoImage ? 'summary_large_image' : 'summary' }}">
    <link rel="icon" href="/favicon.png">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @unless ($theme->preview)
        {{-- Installable app: "Add to home screen" on phones --}}
        <link rel="manifest" href="/manifest.webmanifest">
        <meta name="theme-color" content="{{ $theme->setting('colors.primary') }}">
        <link rel="apple-touch-icon" href="/pwa-icon/180.png">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-capable" content="yes">{{-- older iPhones still read only this one --}}
    @endunless
    <link rel="stylesheet" href="/css/lumee-tokens.css">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="{{ $theme->fontsUrl() }}">
    {{-- Merchant colors & fonts. Values are validated hex colors / whitelisted font names (ThemeService). --}}
    <style>:root { {!! $theme->cssVariables() !!} }</style>
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body { margin: 0; background: var(--ivory); color: var(--ink); font-family: var(--font-body); font-size: 15px; line-height: 1.6; -webkit-font-smoothing: antialiased; text-rendering: optimizeLegibility; }
        h1, h2, h3 { text-wrap: balance; }
        :focus-visible { outline: 2px solid var(--rose-gold-500); outline-offset: 3px; }
        /* Blocks (any page): spacing and headings */
        .section { padding-block: 72px; }
        .section-head { text-align: center; margin-bottom: 44px; }
        .section-head h2 { font-size: clamp(28px, 3.6vw, 40px); line-height: 1.15; margin: 10px 0 0; }
        .prose { color: var(--ink-muted); line-height: 1.8; white-space: pre-line; }
        @media (max-width: 720px) { .section { padding-block: 48px; } }
        /* Blocks shown only on computers / only on phones (block setting "visibility") */
        .blk { display: contents; }
        @media (max-width: 720px) { .blk.vis-desktop { display: none; } }
        @media (min-width: 721px) { .blk.vis-mobile { display: none; } }
        /* Right-to-left pages: merchant text in another script (e.g. English perks on an Arabic site) keeps its own direction */
        [dir="rtl"] .perks > *, [dir="rtl"] .announcement, [dir="rtl"] .desc { unicode-bidi: plaintext; }
        a { color: inherit; text-decoration: none; }
        img { max-width: 100%; }
        .wrap { max-width: 1200px; margin: 0 auto; padding: 0 16px; }
        .announce { display: block; background: var(--rose-gold-100); color: var(--rose-gold-700); text-align: center; font-size: 12px; letter-spacing: .2em; padding: 8px 16px; text-transform: uppercase; }
        a.announce:hover { text-decoration: underline; }
        header.site { border-bottom: 1px solid var(--border); background: var(--surface); position: sticky; top: 0; z-index: 10; }
        header.site .wrap { display: flex; align-items: center; justify-content: space-between; min-height: 72px; padding-block: 10px; gap: 16px; }
        .logo { font-family: var(--font-display); font-size: 28px; letter-spacing: .25em; text-transform: uppercase; color: var(--rose-gold-700); line-height: 1.1; }
        .logo img { display: block; width: auto; max-width: 220px; object-fit: contain; }
        nav.main { display: flex; gap: 28px; font-size: 13px; letter-spacing: .15em; text-transform: uppercase; }
        nav.main { align-items: center; }
        nav.main > a, nav.main .has-sub > a { position: relative; display: inline-block; padding-block: 6px; }
        nav.main > a::after, nav.main .has-sub > a::after { content: ''; position: absolute; inset-inline: 0; bottom: 0; height: 1px; background: currentColor; transform: scaleX(0); transform-origin: left; transition: transform .3s ease; }
        nav.main > a:hover::after, nav.main .has-sub:hover > a::after { transform: scaleX(1); }
        nav.main a:hover { color: var(--rose-gold-500); }
        .eyebrow { font-size: 11px; letter-spacing: var(--tracking-wide); text-transform: uppercase; color: var(--rose-gold-500); }
        .display { font-family: var(--font-display); font-weight: 600; }
        .btn { display: inline-flex; align-items: center; justify-content: center; min-height: 48px; transition: background-color .25s, color .25s, border-color .25s, filter .25s; padding: 14px 36px; border-radius: var(--radius-pill); background: var(--gradient-metal); color: var(--on-primary); font-size: 13px; letter-spacing: .2em; text-transform: uppercase; border: none; cursor: pointer; }
        .btn:hover { filter: brightness(1.05); }
        footer.site { margin-top: 96px; border-top: 1px solid var(--border); padding: 56px 0 28px; text-align: center; color: var(--ink-muted); font-size: 13px; }
        .footer-top { display: grid; justify-items: center; gap: 24px; padding-bottom: 36px; }
        .footer-name { font-family: var(--font-display); font-size: 26px; letter-spacing: .18em; text-transform: uppercase; color: var(--ink); }
        .footer-bottom { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 14px 24px; padding-top: 22px; border-top: 1px solid var(--border); }
        .footer-prefs { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 24px; }
        .footer-prefs .lang-switch, .footer-prefs .currency-form { margin: 0; }
        @media (max-width: 720px) { .footer-bottom, .footer-prefs { justify-content: center; flex-direction: column; } }
        footer .rule { color: var(--rose-gold-300); letter-spacing: .3em; margin-bottom: 12px; }
        footer .tagline { font-size: 14px; color: var(--ink-muted); max-width: 460px; margin: 8px auto 0; line-height: 1.6; }
        .btn-block { display: block; width: 100%; text-align: center; }
        /* Product page buy button: one line, even with long labels ("Añadir a la cesta") */
        /* Product page columns may shrink below their content (a long row of thumbnails must not squeeze the buy box) */
        .pdp > * { min-width: 0; }
        /* Buy box first: the (often long) description moves below the options, buy button and perks */
        .pdp > div:not(.gallery) { display: flex; flex-direction: column; }
        .pdp > div:not(.gallery) > .desc { order: 1; margin-top: 28px; }
        .pdp > div:not(.gallery) > .price { margin-bottom: 22px; }
        .pdp > div:not(.gallery) > a, .pdp .sale-banner, .pdp .pdp-rating { align-self: flex-start; }
        .thumbs { scrollbar-width: thin; scrollbar-color: var(--border) transparent; }
        .buy-row .btn { padding-inline: 18px; letter-spacing: .12em; line-height: 1.25; text-align: center; }
        .btn-ghost { background: none; color: var(--rose-gold-700); border: 1px solid var(--rose-gold-300); }
        .header-right { display: flex; align-items: center; gap: 32px; }
        .header-icons { display: flex; align-items: center; gap: 22px; }
        .bag { position: relative; display: flex; color: var(--ink); padding: 6px; margin: -6px; }   /* 34×34 tap area */
        .visually-hidden { position: absolute !important; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; border: 0; }
        .footer-links a { display: inline-block; padding-block: 6px; }
        .logo { padding-block: 4px; }
        .bag:hover { color: var(--rose-gold-500); }
        .bag-count { position: absolute; top: -6px; right: -9px; min-width: 18px; height: 18px; padding: 0 5px; border-radius: 9px; background: var(--rose-gold-500); color: var(--on-primary); font-size: 11px; display: flex; align-items: center; justify-content: center; }
        .flash { margin-top: 20px; padding: 12px 16px; border-radius: 10px; background: var(--rose-gold-50); border: 1px solid var(--border); color: var(--rose-gold-700); font-size: 14px; }
        .flash-error { background: #FBEFF0; border-color: #F0CDD1; color: var(--danger); }
        .money { font-variant-numeric: tabular-nums; }
        .lang-switch { display: flex; justify-content: center; flex-wrap: wrap; gap: 6px 14px; margin-bottom: 14px; font-size: 13px; }
        .lang-switch a { color: var(--ink-muted); text-decoration: none; }
        .lang-switch a[aria-current] { color: var(--ink); font-weight: 600; }
        .currency-form { display: inline-flex; align-items: center; gap: 8px; margin-bottom: 16px; font-size: 13px; }
        .currency-form select { padding: 6px 10px; border-radius: 999px; border: 1px solid var(--border); background: var(--surface); color: var(--ink); }
        input, select, textarea { font: inherit; color: inherit; }
        button { font-family: inherit; }
        .field { display: block; width: 100%; padding: 12px 14px; border: 1px solid var(--border); border-radius: 10px; background: var(--surface); }
        .field:focus { outline: none; border-color: var(--rose-gold-500); box-shadow: 0 0 0 3px var(--rose-gold-100); }
        /* Desktop dropdowns: open on hover and on keyboard focus */
        .has-sub { position: relative; }
        .has-sub .caret { font-size: 9px; vertical-align: 2px; }
        .has-sub .sub {
            position: absolute; top: 100%; left: -18px; padding: 10px 0; min-width: 210px; margin-top: 8px;
            background: var(--surface); border: 1px solid var(--border); border-radius: 12px; box-shadow: var(--shadow-soft);
            display: none; flex-direction: column; text-transform: none; letter-spacing: .02em; font-size: 14px; z-index: 20;
        }
        .has-sub .sub::before { content: ''; position: absolute; left: 0; right: 0; top: -10px; height: 10px; }
        .has-sub:hover .sub, .has-sub:focus-within .sub { display: flex; }
        .has-sub .sub a { padding: 8px 18px; }
        .has-sub .sub a:hover { background: var(--rose-gold-50); }
        .menu-btn { display: none; background: none; border: none; padding: 6px; margin-inline-start: -6px; color: var(--ink); cursor: pointer; }
        .drawer-backdrop { position: fixed; inset: 0; background: rgba(0,0,0,.3); z-index: 40; }
        .drawer { position: fixed; top: 0; inset-inline-start: 0; bottom: 0; width: min(320px, 85vw); background: var(--surface); z-index: 41; padding: 56px 24px 24px; overflow-y: auto; box-shadow: 0 0 40px rgba(0,0,0,.15); }
        .drawer[hidden], .drawer-backdrop[hidden] { display: none; }
        .drawer-close { position: absolute; top: 12px; inset-inline-end: 14px; font-size: 28px; line-height: 1; background: none; border: none; color: var(--ink); cursor: pointer; padding: 4px 8px; }
        .drawer ul { list-style: none; margin: 0; padding: 0; }
        .drawer > ul > li { border-bottom: 1px solid var(--border); padding: 14px 0; }
        .drawer > ul > li > a { font-family: var(--font-display); font-size: 22px; }
        .drawer li ul { margin-top: 8px; padding-inline-start: 14px; }
        .drawer li ul a { display: block; padding: 6px 0; color: var(--ink-muted); }
        .footer-links { display: flex; flex-wrap: wrap; justify-content: center; gap: 4px 32px; color: var(--ink); font-size: 12px; letter-spacing: .14em; text-transform: uppercase; }
        .footer-links a:hover { color: var(--rose-gold-500); }
        @media (max-width: 720px) {
            nav.main { display: none; }
            .menu-btn { display: flex; }
            header.site .wrap { position: relative; }
            .logo { font-size: 20px; letter-spacing: .18em; position: absolute; left: 50%; transform: translateX(-50%); max-width: calc(100% - 300px); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .logo img { max-width: 100%; max-height: 40px; }
            .header-right, .header-icons { gap: 18px; }
        }
        /* Phones: four icons leave no room for a centered name, so the logo sits beside the menu button and shrinks */
        @media (max-width: 520px) {
            header.site .wrap { gap: 12px; min-height: 60px; }
            .logo { position: static; transform: none; flex: 1; min-width: 0; max-width: none; font-size: 17px; letter-spacing: .1em; }
            .header-right, .header-icons { gap: 14px; }
        }

        /* ── Theme settings › header: announcement colours and rotation ── */
        .announce.ann-ink { background: var(--ink); color: var(--ivory); }
        .announce.ann-primary { background: var(--rose-gold-500); color: var(--on-primary); }
        .announce.ann-accent { background: var(--gem-blush); color: var(--on-accent); }
        .announce.ann-soft { background: var(--rose-gold-100); color: var(--rose-gold-700); }
        .announce-rotator { position: relative; }
        .announce-rotator .ann-msg { display: block; }
        .announce-rotator .ann-msg[hidden] { display: none; }
        .announce-rotator .ann-msg.is-in { animation: ann-in .6s ease both; }
        a.ann-msg:hover { text-decoration: underline; }
        @keyframes ann-in { from { opacity: 0; transform: translateY(4px); } to { opacity: 1; transform: none; } }

        /* Header layouts (computers; phones keep menu · logo · icons) */
        @media (min-width: 721px) {
            header.site.hl-logo_left .wrap { display: flex; align-items: center; justify-content: space-between; min-height: 72px; padding-block: 10px; }
            header.site.hl-logo_left .header-right { display: flex; }
            header.site.hl-logo_left .logo { text-align: start; margin-inline-end: 0; }
            header.site.hl-logo_left nav.main { padding-bottom: 0; }
            header.site.hl-logo_center .wrap, header.site.hl-logo_center_menu_below .wrap { display: grid; grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr); align-items: center; column-gap: 24px; }
            header.site.hl-logo_center .wrap { grid-template-areas: "nav logo icons"; min-height: 72px; padding-block: 10px; row-gap: 0; }
            header.site.hl-logo_center_menu_below .wrap { grid-template-areas: "menu logo icons" "nav nav nav"; min-height: 0; padding-block: 20px 0; row-gap: 12px; }
            header.site.hl-logo_center .header-right, header.site.hl-logo_center_menu_below .header-right { display: contents; }
            header.site.hl-logo_center .logo, header.site.hl-logo_center_menu_below .logo { grid-area: logo; justify-self: center; text-align: center; }
            header.site.hl-logo_center nav.main { grid-area: nav; justify-self: start; justify-content: flex-start; flex-wrap: wrap; gap: 8px 24px; padding-bottom: 0; }
            header.site.hl-logo_center_menu_below nav.main { grid-area: nav; justify-content: center; padding-bottom: 12px; }
            header.site.hl-logo_center .header-icons, header.site.hl-logo_center_menu_below .header-icons { grid-area: icons; justify-self: end; }
        }
        /* Sticky: always (default), only when scrolling back up, or not at all */
        header.site.sticky-none { position: relative; }
        header.site.sticky-scroll_up { transition: transform .35s ease, background-color .3s, color .3s; }
        header.site.sticky-scroll_up.is-hidden { transform: translateY(-100%); }
        /* Transparent header over the home page's first hero / slideshow; solid again once it scrolls away */
        body.has-overlay-header header.site { margin-bottom: calc(-1 * var(--hdr-h, 73px)); transition: background-color .3s, border-color .3s, color .3s, transform .35s ease; }
        body.has-overlay-header header.site:not(.is-solid):not(:hover):not(:focus-within) { background: transparent; border-bottom-color: transparent; backdrop-filter: none; box-shadow: none; }
        body.overlay-light header.site:not(.is-solid):not(:hover):not(:focus-within) :is(.logo, nav.main, .bag, .menu-btn) { color: #fff; }
        body.overlay-light header.site:not(.is-solid):not(:hover):not(:focus-within) .has-sub .sub { color: var(--ink); }
        body.has-overlay-header main > .blk:first-child > .hero { padding-top: var(--hdr-h, 73px); }
        .logo .logo-inverse { display: none; }
        body.overlay-light header.site:not(.is-solid):not(:hover):not(:focus-within) .logo.has-inverse .logo-main { display: none; }
        body.overlay-light header.site:not(.is-solid):not(:hover):not(:focus-within) .logo.has-inverse .logo-inverse { display: block; }

        /* ── Theme settings › footer: columns, social links, newsletter, payment methods ── */
        .footer-cols { display: grid; grid-template-columns: minmax(0, 1.5fr) repeat(auto-fit, minmax(150px, 1fr)); gap: 32px 48px; text-align: start; padding-bottom: 48px; }
        .footer-cols .footer-name { font-size: 22px; }
        .footer-cols .tagline { margin-inline: 0; }
        .fcol summary { list-style: none; margin-bottom: 14px; font-size: 11px; letter-spacing: .2em; text-transform: uppercase; font-weight: 600; color: var(--footer-heading, var(--ink)); }
        .fcol summary::-webkit-details-marker { display: none; }
        .fcol ul { list-style: none; margin: 0; padding: 0; display: grid; gap: 4px; }
        .fcol a { display: inline-block; padding-block: 4px; }
        .fcol a:hover, .social a:hover { color: var(--rose-gold-500); }
        .social { display: flex; flex-wrap: wrap; gap: 10px; list-style: none; margin: 20px 0 0; padding: 0; }
        .footer-top .social { justify-content: center; margin-top: 0; }
        .social a { width: 38px; height: 38px; display: inline-flex; align-items: center; justify-content: center; border: 1px solid var(--border); border-radius: 50%; color: var(--footer-heading, var(--ink)); transition: color .2s, border-color .2s; }
        .social a:hover { border-color: currentColor; }
        .foot-nl { width: 100%; max-width: 440px; }
        .foot-nl h2 { font-family: var(--font-display); font-size: 20px; font-weight: 400; margin: 0 0 6px; color: var(--footer-heading, var(--ink)); }
        .foot-nl p { margin: 0 0 14px; }
        .foot-nl form { display: flex; gap: 8px; }
        .foot-nl .field { flex: 1; min-width: 0; padding-block: 10px; }
        .foot-nl .btn { min-height: 44px; padding: 10px 20px; }
        .footer-top .foot-nl { margin-inline: auto; }
        .pay-list { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 6px; }
        .pay-list li { padding: 3px 9px; border: 1px solid var(--border); border-radius: 4px; font-size: 11px; letter-spacing: .04em; }
        @media (min-width: 721px) { .fcol summary { pointer-events: none; } }
        @media (max-width: 720px) {
            .footer-cols { grid-template-columns: 1fr; gap: 0; padding-bottom: 28px; }
            .footer-cols .fcol-brand { padding-bottom: 24px; }
            .fcol { border-bottom: 1px solid var(--border); }
            .fcol summary { display: flex; justify-content: space-between; align-items: center; margin: 0; padding: 16px 0; cursor: pointer; }
            .fcol summary::after { content: '+'; font-size: 16px; font-weight: 400; letter-spacing: 0; }
            .fcol[open] summary::after { content: '\2212'; }
            .fcol ul { padding-bottom: 14px; }
            .footer-cols .foot-nl { padding-top: 24px; }
        }

        /* ── Theme settings › style › animation: blocks fade in as they scroll into view ── */
        .reveal-on [data-reveal] { opacity: 0; transform: translateY(14px); transition: opacity .7s ease, transform .7s cubic-bezier(.2,.6,.2,1); transition-delay: var(--rd, 0ms); }
        .reveal-on.reveal-expressive [data-reveal] { transform: translateY(32px); transition-duration: 1s, 1s; }
        .reveal-on [data-reveal].is-revealed { opacity: 1; transform: none; }
        /* Theme pictures with their own focal point on phones (media library) */
        @media (max-width: 720px) { [style*="--focal-m"] { object-position: var(--focal-m) !important; } }
    </style>
    @if (($revealMode = $theme->preview ? 'none' : ($theme->setting('style.animation') ?: 'none')) !== 'none')
        {{-- Only once the script can reveal them (and never for shoppers who ask for less motion) are blocks hidden --}}
        <script>if ('IntersectionObserver' in window && !(window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches)) document.documentElement.classList.add('reveal-on', 'reveal-{{ $revealMode === 'expressive' ? 'expressive' : 'subtle' }}');</script>
    @endif
    <script>
        /*
         * Section scripts: lumeeSection(selector, init, {select}) runs init(el) once per matching element (marked
         * data-init) on load and again inside a section the editor re-renders ("lumee:section-load"); the function
         * init returns is called on "lumee:section-unload" (timers, observers). {select(el, blockEl)} answers the
         * editor picking a block ("lumee:block-select"), e.g. a carousel scrolls to that slide.
         */
        /* Cart over fetch (cart drawer, quick add): resolves with the bag (GET /cart.json shape), rejects with a message */
        window.lumeePost = function (url, data) {
            var token = document.querySelector('meta[name="csrf-token"]');
            return fetch(url, { method: 'POST', body: data, credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': token ? token.content : '' } })
                .then(function (r) {
                    return r.json().catch(function () { return {}; }).then(function (j) {
                        if (r.ok) return j;
                        var errs = j && j.errors ? Object.values(j.errors) : [];
                        throw (errs[0] && errs[0][0]) || (j && j.message) || '';
                    });
                });
        };
        window.lumeeCartCount = function (n) {
            document.querySelectorAll('[data-bag]').forEach(function (a) {
                var c = a.querySelector('.bag-count');
                if (!c && n > 0) { c = document.createElement('span'); c.className = 'bag-count'; a.appendChild(c); }
                if (c) { c.textContent = n; c.hidden = !(n > 0); }
            });
        };
        window.lumeeAddToCart = function (data) {
            return window.lumeePost(@json(app(\App\I18n\Localization::class)->url('/cart/add')), data).then(function (cart) {
                window.lumeeCartCount(cart.count);
                if (cart.added && window.lumeeTrack) {
                    window.lumeeTrack('add_to_cart', { currency: @json($store->currency), value: Math.round(cart.added.price * cart.added.quantity) / 100,
                        items: [{ id: cart.added.id, name: cart.added.name, price: cart.added.price / 100, quantity: cart.added.quantity }] });
                }
                return cart;
            });
        };
        window.lumeeSection = function (sel, init, opts) {
            function all(root) {
                if (!root || !root.querySelectorAll) return [];
                var list = [].slice.call(root.querySelectorAll(sel));
                if (root.matches && root.matches(sel)) list.unshift(root);
                return list;
            }
            function run(root) {
                all(root).forEach(function (el) {
                    if (el.hasAttribute('data-init')) return;
                    el.setAttribute('data-init', '');
                    var done = init(el);
                    if (typeof done === 'function') el.lumeeCleanup = done;
                });
            }
            function rootOf(d) { return d && (d.el || (d.id && document.querySelector('[data-section-id="' + CSS.escape(d.id) + '"]'))); }
            if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { run(document); }); else run(document);
            document.addEventListener('lumee:section-load', function (e) { run(rootOf(e.detail)); });
            document.addEventListener('lumee:section-unload', function (e) {
                all(rootOf(e.detail)).forEach(function (el) { if (el.lumeeCleanup) el.lumeeCleanup(); el.lumeeCleanup = null; el.removeAttribute('data-init'); });
            });
            if (opts && opts.select) document.addEventListener('lumee:block-select', function (e) {
                var d = e.detail || {}, sec = d.sectionId && document.querySelector('[data-section-id="' + CSS.escape(d.sectionId) + '"]');
                var b = d.el || (sec && sec.querySelector('[data-block-id="' + CSS.escape(d.blockId || '') + '"]'));
                var host = b && b.closest(sel);
                if (host) opts.select(host, b);
            });
        };
    </script>
    @stack('head')
    {{-- Child themes (e.g. Fresh) restyle here: printed after page styles so they win --}}
    @stack('theme-overrides')
    {{-- Theme settings › style (corners, buttons, cards, spacing): after the theme's own styles --}}
    <style>{!! $theme->styleCss() !!}</style>
    @php $customCss = $theme->customCss(); @endphp
    @if ($customCss !== '' || $theme->preview)
        {{-- Theme settings › custom code: sanitized by App\Themes\CustomCss (can't close this tag or load other sites) --}}
        <style id="lumee-custom-css">{!! $customCss !!}</style>
    @endif
    @include('storefront.tracking')
</head>
@php
    // Theme settings › header. Every new setting defaults to today's look (older configs don't have them).
    $annMessages = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $theme->setting('header.announcement_messages')))));
    if (! $annMessages && $theme->setting('header.announcement_text')) {
        $annMessages = [$theme->setting('header.announcement_text')];   // the single announcement (older setting)
    }
    $annStyle = in_array($theme->setting('header.announcement_style'), ['ink', 'primary', 'accent', 'soft'], true) ? ' ann-'.$theme->setting('header.announcement_style') : '';
    $hdrLayout = $theme->setting('header.layout');
    $hdrSticky = $theme->setting('header.sticky') ?: 'always';
    // Transparent header: only on the home page, and only over a hero / slideshow that opens it. Light (white) text
    // over a picture or video, else the theme's own colours.
    $overlay = null;
    if ($theme->setting('header.transparent_on_home') && request()->routeIs('store.home', 'l.store.home', 'm.store.home')) {
        $first = $theme->sections()[0] ?? null;
        if ($first && $first['type'] === 'hero') {
            $fs = $first['settings'];
            $media = ! str_starts_with($fs['layout'] ?? 'full', 'split')
                && ($theme->image($fs['image'] ?? null) || preg_match('~\.(mp4|webm)$~i', (string) parse_url((string) ($fs['video_url'] ?? ''), PHP_URL_PATH)));
            $overlay = match ($fs['text_color'] ?? 'auto') { 'light' => 'light', 'dark' => 'dark', default => $media ? 'light' : 'dark' };
        } elseif ($first && $first['type'] === 'slideshow') {
            $overlay = $theme->image($first['blocks'][0]['settings']['image'] ?? null) ? 'light' : 'dark';
        }
    }
    $logoInverse = $overlay ? $theme->image($theme->setting('header.logo_inverse')) : null;
    $headerClasses = trim(implode(' ', array_filter([
        in_array($hdrLayout, ['logo_left', 'logo_center', 'logo_center_menu_below'], true) ? 'hl-'.$hdrLayout : '',
        $hdrSticky !== 'always' ? 'sticky-'.$hdrSticky : '',
    ])));
    // Theme settings › footer: social links (sanitized url fields), newsletter, the payment methods shoppers here can use
    $socialIcons = [
        'instagram' => ['Instagram', '<rect x="3" y="3" width="18" height="18" rx="5" fill="none" stroke="currentColor" stroke-width="1.6"/><circle cx="12" cy="12" r="4" fill="none" stroke="currentColor" stroke-width="1.6"/><circle cx="17.3" cy="6.7" r="1.1" fill="currentColor"/>'],
        'tiktok' => ['TikTok', '<path fill="currentColor" d="M16 3c.4 2.4 1.9 4 4.3 4.2v3.3a7.6 7.6 0 0 1-4.3-1.4v6.4A5.5 5.5 0 1 1 10.5 10v3.4a2.2 2.2 0 1 0 2.2 2.2V3H16z"/>'],
        'pinterest' => ['Pinterest', '<path fill="currentColor" d="M12 2a10 10 0 0 0-3.6 19.3c-.1-.8-.2-2 0-2.9l1.2-5s-.3-.6-.3-1.5c0-1.4.8-2.4 1.8-2.4.9 0 1.3.6 1.3 1.4 0 .9-.5 2.1-.8 3.3-.2 1 .5 1.8 1.5 1.8 1.8 0 3.1-1.9 3.1-4.6 0-2.4-1.7-4.1-4.2-4.1-2.9 0-4.5 2.1-4.5 4.4 0 .9.3 1.8.8 2.3.1.1.1.2.1.3l-.3 1.2c0 .2-.2.2-.4.1-1.3-.6-2.1-2.5-2.1-4 0-3.3 2.4-6.3 6.9-6.3 3.6 0 6.4 2.6 6.4 6 0 3.6-2.3 6.5-5.4 6.5-1.1 0-2.1-.6-2.4-1.2l-.7 2.5c-.2.9-.9 2.1-1.3 2.8A10 10 0 1 0 12 2z"/>'],
        'facebook' => ['Facebook', '<path fill="currentColor" d="M13.5 21v-7.5H16l.4-3H13.5V8.6c0-.9.3-1.5 1.5-1.5h1.6V4.4a21 21 0 0 0-2.3-.1c-2.3 0-3.8 1.4-3.8 3.9v2.3H8v3h2.5V21h3z"/>'],
        'youtube' => ['YouTube', '<path fill="currentColor" d="M21.6 7.2a2.5 2.5 0 0 0-1.8-1.8C18.2 5 12 5 12 5s-6.2 0-7.8.4A2.5 2.5 0 0 0 2.4 7.2 26 26 0 0 0 2 12a26 26 0 0 0 .4 4.8 2.5 2.5 0 0 0 1.8 1.8C5.8 19 12 19 12 19s6.2 0 7.8-.4a2.5 2.5 0 0 0 1.8-1.8A26 26 0 0 0 22 12a26 26 0 0 0-.4-4.8zM10 15V9l5.2 3L10 15z"/>'],
    ];
    $socials = array_filter(array_map(fn ($k) => $theme->setting("footer.$k") ?: null, array_combine(array_keys($socialIcons), array_keys($socialIcons))));
    $footColumns = $theme->setting('footer.layout') === 'columns';
    $footNewsletter = (bool) $theme->setting('footer.show_newsletter');
    $payNames = $theme->setting('footer.show_payment_icons')
        ? array_values(array_unique(array_filter(array_map('trim', explode(' · ', implode(' · ', app(\App\Themes\SectionData::class)->paymentNames())))))) : [];
    $storesLink = \App\Inventory\Locations::footerLink($store, $footerMenu);
    // Header / footer regions (theme editor): mega menus by top-level menu title, extra footer columns
    $megaBlocks = [];
    foreach ($theme->region('header') as $hb) {
        $mt = mb_strtolower(trim((string) ($hb['settings']['menu_title'] ?? '')));
        if ($hb['type'] === 'mega_menu' && $mt !== '' && ! isset($megaBlocks[$mt])) {
            $megaBlocks[$mt] = $hb;
        }
    }
    $megaFor = fn ($item) => $megaBlocks[mb_strtolower(trim((string) $item['title']))] ?? null;
    $footBlocks = $theme->region('footer');
    $searchOverlay = $theme->setting('header.search_style') === 'overlay';
    $cartDrawer = $theme->setting('cart.type') === 'drawer';
@endphp
<body{!! $overlay ? ' class="has-overlay-header overlay-'.$overlay.'"' : '' !!}>{{-- $overlay: "light" or "dark" --}}
    {{-- Editor preview: the header (announcement, header, phone menu) can be re-rendered alone (?_section=header) --}}
    @if ($theme->preview)<!--lumee:section:header-->@endif
    @if ($theme->setting('header.announcement_enabled') && $annMessages)
        @php($annLink = $theme->setting('header.announcement_link'))
        @if (count($annMessages) === 1)
            @if ($annLink)
                <a class="announce{{ $annStyle }}" href="{{ $annLink }}">{{ $annMessages[0] }}</a>
            @else
                <div class="announce{{ $annStyle }}">{{ $annMessages[0] }}</div>
            @endif
        @else
            {{-- Several announcements: one at a time, every 5 seconds; pauses on hover / focus and for reduced motion --}}
            <div class="announce announce-rotator{{ $annStyle }}" aria-live="off">
                @foreach (array_slice($annMessages, 0, 8) as $msg)
                    @if ($annLink)
                        <a class="ann-msg" href="{{ $annLink }}" @unless ($loop->first) hidden @endunless>{{ $msg }}</a>
                    @else
                        <div class="ann-msg" @unless ($loop->first) hidden @endunless>{{ $msg }}</div>
                    @endif
                @endforeach
            </div>
        @endif
    @endif

    <header class="site{{ $headerClasses !== '' ? ' '.$headerClasses : '' }}" data-section-id="header">
        <div class="wrap">
            @if ($mainMenu)
                <button type="button" class="menu-btn" aria-label="{{ __('Open menu') }}" aria-controls="drawer" aria-expanded="false">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
                </button>
            @endif
            <a class="logo{{ $logoInverse ? ' has-inverse' : '' }}" href="/" aria-label="{{ __(':store home', ['store' => $store->name]) }}">
                @if ($logoInverse)
                    {{-- Light logo while the header is transparent over the picture --}}
                    @if ($theme->logoUrl())
                        <img class="logo-main" src="{{ $theme->logoUrl() }}" alt="{{ $store->name }}" style="height: {{ (int) $theme->setting('header.logo_height') }}px">
                    @else
                        <span class="logo-main">{{ $store->name }}</span>
                    @endif
                    <img class="logo-inverse" src="{{ $logoInverse }}" alt="{{ $store->name }}" style="height: {{ (int) $theme->setting('header.logo_height') }}px">
                @elseif ($theme->logoUrl())
                    <img src="{{ $theme->logoUrl() }}" alt="{{ $store->name }}" style="height: {{ (int) $theme->setting('header.logo_height') }}px">
                @else
                    {{ $store->name }}
                @endif
            </a>
            <div class="header-right">
                <nav class="main" aria-label="{{ __('Main menu') }}">
                    @foreach ($mainMenu as $item)
                        @if ($mega = $megaFor($item))
                            @include($theme->view('partials.mega-menu'), ['item' => $item, 'mega' => $mega])
                        @elseif ($item['children'])
                            <div class="has-sub">
                                <a href="{{ $item['href'] }}" aria-haspopup="true">{{ $item['title'] }} <span class="caret" aria-hidden="true">▾</span></a>
                                <div class="sub">
                                    @foreach ($item['children'] as $child)
                                        <a href="{{ $child['href'] }}">{{ $child['title'] }}</a>
                                    @endforeach
                                </div>
                            </div>
                        @else
                            <a href="{{ $item['href'] }}">{{ $item['title'] }}</a>
                        @endif
                    @endforeach
                </nav>
                <div class="header-icons">
                <a class="bag" href="/search" aria-label="{{ __('Search') }}" title="{{ __('Search') }}"@if ($searchOverlay) data-search-open aria-controls="search-ov" aria-expanded="false"@endif>
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                </a>
                <a class="bag wish-link" href="/wishlist" aria-label="{{ __('Wishlist') }}" title="{{ __('Wishlist') }}">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M12 20s-7-4.4-9.2-9A5 5 0 0 1 12 6a5 5 0 0 1 9.2 5C19 15.6 12 20 12 20Z"/></svg>
                    <span class="bag-count wish-count" hidden></span>
                </a>
                <a class="bag" href="{{ $customer ? '/account' : '/account/login' }}" aria-label="{{ $customer ? __('My account') : __('Log in') }}" title="{{ $customer ? __('My account') : __('Log in') }}">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c1.5-4 4.5-6 8-6s6.5 2 8 6"/></svg>
                </a>
                <a class="bag" href="/cart" data-bag aria-label="{{ trans_choice('Shopping bag, :count item|Shopping bag, :count items', $cartCount) }}"@if ($cartDrawer) data-cart-open aria-controls="cart-drawer"@endif>
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M5 8h14l-1 12H6L5 8Z"/><path d="M9 8V6a3 3 0 0 1 6 0v2"/></svg>
                    @if ($cartCount > 0)<span class="bag-count">{{ $cartCount }}</span>@endif
                </a>
                </div>
            </div>
        </div>
        @if ($searchOverlay)
            @include($theme->view('partials.search-overlay'))
        @endif
    </header>

    @if ($mainMenu)
        {{-- Mobile navigation drawer --}}
        <div class="drawer-backdrop" hidden></div>
        <nav id="drawer" class="drawer" aria-label="{{ __('Menu') }}" hidden>
            <button type="button" class="drawer-close" aria-label="{{ __('Close menu') }}">×</button>
            <ul>
                @foreach ($mainMenu as $item)
                    @if ($mega = $megaFor($item))
                        @include($theme->view('partials.mega-menu'), ['item' => $item, 'mega' => $mega, 'megaMobile' => true])
                        @continue
                    @endif
                    <li>
                        <a href="{{ $item['href'] }}">{{ $item['title'] }}</a>
                        @if ($item['children'])
                            <ul>
                                @foreach ($item['children'] as $child)
                                    <li><a href="{{ $child['href'] }}">{{ $child['title'] }}</a></li>
                                @endforeach
                            </ul>
                        @endif
                    </li>
                @endforeach
                <li><a href="{{ $customer ? '/account' : '/account/login' }}">{{ $customer ? __('My account') : __('Log in') }}</a></li>
            </ul>
        </nav>

    @endif
    @if ($theme->preview)<!--/lumee:section:header-->@endif

    {{-- Field-level errors shown next to their field (e.g. the discount code) are left out here --}}
    @php($pageErrors = collect($errors->getMessages())->except('discount_code')->flatten())
    @if (session('status') || session('error') || $pageErrors->isNotEmpty())
        <div class="wrap">
            <div class="flash {{ session('error') || $pageErrors->isNotEmpty() ? 'flash-error' : '' }}">
                {{ session('error') ?? ($pageErrors->first() ?? session('status')) }}
            </div>
        </div>
    @endif

    <main>@yield('content')</main>

    @if ($theme->preview)<!--lumee:section:footer-->@endif
    <footer class="site{{ $footColumns ? ' footer-columns' : '' }}" data-section-id="footer">
        <div class="wrap">
            @if ($footColumns)
                {{-- Columns: each top-level footer menu item heads a column of its sub-items; single links share one column --}}
                @php($footLinks = array_values(array_filter($footerMenu, fn ($item) => ! $item['children'])))
                <div class="footer-cols">
                    <div class="fcol-brand">
                        <div class="footer-name">{{ $store->name }}</div>
                        @if ($theme->setting('footer.tagline'))
                            <div class="tagline">{{ $theme->setting('footer.tagline') }}</div>
                        @endif
                        @include($theme->view('partials.social-links'), ['socials' => $socials, 'icons' => $socialIcons])
                    </div>
                    @foreach ($footerMenu as $item)
                        @if ($item['children'])
                            <details class="fcol" open>
                                <summary>{{ $item['title'] }}</summary>
                                <ul>
                                    @foreach ($item['children'] as $child)
                                        <li><a href="{{ $child['href'] }}">{{ $child['title'] }}</a></li>
                                    @endforeach
                                </ul>
                            </details>
                        @endif
                    @endforeach
                    @if ($footLinks || $storesLink)
                        <details class="fcol" open>
                            <summary>{{ __('Quick links') }}</summary>
                            <ul>
                                @foreach ($footLinks as $item)
                                    <li><a href="{{ $item['href'] }}">{{ $item['title'] }}</a></li>
                                @endforeach
                                @if ($storesLink)<li><a href="/stores">{{ __('Find a store') }}</a></li>@endif
                            </ul>
                        </details>
                    @endif
                    @include($theme->view('partials.footer-columns-extra'), ['footBlocks' => $footBlocks, 'footColumns' => true])
                    @if ($footNewsletter)
                        @include($theme->view('partials.footer-newsletter'))
                    @endif
                </div>
            @else
            <div class="footer-top">
                <div class="footer-brand">
                    <div class="footer-name">{{ $store->name }}</div>
                    @if ($theme->setting('footer.tagline'))
                        <div class="tagline">{{ $theme->setting('footer.tagline') }}</div>
                    @endif
                </div>
                @if ($footerMenu || $storesLink)
                    <nav class="footer-links" aria-label="{{ __('Footer') }}">
                        @foreach ($footerMenu as $item)
                            <a href="{{ $item['href'] }}">{{ $item['title'] }}</a>
                            @foreach ($item['children'] as $child)
                                <a href="{{ $child['href'] }}">{{ $child['title'] }}</a>
                            @endforeach
                        @endforeach
                        @if ($storesLink)<a href="/stores">{{ __('Find a store') }}</a>@endif
                    </nav>
                @endif
                @if ($footBlocks)
                    <div class="footer-extra">@include($theme->view('partials.footer-columns-extra'), ['footBlocks' => $footBlocks, 'footColumns' => false])</div>
                @endif
                @include($theme->view('partials.social-links'), ['socials' => $socials, 'icons' => $socialIcons])
                @if ($footNewsletter)
                    @include($theme->view('partials.footer-newsletter'))
                @endif
            </div>
            @endif
            <div class="footer-bottom">
            <div class="footer-prefs">
                @if (count($seoLanguages) > 1)
                    {{-- Language picker: absolute links so they are not re-prefixed --}}
                    <nav class="lang-switch" aria-label="{{ __('Language') }}">
                        @foreach ($seoLanguages as $code)
                            <a href="{{ $store->storefrontUrl().$l10n->url($seoPath, $code) }}" hreflang="{{ $code }}" lang="{{ $code }}"
                               @if ($code === app()->getLocale()) aria-current="true" @endif>{{ \App\I18n\Localization::languages()[$code] }}</a>
                        @endforeach
                    </nav>
                @endif
                @php($regions = \App\Markets\Storefront::regions($store, $seoPath))
                @if ($regions)
                    {{-- Country/region: each market has its own prices and currency. Absolute URLs (not re-prefixed). --}}
                    <div class="currency-form region-form">
                        <label for="region-select">{{ __('Country/region') }}</label>
                        {{-- The pick is remembered, so the automatic country site never overrides it --}}
                        <select id="region-select" onchange="document.cookie = 'lumee_market_choice=' + this.selectedOptions[0].dataset.choice + '; path=/; max-age=31536000; samesite=lax'; location.href = this.value">
                            @foreach ($regions as $r)
                                <option value="{{ $r['href'] }}" data-choice="{{ $r['choice'] }}" @selected($r['current'])>{{ $r['label'] }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                @php($offered = \App\Currency\CurrencySettings::for($store)->offered())
                @if (count($offered) > 1)
                    <form method="post" action="/currency" class="currency-form">
                        @csrf
                        <label for="currency-select">{{ __('Currency') }}</label>
                        <select id="currency-select" name="currency" onchange="this.form.submit()">
                            @foreach ($offered as $code)
                                <option value="{{ $code }}" @selected($px->currency() === $code)>{{ $code }}</option>
                            @endforeach
                        </select>
                        <noscript><button type="submit">{{ __('Change') }}</button></noscript>
                    </form>
                @endif
            </div>
            <div class="footer-legal">&copy; {{ date('Y') }} {{ $store->name }}@if ($theme->setting('footer.show_powered_by')) · {{ __('Powered by Lumée') }} @endif</div>
            @if ($payNames)
                <ul class="pay-list" aria-label="{{ __('Payment methods') }}">
                    @foreach ($payNames as $name)<li>{{ $name }}</li>@endforeach
                </ul>
            @endif
            </div>
        </div>
    </footer>
    @if ($theme->preview)<!--/lumee:section:footer-->@endif

    @if ($cartDrawer)
        @include($theme->view('partials.cart-drawer'))
    @endif

    @if ($theme->preview)
        @include($theme->view('partials.preview'))
    @endif
    @include('storefront.popup')
    @include('storefront.market-suggest', ['suggestion' => $theme->preview ? null : \App\Markets\Storefront::suggestion($store, $seoPath)])
    <style>
        .wish-link { position: relative; }
        .wish-btn { flex: none; width: 48px; border: 1px solid var(--border); border-radius: var(--radius-btn, 999px); background: transparent; color: var(--ink); cursor: pointer; display: inline-flex; align-items: center; justify-content: center; }
        .wish-btn:hover { border-color: var(--rose-gold-500); color: var(--rose-gold-500); }
        .wish-btn[aria-pressed="true"] { color: var(--rose-gold-500); border-color: var(--rose-gold-500); }
        .wish-btn[aria-pressed="true"] path { fill: currentColor; }
    </style>
    <script>
        // Wishlist: kept in this browser (per store); hearts on product pages, count in the header
        window.lumeeWishlist = (function () {
            const key = 'lm_wishlist_{{ $store->id }}';
            const read = () => { try { return JSON.parse(localStorage.getItem(key) || '[]').filter((h) => typeof h === 'string').slice(0, 60); } catch (e) { return []; } };
            const write = (list) => { try { localStorage.setItem(key, JSON.stringify(list.slice(0, 60))); } catch (e) {} paint(); };
            function paint() {
                const list = read();
                document.querySelectorAll('.wish-count').forEach((el) => { el.textContent = list.length; el.hidden = !list.length; });
                document.querySelectorAll('[data-wish]').forEach((b) => b.setAttribute('aria-pressed', list.includes(b.dataset.wish) ? 'true' : 'false'));
            }
            document.addEventListener('click', (e) => {
                const b = e.target.closest('[data-wish]');
                if (!b) return;
                e.preventDefault();
                const list = read();
                const h = b.dataset.wish;
                write(list.includes(h) ? list.filter((x) => x !== h) : [h, ...list]);
            });
            document.addEventListener('DOMContentLoaded', paint);
            return { read, write, paint };
        })();
    </script>
    <script>
        // Theme settings › header, footer and animation. Header and footer scripts are root-scoped (lumeeSection), so
        // they bind again when the editor re-renders the header or footer alone.
        (function () {
            const calm = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
            const on = (el, ev, fn, opts, offs) => { el.addEventListener(ev, fn, opts); offs.push(() => el.removeEventListener(ev, fn, opts)); };

            lumeeSection('header.site', function (header) {
                const offs = [];

                // Phone menu drawer
                const btn = header.querySelector('.menu-btn'), drawer = document.getElementById('drawer'), backdrop = document.querySelector('.drawer-backdrop');
                if (btn && drawer && backdrop) {
                    const set = function (open) {
                        drawer.hidden = backdrop.hidden = !open;
                        btn.setAttribute('aria-expanded', String(open));
                        document.body.style.overflow = open ? 'hidden' : '';
                        if (open) drawer.querySelector('a, button, summary').focus(); else btn.focus();
                    };
                    on(btn, 'click', () => set(true), undefined, offs);
                    on(drawer.querySelector('.drawer-close'), 'click', () => set(false), undefined, offs);
                    on(backdrop, 'click', () => set(false), undefined, offs);
                    on(document, 'keydown', (e) => { if (e.key === 'Escape' && !drawer.hidden) set(false); }, undefined, offs);
                }

                // Transparent header: measured so the hero slides under it; solid once the hero has scrolled away
                if (document.body.classList.contains('has-overlay-header')) {
                    const measure = () => document.documentElement.style.setProperty('--hdr-h', header.offsetHeight + 'px');
                    measure();
                    on(window, 'resize', measure, undefined, offs);
                    const first = document.querySelector('main .blk [data-section-id]');
                    if (first && 'IntersectionObserver' in window) {
                        const io = new IntersectionObserver(function (entries) {
                            header.classList.toggle('is-solid', !entries[0].isIntersecting);
                        }, { rootMargin: '-' + header.offsetHeight + 'px 0px 0px 0px' });
                        io.observe(first);
                        offs.push(() => io.disconnect());
                    } else {
                        header.classList.add('is-solid');
                    }
                }

                // Header shown only when scrolling back up
                if (header.classList.contains('sticky-scroll_up')) {
                    let last = window.scrollY;
                    on(window, 'scroll', function () {
                        const y = window.scrollY;
                        header.classList.toggle('is-hidden', y > last && y > header.offsetHeight * 2 && !header.contains(document.activeElement));
                        last = y;
                    }, { passive: true }, offs);
                }

                // Several announcements: the next one every 5 seconds, paused while hovered or focused
                document.querySelectorAll('.announce-rotator').forEach(function (bar) {
                    const msgs = bar.querySelectorAll('.ann-msg');
                    let i = 0, paused = false;
                    if (calm || msgs.length < 2) return;
                    ['mouseenter', 'focusin'].forEach((e) => on(bar, e, () => { paused = true; }, undefined, offs));
                    ['mouseleave', 'focusout'].forEach((e) => on(bar, e, () => { paused = false; }, undefined, offs));
                    const timer = setInterval(function () {
                        if (paused || document.hidden) return;
                        msgs[i].hidden = true; msgs[i].classList.remove('is-in');
                        i = (i + 1) % msgs.length;
                        msgs[i].hidden = false; msgs[i].classList.add('is-in');
                    }, 5000);
                    offs.push(() => clearInterval(timer));
                });

                // Mega menus: aria-expanded follows hover / focus; Escape closes and returns to the menu item
                header.querySelectorAll('.has-mega').forEach(function (item) {
                    const link = item.querySelector(':scope > a');
                    const set = (open) => { link.setAttribute('aria-expanded', open ? 'true' : 'false'); if (!open) item.classList.remove('mega-open'); };
                    on(item, 'mouseenter', () => { item.classList.remove('mega-off'); set(true); }, undefined, offs);
                    on(item, 'mouseleave', () => { item.classList.remove('mega-off'); set(false); }, undefined, offs);
                    on(item, 'focusin', () => { if (!item.classList.contains('mega-off')) set(true); }, undefined, offs);
                    on(item, 'focusout', (e) => { if (!item.contains(e.relatedTarget)) { item.classList.remove('mega-off'); set(false); } }, undefined, offs);
                    on(item, 'keydown', (e) => { if (e.key === 'Escape') { item.classList.add('mega-off'); set(false); link.focus(); } }, undefined, offs);
                });

                // Search overlay: suggestions as you type, arrow keys through them, Enter opens one or searches
                const ov = header.querySelector('#search-ov'), opener = header.querySelector('[data-search-open]');
                if (ov && opener) {
                    const input = ov.querySelector('.so-input'), list = ov.querySelector('.so-results'), status = ov.querySelector('.so-status');
                    const t = JSON.parse(ov.dataset.text || '{}');
                    let timer = null, seq = 0, active = -1;
                    const options = () => [].slice.call(list.querySelectorAll('[role="option"]'));
                    const mark = (i) => {
                        const opts = options();
                        active = opts.length ? (i + opts.length) % opts.length : -1;
                        opts.forEach((o, j) => o.setAttribute('aria-selected', j === active ? 'true' : 'false'));
                        if (active >= 0) { input.setAttribute('aria-activedescendant', opts[active].id); opts[active].scrollIntoView({ block: 'nearest' }); } else input.removeAttribute('aria-activedescendant');
                    };
                    const open = function () {
                        ov.hidden = false; opener.setAttribute('aria-expanded', 'true');
                        input.focus(); input.select();
                    };
                    const close = function (back) {
                        if (ov.hidden) return;
                        ov.hidden = true; opener.setAttribute('aria-expanded', 'false'); input.setAttribute('aria-expanded', 'false');
                        if (back) opener.focus();
                    };
                    const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; };
                    const render = function (data, q) {
                        list.textContent = ''; active = -1; input.removeAttribute('aria-activedescendant');
                        let n = 0;
                        const group = function (key, items, withImg) {
                            if (!items || !items.length) return;
                            const g = el('div', 'so-group'); g.setAttribute('role', 'group');
                            const h = el('h3', '', t[key]); h.id = 'so-h-' + key; g.setAttribute('aria-labelledby', h.id); g.appendChild(h);
                            items.forEach(function (it) {
                                const a = el('a', 'so-opt'); a.href = it.url; a.id = 'so-opt-' + (n++); a.setAttribute('role', 'option'); a.setAttribute('aria-selected', 'false'); a.tabIndex = -1;
                                if (withImg) { const img = el('img'); img.alt = ''; img.loading = 'lazy'; if (it.image) img.src = it.image; a.appendChild(img); }
                                a.appendChild(el('span', '', it.title));
                                if (it.price) a.appendChild(el('span', 'so-price', it.price));
                                g.appendChild(a);
                            });
                            list.appendChild(g);
                        };
                        group('products', data.products, true);
                        const side = el('div');
                        list.appendChild(side);
                        const before = list.lastChild;
                        group('collections', data.collections, false);
                        group('pages', data.pages, false);
                        // collections + pages share the side column
                        while (before.nextSibling) side.appendChild(before.nextSibling);
                        if (!side.children.length) side.remove();
                        if (!n) list.appendChild(el('p', 'so-none', (t.none || '').replace(':q', q)));
                        const all = el('a', 'so-all', (t.all || '').replace(':q', q)); all.href = ov.querySelector('.so-form').action + '?q=' + encodeURIComponent(q);
                        list.appendChild(all);
                        input.setAttribute('aria-expanded', n ? 'true' : 'false');
                        status.textContent = n ? n + '' : (t.none || '').replace(':q', q);
                    };
                    const suggest = function () {
                        const q = input.value.trim(), mine = ++seq;
                        if (q.length < 2) { list.textContent = ''; input.setAttribute('aria-expanded', 'false'); return; }
                        fetch(ov.dataset.suggest + '?q=' + encodeURIComponent(q), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
                            .then((r) => r.json()).then((d) => { if (mine === seq) render(d, q); }).catch(() => {});
                    };
                    on(opener, 'click', (e) => { if (e.metaKey || e.ctrlKey || e.shiftKey) return; e.preventDefault(); if (ov.hidden) open(); else close(true); }, undefined, offs);
                    on(ov.querySelector('.so-close'), 'click', () => close(true), undefined, offs);
                    on(input, 'input', () => { clearTimeout(timer); timer = setTimeout(suggest, 220); }, undefined, offs);
                    on(input, 'keydown', function (e) {
                        if (e.key === 'ArrowDown') { e.preventDefault(); mark(active + 1); }
                        else if (e.key === 'ArrowUp') { e.preventDefault(); mark(active - 1); }
                        else if (e.key === 'Enter' && active >= 0) { e.preventDefault(); location.href = options()[active].href; }
                    }, undefined, offs);
                    on(document, 'keydown', (e) => { if (e.key === 'Escape' && !ov.hidden) close(true); }, undefined, offs);
                    on(document, 'click', (e) => { if (!ov.hidden && !ov.contains(e.target) && !opener.contains(e.target)) close(false); }, undefined, offs);
                    offs.push(() => clearTimeout(timer));
                }

                return () => offs.forEach((f) => f());
            }, { select: function (header, block) {
                // Editor: picking a mega menu block shows its panel until another block is picked
                header.querySelectorAll('.has-mega.mega-open').forEach((m) => m.classList.remove('mega-open'));
                if (block.classList.contains('has-mega')) block.classList.add('mega-open');
            } });

            // Footer columns fold away on phones
            lumeeSection('footer.site', function (footer) {
                if (window.matchMedia && matchMedia('(max-width: 720px)').matches) {
                    footer.querySelectorAll('details.fcol').forEach((d) => { d.open = false; });
                }
            });

            // Blocks fade in as they scroll into view (staggered when several arrive together)
            const root = document.documentElement;
            if (root.classList.contains('reveal-on')) {
                const step = root.classList.contains('reveal-expressive') ? 90 : 45;
                const io = new IntersectionObserver(function (entries) {
                    let n = 0;
                    entries.forEach(function (e) {
                        if (!e.isIntersecting) return;
                        e.target.style.setProperty('--rd', Math.min(n++, 6) * step + 'ms');
                        e.target.classList.add('is-revealed');
                        io.unobserve(e.target);
                    });
                }, { rootMargin: '0px 0px -8% 0px' });
                document.querySelectorAll('[data-reveal]').forEach((el) => io.observe(el));
            }
        })();
    </script>
    {{-- Block scripts (slideshow, countdowns, tabs…), after the page so they find their elements --}}
    @if (! $theme->preview && \App\Assistant\ShoppingAssistant::available($store))
        @include('storefront.assistant')
    @endif
    @stack('scripts')
    @unless ($theme->preview)
        <script>if ('serviceWorker' in navigator) window.addEventListener('load', function () { navigator.serviceWorker.register('/sw.js').catch(function () {}); });</script>
    @endunless
</body>
</html>
