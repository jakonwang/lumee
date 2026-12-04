{{--
    Maison theme — flagship fine / demi-fine jewelry.
    Reuses Aurora's markup (it "extends" Aurora in config/themes.php) and restyles it: fine gold hairlines,
    small widely tracked capitals for labels, a light high-contrast serif, solid ink buttons that turn to an
    outline on hover, quiet product cards with ink prices. Pages are 1440 px wide by default and blocks
    alternate colour scheme bands (ivory, champagne, ink), set per block in the editor.
    Colours, fonts, type scale, corners, card style, picture ratio and spacing still come from the theme
    settings (ThemeContext::styleCss is printed after this, so the merchant's choices win).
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
        --tracking-wide: .3em;
        --shadow-soft: 0 24px 48px rgba(0, 0, 0, .06);
        --gold: var(--gem-blush);
        --hairline: color-mix(in srgb, var(--ink) 12%, transparent);
        --gold-line: color-mix(in srgb, var(--gold) 70%, transparent);
    }
    body { font-size: 15px; letter-spacing: .01em; }
    ::selection { background: var(--gold); color: var(--ink); }
    .wrap { padding-inline: clamp(16px, 3vw, 40px); }

    /* Type: light serif display, small widely tracked capitals for labels */
    .display { font-weight: 400; letter-spacing: -.01em; }
    .eyebrow { color: var(--ink-muted); font-size: 10.5px; font-weight: 500; text-transform: uppercase; }
    .section { padding-block: 104px; }
    @media (max-width: 720px) { .section { padding-block: 64px; } }
    .section-head { margin-bottom: 56px; }
    .section-head h2 { font-size: clamp(30px, 3.4vw, 46px); font-weight: 400; line-height: 1.12; }
    .section-head h2::after { content: ''; display: block; width: 48px; height: 1px; margin: 24px auto 0; background: var(--gold-line); }
    .prose { font-size: 16px; line-height: 1.9; }

    /* Announcement: a slim ink bar with tracked capitals */
    .announce { background: var(--ink); color: var(--ivory); border: 0; font-size: 10.5px; letter-spacing: .3em; padding: 10px 16px; }
    a.announce:hover { text-decoration: none; opacity: .88; }

    /* Header: translucent ivory with a hairline; quiet tracked menu */
    header.site { background: color-mix(in srgb, var(--ivory) 92%, transparent); backdrop-filter: saturate(1.4) blur(12px); border-bottom: 1px solid var(--hairline); }
    .logo { font-size: 26px; letter-spacing: .34em; font-weight: 400; color: var(--ink); }
    nav.main { letter-spacing: .24em; font-size: 11px; font-weight: 500; gap: 36px; }
    nav.main a:hover, .bag:hover { color: var(--ink); opacity: .65; }
    .bag-count { background: var(--ink); color: var(--ivory); font-size: 10px; min-width: 16px; height: 16px; top: -5px; right: -8px; }
    .has-sub .sub { border-radius: 0; border-color: var(--hairline); letter-spacing: .04em; padding: 14px 0; }
    .has-sub .sub a { padding: 9px 24px; }
    .has-sub .sub a:hover { background: var(--surface-muted); }
    .drawer { background: var(--ivory); }
    .drawer > ul > li { border-color: var(--hairline); }
    .drawer > ul > li > a { font-family: var(--font-display); font-weight: 400; font-size: 24px; }
    /* Over the first full-width picture (header "transparent on home"): white text until it turns solid */
    body.has-overlay-header:not(.is-solid) header.site:not(.is-solid) { background: transparent; backdrop-filter: none; border-bottom-color: transparent; }
    body.has-overlay-header:not(.is-solid) header.site:not(.is-solid) :is(.logo, nav.main, .bag, .menu-btn, .header-icons a) { color: #fff; }
    body.has-overlay-header:not(.is-solid) header.site:not(.is-solid) .bag-count { background: #fff; color: #111; }

    /* Buttons: solid ink rectangles that turn to an outline on hover */
    .btn { border-radius: 0; background: var(--ink); color: var(--ivory); border: 1px solid var(--ink); letter-spacing: .28em; font-size: 11px; font-weight: 500; padding: 16px 44px; min-height: 52px; }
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
    .hero h1, .hero h2 { font-weight: 400; letter-spacing: 0; }
    .hero p { font-size: 16px; }
    .ss-slide { background: var(--surface-muted); }
    .ss-copy h2 { font-weight: 400; font-size: clamp(34px, 5vw, 68px); }
    .ss-dots button::before, .ss-dots button[aria-current="true"]::before { border-radius: 0; box-shadow: none; }

    /* Marquee & trust bar: tracked capitals, gold separators */
    .marquee { font-size: 10.5px; letter-spacing: .28em; text-transform: uppercase; padding: 13px 0; }
    .marquee.m-primary { background: var(--ink); color: var(--ivory); }
    .marquee-group b { color: var(--gold); opacity: 1; }
    .trust-bar { background: transparent; border-color: var(--hairline); }
    .trust-bar ul { font-size: 10.5px; letter-spacing: .22em; text-transform: uppercase; color: var(--ink-muted); }
    .trust-bar li span { color: var(--gold); font-weight: 400; }

    /* Product cards: picture first, a tracked title and an ink price */
    .grid { gap: 52px 28px; }
    .card .img { border-radius: 0; background: var(--surface-muted); }
    .card h3 { font-size: 12.5px; font-weight: 500; letter-spacing: .12em; text-transform: uppercase; margin-top: 18px; }
    .card .price { font-size: 13.5px; font-weight: 400; color: var(--ink); letter-spacing: .04em; }
    .card .badge { top: 14px; inset-inline-start: 14px; border-radius: 0; background: var(--ivory); color: var(--ink); border: 0; text-transform: uppercase; letter-spacing: .22em; font-weight: 500; font-size: 9px; padding: 5px 10px; }
    .sw-dot { width: 14px; height: 14px; }
    @media (max-width: 900px) { .grid { gap: 36px 14px; } }
    .pill span, .flash, .f-chip, .f-values.chips .f-check { border-radius: 0 !important; }

    /* Collections */
    .coll-img { border-radius: 0; }
    .coll-name { font-family: var(--font-display); font-weight: 400; font-size: 22px; margin-top: 16px; }
    .coll-head { padding: 80px 0 48px; }
    .coll-head h1 { font-weight: 400; }
    .toolbar { font-size: 10.5px; letter-spacing: .22em; text-transform: uppercase; padding-bottom: 16px; border-bottom: 1px solid var(--hairline); margin-bottom: 40px; }
    .toolbar select { border-radius: 0; border: 0; background: transparent; font-size: 12px; text-transform: none; }
    .f-group legend { font-size: 10.5px; letter-spacing: .24em; text-transform: uppercase; font-weight: 500; color: var(--ink); }
    .f-group { border-bottom: 1px solid var(--hairline); }
    .f-check input { accent-color: var(--ink); }

    /* Product page */
    .pdp { gap: 88px; padding-block: 48px 80px; }
    .main-img, .thumb { border-radius: 0; }
    .thumb[aria-current="true"] { border-color: var(--ink); }
    .pdp h1 { font-weight: 400; font-size: clamp(28px, 2.8vw, 40px); line-height: 1.18; letter-spacing: 0; }
    .pdp .price { font-size: 18px; color: var(--ink); letter-spacing: .04em; }
    .pdp .save { border-radius: 0; background: transparent; color: var(--ink); border: 1px solid var(--gold-line); font-size: 10px; letter-spacing: .16em; text-transform: uppercase; }
    .opt legend { font-size: 10.5px; letter-spacing: .24em; text-transform: uppercase; color: var(--ink); }
    .opt legend span { text-transform: none; letter-spacing: .02em; font-size: 13px; }
    .pill span { border-color: var(--hairline); background: transparent; }
    .pill:hover span { border-color: var(--ink); }
    .pill input:checked + span { border-color: var(--ink); background: transparent; color: var(--ink); box-shadow: inset 0 0 0 1px var(--ink); }
    .pill.swatch span { border-radius: 50% !important; }
    .buy-row .qty { border-radius: 0; border-color: var(--hairline); background: transparent; }
    .wish-btn { border-radius: 0 !important; border-color: var(--hairline); }
    .perks { border-color: var(--gold-line); padding-top: 24px; font-size: 12px; letter-spacing: .08em; }
    @media (max-width: 860px) { .pdp { gap: 28px; padding-block: 0 48px; } }

    /* Features: a gold hairline instead of coloured dots */
    .features-section { background: transparent; border-color: var(--hairline); }
    .feature .dot { width: 28px; height: 1px; border-radius: 0; background: var(--gold) !important; vertical-align: middle; }
    .feature h3 { font-family: var(--font-display); font-weight: 400; font-size: 21px; }

    /* Footer: ink panel with gold hover */
    footer.site { margin-top: 0; background: var(--ink); color: color-mix(in srgb, var(--ivory) 64%, transparent); border-top: 0; padding-top: 80px; }
    footer.site .footer-name { color: var(--ivory); font-size: 26px; letter-spacing: .34em; }
    footer.site .tagline { color: color-mix(in srgb, var(--ivory) 64%, transparent); }
    footer.site .footer-links { color: var(--ivory); font-size: 11px; letter-spacing: .24em; }
    footer.site a:hover { color: var(--gold); }
    footer.site .footer-bottom { border-color: color-mix(in srgb, var(--ivory) 14%, transparent); font-size: 12px; }
    footer.site .lang-switch a { color: color-mix(in srgb, var(--ivory) 64%, transparent); }
    footer.site .lang-switch a[aria-current] { color: var(--ivory); }
    footer.site .currency-form select, footer.site .field { border-radius: 0; background: transparent; color: var(--ivory); border-color: color-mix(in srgb, var(--ivory) 25%, transparent); }
    footer.site .currency-form option { color: #111; }
    footer.site :focus-visible { outline-color: var(--gold); }

    /* Editorial sections (phase 3: editorial hero, offset collage, image band, editorial slideshow, editorial product
       page). New rules only, on the new classes, in the neutral colour names (they follow the block's colour scheme). */
    .edh-heading { font-weight: 300; letter-spacing: -.03em; line-height: .96; }
    .edh.hs-xl .edh-heading { font-size: clamp(52px, 7.6vw, 124px); }
    .edh.hs-l .edh-heading { font-size: clamp(42px, 5.4vw, 84px); }
    .edh-heading::after { content: ''; display: block; width: 56px; height: 1px; margin-top: clamp(20px, 2.4vw, 32px); background: color-mix(in srgb, var(--color-accent) 70%, transparent); }
    .edh.l-overlap .edh-heading::after { display: none; }
    .edh-eyebrow::before, .oc-eyebrow::before, .oc-eyebrow::after, .ib-eyebrow::before { background: color-mix(in srgb, var(--color-accent) 70%, transparent); }
    .edh-caption { color: var(--color-accent); font-size: 10px; letter-spacing: .34em; }
    .edh-second { border-color: var(--color-surface, var(--color-bg)); box-shadow: none; }
    .edh-text { font-size: 16px; line-height: 1.9; }
    .edh-link, .eds-link { font-size: 10.5px; letter-spacing: .32em; padding-bottom: 8px; }
    .edh-link:hover { color: var(--color-text); border-color: var(--color-accent); }

    .eds-heading { font-weight: 300; letter-spacing: -.02em; }
    .eds-progress { height: 2px; background: color-mix(in srgb, var(--color-text) 62%, transparent); }
    .eds-fill { background: var(--color-accent); }
    .eds-counter { font-size: 10.5px; letter-spacing: .32em; }
    .eds-btn { border-radius: 0; width: 44px; height: 44px; }

    .oc-title { font-family: var(--font-body); font-size: 10.5px; font-weight: 500; letter-spacing: .28em; text-transform: uppercase; line-height: 1.6; }
    .oc-caption { font-size: 10px; letter-spacing: .2em; text-transform: uppercase; color: var(--color-text-muted); }
    .oc-heading { font-weight: 300; }
    .oc-img, .ib-media, .edh-main, .edh-second, .eds-media { border-radius: 0; }

    .ib-heading { font-weight: 300; }
    .ib-arrow { border-radius: 0; border-color: color-mix(in srgb, var(--color-text) 14%, transparent); }
    .ib-cap { font-size: 10px; letter-spacing: .26em; text-transform: uppercase; }
    /* The strip fades out at its trailing edge */
    .ib-track { -webkit-mask-image: linear-gradient(90deg, #000 calc(100% - 72px), transparent); mask-image: linear-gradient(90deg, #000 calc(100% - 72px), transparent); }
    [dir="rtl"] .ib-track { -webkit-mask-image: linear-gradient(270deg, #000 calc(100% - 72px), transparent); mask-image: linear-gradient(270deg, #000 calc(100% - 72px), transparent); }

    @media (min-width: 861px) {
        .pdp.pdp-editorial h1.display { font-weight: 300; font-size: clamp(36px, 3.8vw, 60px); line-height: 1.04; letter-spacing: -.02em; }
        .pdp.pdp-editorial h1.display::after { content: ''; display: block; width: 48px; height: 1px; margin-top: 22px; background: color-mix(in srgb, var(--color-accent) 70%, transparent); }
        .pdp.pdp-editorial .price { font-size: 17px; letter-spacing: .06em; }
        .pdp.pdp-editorial :is(.perks, .desc, .pdp-cmp), .pdp.pdp-editorial .pdp-acc, .pdp.pdp-editorial .pdp-acc:not(.pdp-acc + .pdp-acc) { border-color: color-mix(in srgb, var(--color-text) 12%, transparent); }
        .pdp.pdp-editorial .pdp-acc summary { font-size: 10.5px; letter-spacing: .26em; }
    }
</style>
@endpush
