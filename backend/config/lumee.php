<?php

return [
    // Root domain for free store subdomains: {handle}.{storefront_domain}
    // Locally *.localhost resolves to 127.0.0.1 in modern browsers.
    'storefront_domain' => env('LUMEE_STOREFRONT_DOMAIN', 'lumee.localhost'),

    // Scheme + port appended when building storefront URLs (handy for local dev)
    'storefront_scheme' => env('LUMEE_STOREFRONT_SCHEME', 'https'),
    'storefront_port' => env('LUMEE_STOREFRONT_PORT'),

    // Custom domains: merchants point a CNAME at this host (or an A record at server_ip)
    'cname_target' => env('LUMEE_CNAME_TARGET', 'stores.lumee.shop'),
    'server_ip' => env('LUMEE_SERVER_IP'),

    // Automatic HTTPS for custom domains (Caddy on-demand TLS). Caddy asks
    // GET /internal/tls/ask?domain=… before getting a certificate; only loopback
    // callers, or callers passing ?token=<this>, get an answer. See docs/https.md.
    'tls_ask_token' => env('LUMEE_TLS_ASK_TOKEN'),

    // Currencies a store can sell in (2-decimal currencies; Money assumes cents)
    'currencies' => ['USD', 'EUR', 'GBP', 'CAD', 'AUD', 'NZD', 'SGD', 'HKD', 'CNY', 'CHF', 'SEK', 'DKK', 'NOK', 'MXN', 'BRL', 'AED', 'SAR', 'IDR', 'PHP', 'THB', 'MYR', 'VND'],

    // Merchant admin SPA URL (linked from the platform landing page)
    'admin_url' => env('LUMEE_ADMIN_URL', 'http://localhost:5280'),
    // More admin origins allowed to frame storefront pages (theme editor preview), comma separated,
    // e.g. "https://admin.example.com,http://localhost:5173". Each must be scheme://host[:port].
    'admin_origins' => env('LUMEE_ADMIN_ORIGINS', ''),

    'payments' => [
        // Instant "test payment" option at checkout — never enable in production
        'test_gateway' => env('LUMEE_TEST_PAYMENTS', false),
    ],

    // Filesystem disk for product images ("public" locally; an S3/R2 disk in production)
    'media_disk' => env('LUMEE_MEDIA_DISK', 'public'),

    // Anonymous shoppers' catalog pages are served from cache for this many seconds (saving products, the theme… clears it)
    'page_cache' => [
        'enabled' => (bool) env('LUMEE_PAGE_CACHE', true),
        'ttl' => (int) env('LUMEE_PAGE_CACHE_TTL', 180),
    ],

    'trial_days' => 14,

    // Storefront languages (code => native name). Built-in storefront text exists for each
    // (lang/{code}.json; English is the source). Merchants translate their own content.
    'languages' => [
        'en' => 'English',
        'fr' => 'Français',
        'de' => 'Deutsch',
        'es' => 'Español',
        'it' => 'Italiano',
        'pt' => 'Português',   // Brazilian Portuguese (Brazil market)
        'ja' => '日本語',
        'ar' => 'العربية',      // right-to-left (Localization::dir)
        'th' => 'ไทย',          // Thailand market
        'id' => 'Bahasa Indonesia',   // Indonesia market
        'vi' => 'Tiếng Việt',   // Vietnam market
    ],
    // Theme new stores start with. Existing stores keep the theme they have.
    'default_theme' => env('LUMEE_DEFAULT_THEME', 'fresh'),
];
