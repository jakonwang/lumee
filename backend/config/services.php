<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'stripe' => [
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        // Stripe Connect: each store is paid into its own Express account; the platform fee
        // is taken as an application fee. Off = every payment goes to the platform account (dev).
        'connect' => (bool) env('STRIPE_CONNECT', false),
        // Signing secret of the Connect webhook endpoint ("Events on connected accounts")
        'connect_webhook_secret' => env('STRIPE_CONNECT_WEBHOOK_SECRET'),
    ],

    // PayPal REST app (https://developer.paypal.com/dashboard/applications). mode: sandbox | live
    'paypal' => [
        'client_id' => env('PAYPAL_CLIENT_ID'),
        'secret' => env('PAYPAL_SECRET'),
        'mode' => env('PAYPAL_MODE', 'sandbox'),
        'webhook_id' => env('PAYPAL_WEBHOOK_ID'),
    ],

    // Airwallex (https://www.airwallex.com — Settings → Developer → API keys). env: demo | prod
    'airwallex' => [
        'client_id' => env('AIRWALLEX_CLIENT_ID'),
        'api_key' => env('AIRWALLEX_API_KEY'),
        'env' => env('AIRWALLEX_ENV', 'demo'),
        'webhook_secret' => env('AIRWALLEX_WEBHOOK_SECRET'),
    ],

    // Razorpay (https://dashboard.razorpay.com → Account & Settings → API keys). INR stores: UPI, cards, netbanking
    'razorpay' => [
        'key_id' => env('RAZORPAY_KEY_ID'),
        'key_secret' => env('RAZORPAY_KEY_SECRET'),
    ],

    // MoMo e-wallet, Vietnam (https://business.momo.vn → Integration info). VND orders. env: test | live
    'momo' => [
        'partner_code' => env('MOMO_PARTNER_CODE'),
        'access_key' => env('MOMO_ACCESS_KEY'),
        'secret_key' => env('MOMO_SECRET_KEY'),
        'env' => env('MOMO_ENV', 'test'),
    ],

    // ZaloPay, Vietnam (https://merchant.zalopay.vn → app_id, key1, key2). VND orders. env: sandbox | live
    'zalopay' => [
        'app_id' => env('ZALOPAY_APP_ID'),
        'key1' => env('ZALOPAY_KEY1'),
        'key2' => env('ZALOPAY_KEY2'),
        'env' => env('ZALOPAY_ENV', 'sandbox'),
    ],

    // Package tracking (https://api.17track.net — API key from the 17TRACK dashboard).
    // Webhook URL to set there: https://<platform host>/webhooks/17track
    'seventeen_track' => [
        'key' => env('SEVENTEEN_TRACK_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Lead finder: platform-wide fallbacks when a store hasn't set its own key
    // Google Maps lead search. With the platform key each store gets daily_requests real (uncached) Text Search calls a day.
    'google_places' => ['key' => env('GOOGLE_PLACES_KEY'), 'daily_requests' => env('GOOGLE_PLACES_DAILY_REQUESTS', 300)],

    // "Continue with Google" for shoppers (one OAuth client for the whole platform; redirect URI: {APP_URL}/auth/google/callback)
    'google_login' => [
        'client_id' => env('GOOGLE_LOGIN_CLIENT_ID'),
        'client_secret' => env('GOOGLE_LOGIN_CLIENT_SECRET'),
        'redirect_host' => env('GOOGLE_LOGIN_REDIRECT_HOST'),   // defaults to APP_URL
    ],
    // 社媒账号: merchants connect their own accounts and lumee posts through the platforms' APIs (one app each for the
    // whole platform). Redirect URI to register: {APP_URL}/social/oauth/{meta|google}/callback
    'meta_social' => ['app_id' => env('META_SOCIAL_APP_ID'), 'app_secret' => env('META_SOCIAL_APP_SECRET'), 'version' => env('META_GRAPH_VERSION', 'v26.0')],
    'youtube' => ['client_id' => env('YOUTUBE_CLIENT_ID'), 'client_secret' => env('YOUTUBE_CLIENT_SECRET')],
    'anthropic' => ['key' => env('ANTHROPIC_API_KEY'), 'workspace' => env('ANTHROPIC_WORKSPACE_ID')],
    // Product research radar: Google Trends / Shopping through serpapi.com (stores can also set their own key)
    'serpapi' => ['key' => env('SERPAPI_KEY')],

    // Klipmill cloud (image-to-video for social videos). The key is only used by stores the platform admin owns;
    // other merchants enter their own Klipmill API key (Klipmill › 账号中心 › API Key). The API is served on the Klipmill
    // site itself; KLIPMILL_URL only overrides it (e.g. http://127.0.0.1:18300 for a local Klipmill cloud).
    'klipmill' => ['url' => env('KLIPMILL_URL') ?: 'https://www.klipmill.com', 'key' => env('KLIPMILL_API_KEY')],

];
