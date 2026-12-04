{{--
    Luxe theme — fine-jewelry boutique style.
    Reuses Aurora's markup (it "extends" Aurora in config/themes.php) and only restyles it:
    a centred logo over the menu, generous white space, hairline rules with a touch of the accent (gold),
    a light high-contrast serif for headings, small tracked capitals for labels, solid ink buttons.
    Colours, fonts, corners, card style, picture ratio and spacing still come from the theme settings.
--}}
@extends('themes.aurora.layout')

@push('theme-overrides')
<style>
    :root {
        --gradient-metal: var(--ink);
        --gradient-gem: none;
        --gem-lavender: var(--ink);
        --gem-aqua: var(--rose-gold-300);
        --radius-card: 0px;
        --radius-pill: 0px;
        --tracking-wide: .28em;
        --shadow-soft: 0 18px 40px rgba(0, 0, 0, .06);
        --hairline: color-mix(in srgb, var(--ink) 12%, transparent);
        --gold: var(--gem-blush);
    }
    body { font-size: 15px; letter-spacing: .01em; }
    ::selection { background: var(--gold); color: var(--ink); }

    /* Type: light serif display, small tracked capitals for labels */
    .display { font-weight: 400; letter-spacing: -.005em; }
    .eyebrow { color: var(--ink-muted); font-size: 11px; letter-spacing: .32em; font-weight: 400; text-transform: uppercase; }
    .section { padding-block: 96px; }
    @media (max-width: 720px) { .section { padding-block: 64px; } }
    .section-head { margin-bottom: 52px; }
    .section-head h2 { font-size: clamp(30px, 3.4vw, 44px); font-weight: 400; }
    .section-head h2::after { content: ''; display: block; width: 40px; height: 1px; margin: 22px auto 0; background: var(--gold); }
    .prose { font-size: 16px; line-height: 1.9; }

    /* Announcement: a slim ink bar */
    .announce { background: var(--ink); color: var(--ivory); border: 0; font-size: 10.5px; letter-spacing: .28em; padding: 9px 16px; }
    a.announce:hover { text-decoration: none; opacity: .9; }

    /* Header: logo centred on top, menu centred below (desktop); menu · logo · icons on phones */
    header.site { background: color-mix(in srgb, var(--ivory) 94%, transparent); backdrop-filter: saturate(1.4) blur(10px); border-bottom: 1px solid var(--hairline); }
    header.site .wrap { display: grid; grid-template-columns: 1fr auto 1fr; grid-template-areas: "menu logo icons" "nav nav nav"; align-items: center; min-height: 0; padding-block: 22px 0; row-gap: 14px; column-gap: 16px; }
    .menu-btn { grid-area: menu; justify-self: start; }
    .logo { grid-area: logo; justify-self: center; font-size: 30px; letter-spacing: .32em; margin-inline-end: -.32em; font-weight: 400; color: var(--ink); text-align: center; }
    .header-right { display: contents; }
    .header-icons { grid-area: icons; justify-self: end; gap: 20px; }
    .header-icons svg { width: 20px; height: 20px; }
    nav.main { grid-area: nav; justify-content: center; letter-spacing: .24em; font-size: 11.5px; font-weight: 400; gap: 40px; padding-bottom: 14px; }
    nav.main a:hover { color: var(--ink); }
    .bag:hover { color: var(--ink); opacity: .65; }
    .bag-count { background: var(--ink); color: var(--ivory); font-size: 10px; min-width: 16px; height: 16px; top: -5px; right: -8px; }
    .has-sub .sub { border-radius: 0; border-color: var(--hairline); letter-spacing: .04em; margin-top: 14px; left: -24px; padding: 14px 0; }
    .has-sub .sub a { padding: 9px 24px; }
    .has-sub .sub a:hover { background: var(--surface-muted); }
    @media (max-width: 720px) {
        header.site .wrap { grid-template-columns: auto minmax(0, 1fr) auto; grid-template-areas: "menu logo icons"; padding-block: 12px; min-height: 60px; }
        .logo { position: static; transform: none; max-width: 100%; font-size: 19px; letter-spacing: .22em; margin-inline-end: -.22em; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .logo img { max-height: 36px; margin-inline: auto; }
        .header-icons { gap: 16px; }
    }
    @media (max-width: 520px) {
        .logo { font-size: 16px; letter-spacing: .16em; margin-inline-end: -.16em; }
        .header-icons { gap: 12px; }
        .header-icons a[href^="/account"] { display: none; }   /* in the menu drawer instead */
    }
    .drawer { background: var(--ivory); }
    .drawer > ul > li { border-color: var(--hairline); }
    .drawer > ul > li > a { font-weight: 400; letter-spacing: .02em; font-size: 24px; }
    .drawer > ul > li:last-child > a { font-family: var(--font-body); font-size: 12px; letter-spacing: .24em; text-transform: uppercase; }

    /* Buttons: solid ink rectangles that turn to an outline on hover */
    .btn { border-radius: 0; background: var(--ink); color: var(--ivory); border: 1px solid var(--ink); letter-spacing: .26em; font-size: 11.5px; font-weight: 400; padding: 15px 44px; min-height: 52px; }
    .btn:hover { filter: none; background: transparent; color: var(--ink); }
    .btn[disabled], .btn[disabled]:hover { background: var(--surface-muted); border-color: var(--hairline); color: var(--ink-muted); }
    .btn-ghost { background: transparent; color: var(--ink); border-color: var(--ink); }
    .btn-ghost:hover { background: var(--ink); color: var(--ivory); }
    .hero.has-img .btn, .ss-slide.has-img .btn { background: #fff; color: #111; border-color: #fff; }
    .hero.has-img .btn:hover, .ss-slide.has-img .btn:hover { background: transparent; color: #fff; }
    .field { border-radius: 0; border-color: var(--hairline); }
    .field:focus { border-color: var(--ink); box-shadow: none; }

    /* Hero & slideshow */
    .hero:not(.has-img) { background: var(--surface-muted); }
    .hero:not(.has-img)::before { display: none; }
    .hero h1, .hero h2 { font-weight: 400; letter-spacing: .01em; }
    .hero p { font-size: 16px; }
    .hero .eyebrow { margin-bottom: 4px; }
    .ss-slide { background: var(--surface-muted); }
    .ss-copy h2 { font-weight: 400; letter-spacing: .01em; font-size: clamp(34px, 5vw, 64px); }
    .ss-copy p { font-size: 16px; letter-spacing: .02em; margin-bottom: 32px; }
    .ss-dots button::before { inset: 11px 5px; border-radius: 0; box-shadow: none; }
    .ss-dots button[aria-current="true"]::before { border-radius: 0; }

    /* Marquee & trust bar: quiet tracked capitals */
    .marquee { font-size: 10.5px; letter-spacing: .26em; text-transform: uppercase; padding: 13px 0; }
    .marquee.m-primary { background: var(--ink); color: var(--ivory); }
    .marquee-group { gap: 40px; padding-inline-end: 40px; }
    .marquee-group b { color: var(--gold); opacity: 1; }
    .trust-bar { background: transparent; border-color: var(--hairline); }
    .trust-bar ul { font-size: 10.5px; letter-spacing: .22em; text-transform: uppercase; gap: 10px 44px; padding-block: 18px; color: var(--ink-muted); }
    .trust-bar li span { color: var(--gold); font-weight: 400; }

    /* Product cards: picture first, quiet caption */
    .grid { gap: 48px 28px; }
    .card .img { border-radius: 0; background: var(--surface-muted); }
    .card h3 { font-size: 14px; font-weight: 400; letter-spacing: .02em; margin-top: 18px; }
    .card .price { font-size: 13.5px; font-weight: 400; color: var(--ink-muted); }
    .card .badge { top: 14px; inset-inline-start: 14px; border-radius: 0; background: var(--ivory); color: var(--ink); border: 0; text-transform: uppercase; letter-spacing: .2em; font-weight: 400; font-size: 9.5px; padding: 5px 10px; }
    .cmp-pick { border-radius: 0; }
    .sw-dot { width: 16px; height: 16px; }
    @media (max-width: 900px) { .grid { gap: 36px 14px; } }
    .pill span, .field, .flash, .f-chip, .f-values.chips .f-check { border-radius: 0 !important; }

    /* Collections */
    .coll-grid { gap: 28px; }
    .coll-img { border-radius: 0; aspect-ratio: 4 / 5; }
    .coll-name { font-family: var(--font-display); font-weight: 400; font-size: 22px; margin-top: 16px; }
    .coll-name span { color: var(--gold); }
    .coll-head { padding: 72px 0 48px; }
    .coll-head h1 { font-weight: 400; }
    .toolbar { font-size: 11px; letter-spacing: .2em; text-transform: uppercase; padding-bottom: 16px; border-bottom: 1px solid var(--hairline); margin-bottom: 36px; }
    .toolbar select { border-radius: 0; border: 0; background: transparent; font-size: 12px; letter-spacing: .06em; text-transform: none; padding-inline: 4px; }
    .pager a, .pager span { border-radius: 0; border-color: var(--hairline); }
    .pager .current { background: var(--ink); border-color: var(--ink); color: var(--ivory); }
    .filters { font-size: 13.5px; }
    .f-group legend { font-size: 10.5px; letter-spacing: .24em; text-transform: uppercase; font-weight: 400; color: var(--ink); margin-bottom: 14px; }
    .f-group { padding-bottom: 20px; border-bottom: 1px solid var(--hairline); }
    .f-check input { accent-color: var(--ink); }
    .f-price input { border-radius: 0; border-color: var(--hairline); }
    .f-price button { border-radius: 0; letter-spacing: .2em; font-size: 11px; text-transform: uppercase; padding-block: 9px; }
    @media (max-width: 900px) {
        .filters summary { border-radius: 0; font-size: 11px; letter-spacing: .2em; text-transform: uppercase; font-weight: 400; }
        .filters[open] .filter-form { border-radius: 0; }
    }

    /* Product page */
    .pdp { gap: 80px; padding-block: 48px 72px; }
    .gallery { top: 150px; }
    .main-img, .thumb { border-radius: 0; }
    .thumbs { display: grid; grid-template-columns: repeat(auto-fill, minmax(58px, 1fr)); gap: 8px; overflow: visible; }
    .thumb { width: auto; border: 1px solid transparent; }
    .cmp-toggle { border-radius: 0 !important; }
    .thumb[aria-current="true"] { border-color: var(--ink); }
    .zoom-btn { border-radius: 0; box-shadow: none; }
    .pdp h1 { font-weight: 400; font-size: clamp(28px, 2.8vw, 38px); line-height: 1.2; margin: 14px 0 16px; letter-spacing: 0; }
    .pdp .price { font-size: 19px; color: var(--ink); letter-spacing: .02em; }
    .pdp .save { border-radius: 0; background: transparent; color: var(--ink); border: 1px solid var(--gold); font-size: 10.5px; letter-spacing: .14em; text-transform: uppercase; }
    .sale-banner { border-radius: 0; background: var(--surface-muted); color: var(--ink); }
    .opt legend { font-size: 10.5px; letter-spacing: .24em; text-transform: uppercase; color: var(--ink); }
    .opt legend span { text-transform: none; letter-spacing: .02em; font-size: 13px; }
    .pill span { padding: 10px 18px; font-size: 13px; border-color: var(--hairline); background: transparent; }
    .pill:hover span { border-color: var(--ink); }
    .pill input:checked + span { border-color: var(--ink); background: transparent; color: var(--ink); box-shadow: inset 0 0 0 1px var(--ink); }
    .pill.swatch span { border-radius: 50% !important; }
    .pill.swatch input:checked + span { box-shadow: 0 0 0 1px var(--ink); }
    .buy { max-width: 480px; }
    .buy-row .qty { border-radius: 0; border-color: var(--hairline); background: transparent; }
    .buy-row .btn { letter-spacing: .22em; }
    @media (max-width: 520px) { .buy-row .qty { width: 64px; } .buy-row .btn { letter-spacing: .14em; } }
    .wish-btn { border-radius: 0 !important; border-color: var(--hairline); width: 52px; }
    .perks { border-color: var(--hairline); padding-top: 24px; gap: 10px; font-size: 12px; letter-spacing: .08em; }
    .stock { font-size: 12.5px; letter-spacing: .04em; }
    @media (max-width: 860px) {
        .pdp { gap: 28px; padding-block: 0 48px; }
        .pdp h1 { font-size: 28px; }
        .m-dots span { border-radius: 0; height: 2px; width: 14px; }
        .m-dots span.on { width: 28px; border-radius: 0; }
        .sb-img { border-radius: 0; }
    }

    /* Features: a gold hairline instead of coloured dots */
    .features-section { background: transparent; border-color: var(--hairline); padding-block: 72px; }
    .feature .dot { width: 28px; height: 1px; border-radius: 0; background: var(--gold) !important; vertical-align: middle; }
    .feature h3 { font-weight: 400; font-size: 21px; margin-top: 20px; }
    .feature p { font-size: 13.5px; }

    /* Footer: ink panel */
    footer.site { margin-top: 56px; background: var(--ink); color: color-mix(in srgb, var(--ivory) 62%, transparent); border-top: 0; padding-top: 72px; }
    footer.site .footer-name { color: var(--ivory); font-size: 28px; letter-spacing: .32em; margin-inline-end: -.32em; }
    footer.site .tagline { color: color-mix(in srgb, var(--ivory) 62%, transparent); }
    footer.site .footer-links { color: var(--ivory); font-size: 11px; letter-spacing: .24em; gap: 6px 40px; }
    footer.site .footer-links a:hover { color: var(--gold); }
    footer.site .footer-top { padding-bottom: 48px; gap: 28px; }
    footer.site .footer-bottom { border-color: color-mix(in srgb, var(--ivory) 14%, transparent); font-size: 12px; }
    footer.site .lang-switch a { color: color-mix(in srgb, var(--ivory) 62%, transparent); }
    footer.site .lang-switch a[aria-current] { color: var(--ivory); }
    footer.site .currency-form select { border-radius: 0; background: transparent; color: var(--ivory); border-color: color-mix(in srgb, var(--ivory) 25%, transparent); }
    footer.site .currency-form option { color: #111; }
    footer.site :focus-visible { outline-color: var(--gold); }
    /* Footer columns, social links, newsletter and payment methods on the ink panel */
    footer.site { --footer-heading: var(--ivory); }
    footer.site .fcol summary { font-weight: 400; letter-spacing: .26em; }
    footer.site .fcol a:hover, footer.site .social a:hover { color: var(--gold); }
    footer.site .social a, footer.site .pay-list li { border-color: color-mix(in srgb, var(--ivory) 22%, transparent); }
    footer.site .foot-nl h2 { font-weight: 400; }
    footer.site .foot-nl .field { background: transparent; color: var(--ivory); border-color: color-mix(in srgb, var(--ivory) 30%, transparent); }
    footer.site .foot-nl .btn { background: var(--ivory); color: var(--ink); border-color: var(--ivory); }
    footer.site .foot-nl .btn:hover { background: transparent; color: var(--ivory); }
    @media (max-width: 720px) { footer.site .fcol { border-color: color-mix(in srgb, var(--ivory) 14%, transparent); } }

    /* Transparent header over the first picture: hairline-free, white type; announcement rotator keeps the ink bar */
    body.has-overlay-header header.site:not(.is-solid):not(:hover):not(:focus-within) .bag-count { background: #fff; color: #111; }
</style>
@endpush
