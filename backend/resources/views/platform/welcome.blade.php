<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Lumée — Build your global online store</title>
    <link rel="icon" type="image/svg+xml" href="/brand/platform-mark.svg">
    <link rel="stylesheet" href="/css/platform-tokens.css">
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; background: var(--surface); color: var(--ink); font-family: var(--font-body); overflow-x: hidden; }
        a { color: inherit; text-decoration: none; }
        .nav { border-bottom: 1px solid var(--border); }
        .nav-inner { max-width: 1120px; margin: 0 auto; padding: 16px; display: flex; align-items: center; justify-content: space-between; }
        .brand { display: flex; align-items: center; gap: 10px; font-family: var(--font-display); font-weight: 700; font-size: 20px; }
        .brand img { width: 32px; height: 32px; }
        .nav-links { display: flex; gap: 8px; align-items: center; }
        .btn { display: inline-flex; align-items: center; justify-content: center; padding: 10px 22px; border-radius: 8px; font-weight: 600; font-size: 15px; transition: background .15s; }
        .btn-primary { background: var(--brand-600); color: #fff; }
        .btn-primary:hover { background: var(--brand-700); }
        .btn-ghost { color: var(--ink); }
        .btn-ghost:hover { background: var(--surface-muted); }
        .hero { background: var(--gradient-soft); }
        .hero-inner { max-width: 1120px; margin: 0 auto; padding: 88px 16px 72px; text-align: center; }
        .pill { display: inline-block; padding: 6px 14px; border-radius: 999px; background: var(--brand-50); border: 1px solid var(--brand-100); color: var(--brand-700); font-size: 13px; font-weight: 600; }
        h1 { font-family: var(--font-display); font-weight: 700; font-size: clamp(32px, 5.5vw, 54px); line-height: 1.15; letter-spacing: -0.02em; margin: 20px auto 16px; max-width: 760px; }
        h1 em { font-style: normal; color: var(--brand-600); }
        .lead { color: var(--ink-muted); font-size: 18px; line-height: 1.7; max-width: 560px; margin: 0 auto 32px; }
        .cta .btn { padding: 14px 34px; font-size: 16px; }
        .note { margin-top: 14px; font-size: 13px; color: var(--ink-muted); }
        .features { max-width: 1120px; margin: 0 auto 88px; padding: 0 16px; display: grid; grid-template-columns: repeat(4, 1fr); gap: 16px; }
        .feature { border: 1px solid var(--border); border-radius: var(--radius-card); padding: 24px; }
        .feature .ic { width: 40px; height: 40px; border-radius: 10px; background: var(--brand-50); color: var(--brand-600); display: flex; align-items: center; justify-content: center; margin-bottom: 14px; }
        .feature h3 { font-family: var(--font-display); font-size: 17px; margin: 0 0 6px; }
        .feature p { color: var(--ink-muted); font-size: 14px; line-height: 1.6; margin: 0; }
        footer { text-align: center; color: var(--ink-muted); font-size: 13px; padding: 32px 16px; border-top: 1px solid var(--border); }
        @media (max-width: 900px) { .features { grid-template-columns: repeat(2, 1fr); } }
        @media (max-width: 560px) { .features { grid-template-columns: 1fr; } .nav-links .btn-ghost { display: none; } .lead { font-size: 16px; } .hero-inner { padding-top: 56px; } }
    </style>
</head>
<body>
    <nav class="nav">
        <div class="nav-inner">
            <a class="brand" href="/"><img src="/brand/platform-mark.svg" alt="">Lumée</a>
            <div class="nav-links">
                <a class="btn btn-ghost" href="{{ config('lumee.admin_url') }}/login">Log in</a>
                <a class="btn btn-primary" href="{{ config('lumee.admin_url') }}/login">Start free</a>
            </div>
        </div>
    </nav>

    <section class="hero">
        <div class="hero-inner">
            <span class="pill">Global commerce · All-in-one store builder</span>
            <h1>Launch a store that <em>sells worldwide</em> in minutes</h1>
            <p class="lead">Run a site for every country from one admin. AI designs your storefront, and sourcing, payments, shipping and marketing all live in one place, so you can focus on growing.</p>
            <div class="cta"><a class="btn btn-primary" href="{{ config('lumee.admin_url') }}/login">Start free</a></div>
            <p class="note">14-day free trial · No credit card required</p>
        </div>
    </section>

    @php($icon = fn ($d) => '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$d.'</svg>')
    <section class="features">
        <div class="feature">
            <div class="ic">{!! $icon('<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18"/>') !!}</div>
            <h3>A site for every country</h3>
            <p>Mexico, Brazil, Europe, the Middle East… each market gets its own currency, language, prices and payment methods, with right-to-left layout for Arabic.</p>
        </div>
        <div class="feature">
            <div class="ic">{!! $icon('<path d="M12 3l2.5 5.5L20 11l-5.5 2.5L12 19l-2.5-5.5L4 11l5.5-2.5z"/>') !!}</div>
            <h3>One-click AI design</h3>
            <p>Describe what you want and AI builds complete pages in the local language and shopping style, or styles each region for you. Preview before you publish.</p>
        </div>
        <div class="feature">
            <div class="ic">{!! $icon('<path d="M4 5h16v14H4z"/><path d="M4 9h16M9 9v10"/>') !!}</div>
            <h3>Drag-and-drop editor · Seasonal themes</h3>
            <p>A modular editor with live preview. Design each country site on its own; holiday campaigns go live on schedule and switch back when they end.</p>
        </div>
        <div class="feature">
            <div class="ic">{!! $icon('<path d="M4 19V5M4 19h16M8 15l3-4 3 2 5-6"/>') !!}</div>
            <h3>Design with data</h3>
            <p>Design A/B tests, performance dashboards for every country site and weekly suggestions show which version sells better.</p>
        </div>
        <div class="feature">
            <div class="ic">{!! $icon('<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5M8 11h6M11 8v6"/>') !!}</div>
            <h3>Product research & sourcing</h3>
            <p>Find winning products with research radar, import them in one click, polish copy and images in the content workshop, and send purchase orders straight to suppliers.</p>
        </div>
        <div class="feature">
            <div class="ic">{!! $icon('<rect x="3" y="6" width="18" height="12" rx="2"/><path d="M3 10h18M7 15h3"/>') !!}</div>
            <h3>Global payments · Local methods</h3>
            <p>Cards, Apple Pay and PayPal, plus local methods like OXXO, Pix, Boleto, installments and cash on delivery.</p>
        </div>
        <div class="feature">
            <div class="ic">{!! $icon('<path d="M3 7l9-4 9 4-9 4-9-4z"/><path d="M3 7v10l9 4 9-4V7M12 11v10"/>') !!}</div>
            <h3>Orders, shipping & B2B</h3>
            <p>Manage every order in one place with tracking, returns and refunds, plus wholesale price lists, quotes and distributor catalogs.</p>
        </div>
        <div class="feature">
            <div class="ic">{!! $icon('<rect x="7" y="2" width="10" height="20" rx="2"/><path d="M11 18h2"/>') !!}</div>
            <h3>Built for mobile</h3>
            <p>Images sized for every screen, fast cached pages, filters and recently viewed, and shoppers can add your store to their home screen.</p>
        </div>
    </section>

    <footer>&copy; {{ date('Y') }} Lumée · Take every brand global</footer>
</body>
</html>
