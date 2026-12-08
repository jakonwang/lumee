<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Platform-wide keys (payment providers, tracking, AI…) that platform staff set in the ops console
 * instead of the server .env. Saved values are encrypted and laid over config('services.*') on every
 * request and queued job, so the code that reads config() needs no change. Empty = the .env value.
 */
class PlatformSettings
{
    private const CACHE = 'platform-settings';

    /**
     * Groups of editable keys. type: secret (never sent back) | text | select | bool.
     * webhook: path the provider must call, shown so staff can paste it into the provider dashboard.
     */
    public const GROUPS = [
        'stripe' => ['label' => 'Stripe', 'webhook' => '/webhooks/stripe', 'fields' => [
            'services.stripe.secret' => ['label' => 'Secret key', 'type' => 'secret', 'env' => 'STRIPE_SECRET', 'hint' => 'sk_live_… / sk_test_…'],
            'services.stripe.webhook_secret' => ['label' => 'Webhook signing secret', 'type' => 'secret', 'env' => 'STRIPE_WEBHOOK_SECRET', 'hint' => 'whsec_…'],
            'services.stripe.connect' => ['label' => 'Stripe Connect', 'type' => 'bool', 'env' => 'STRIPE_CONNECT'],
            'services.stripe.connect_webhook_secret' => ['label' => 'Connect webhook signing secret', 'type' => 'secret', 'env' => 'STRIPE_CONNECT_WEBHOOK_SECRET', 'hint' => 'whsec_…'],
        ]],
        'paypal' => ['label' => 'PayPal', 'webhook' => '/webhooks/paypal', 'fields' => [
            'services.paypal.client_id' => ['label' => 'Client ID', 'type' => 'text', 'env' => 'PAYPAL_CLIENT_ID'],
            'services.paypal.secret' => ['label' => 'Secret', 'type' => 'secret', 'env' => 'PAYPAL_SECRET'],
            'services.paypal.mode' => ['label' => 'Mode', 'type' => 'select', 'env' => 'PAYPAL_MODE', 'options' => ['sandbox', 'live']],
            'services.paypal.webhook_id' => ['label' => 'Webhook ID', 'type' => 'text', 'env' => 'PAYPAL_WEBHOOK_ID'],
        ]],
        'airwallex' => ['label' => 'Airwallex', 'webhook' => '/webhooks/airwallex', 'fields' => [
            'services.airwallex.client_id' => ['label' => 'Client ID', 'type' => 'text', 'env' => 'AIRWALLEX_CLIENT_ID'],
            'services.airwallex.api_key' => ['label' => 'API key', 'type' => 'secret', 'env' => 'AIRWALLEX_API_KEY'],
            'services.airwallex.env' => ['label' => 'Environment', 'type' => 'select', 'env' => 'AIRWALLEX_ENV', 'options' => ['demo', 'prod']],
            'services.airwallex.webhook_secret' => ['label' => 'Webhook secret', 'type' => 'secret', 'env' => 'AIRWALLEX_WEBHOOK_SECRET'],
        ]],
        'razorpay' => ['label' => 'Razorpay', 'webhook' => null, 'fields' => [
            'services.razorpay.key_id' => ['label' => 'Key ID', 'type' => 'text', 'env' => 'RAZORPAY_KEY_ID'],
            'services.razorpay.key_secret' => ['label' => 'Key secret', 'type' => 'secret', 'env' => 'RAZORPAY_KEY_SECRET'],
        ]],
        // Payment results come back to each shop's own /webhooks/momo and /webhooks/zalopay (sent with every payment)
        'momo' => ['label' => 'MoMo', 'webhook' => null, 'fields' => [
            'services.momo.partner_code' => ['label' => 'Partner code', 'type' => 'text', 'env' => 'MOMO_PARTNER_CODE'],
            'services.momo.access_key' => ['label' => 'Access key', 'type' => 'text', 'env' => 'MOMO_ACCESS_KEY'],
            'services.momo.secret_key' => ['label' => 'Secret key', 'type' => 'secret', 'env' => 'MOMO_SECRET_KEY'],
            'services.momo.env' => ['label' => 'Environment', 'type' => 'select', 'env' => 'MOMO_ENV', 'options' => ['test', 'live']],
        ]],
        'zalopay' => ['label' => 'ZaloPay', 'webhook' => null, 'fields' => [
            'services.zalopay.app_id' => ['label' => 'App ID', 'type' => 'text', 'env' => 'ZALOPAY_APP_ID'],
            'services.zalopay.key1' => ['label' => 'Key1', 'type' => 'secret', 'env' => 'ZALOPAY_KEY1'],
            'services.zalopay.key2' => ['label' => 'Key2', 'type' => 'secret', 'env' => 'ZALOPAY_KEY2'],
            'services.zalopay.env' => ['label' => 'Environment', 'type' => 'select', 'env' => 'ZALOPAY_ENV', 'options' => ['sandbox', 'live']],
        ]],
        // Order, account and alert emails for every store. MAIL_MAILER=log on the server = nothing is really sent
        'mail' => ['label' => 'Email sending', 'webhook' => null, 'fields' => [
            'mail.default' => ['label' => 'Mailer', 'type' => 'select', 'env' => 'MAIL_MAILER', 'options' => ['smtp', 'log']],
            'mail.mailers.smtp.host' => ['label' => 'SMTP host', 'type' => 'text', 'env' => 'MAIL_HOST', 'hint' => 'smtp.gmail.com / smtp.resend.com / email-smtp.us-east-1.amazonaws.com'],
            'mail.mailers.smtp.port' => ['label' => 'SMTP port', 'type' => 'text', 'env' => 'MAIL_PORT', 'hint' => '587 (STARTTLS) / 465 (SSL)', 'cast' => 'int'],
            'mail.mailers.smtp.username' => ['label' => 'SMTP username', 'type' => 'text', 'env' => 'MAIL_USERNAME'],
            'mail.mailers.smtp.password' => ['label' => 'SMTP password / API key', 'type' => 'secret', 'env' => 'MAIL_PASSWORD'],
            'mail.from.address' => ['label' => 'From address', 'type' => 'text', 'env' => 'MAIL_FROM_ADDRESS', 'hint' => 'no-reply@lumee.shop (a domain the SMTP service has verified)'],
            'mail.from.name' => ['label' => 'From name', 'type' => 'text', 'env' => 'MAIL_FROM_NAME'],
        ]],
        'services' => ['label' => 'Other services', 'webhook' => null, 'fields' => [
            'services.seventeen_track.key' => ['label' => '17TRACK API key', 'type' => 'secret', 'env' => 'SEVENTEEN_TRACK_KEY'],
            'services.anthropic.key' => ['label' => 'Anthropic API key', 'type' => 'secret', 'env' => 'ANTHROPIC_API_KEY'],
            'services.serpapi.key' => ['label' => 'SerpApi key', 'type' => 'secret', 'env' => 'SERPAPI_KEY'],
            'services.google_places.key' => ['label' => 'Google Places key', 'type' => 'secret', 'env' => 'GOOGLE_PLACES_KEY'],
            'services.google_login.client_id' => ['label' => 'Google login client ID', 'type' => 'text', 'env' => 'GOOGLE_LOGIN_CLIENT_ID'],
            'services.google_login.client_secret' => ['label' => 'Google login client secret', 'type' => 'secret', 'env' => 'GOOGLE_LOGIN_CLIENT_SECRET'],
        ]],
    ];

    /** Config values as they came from .env, so a cleared setting falls back to them in long-running workers. */
    private static ?array $envDefaults = null;

    /** Keys this process has overridden (only those are put back when a saved value is cleared). */
    private static array $applied = [];

    public static function fields(): array
    {
        return collect(self::GROUPS)->flatMap(fn ($g) => $g['fields'])->all();
    }

    /** Lay the saved values over config(). Safe before migrations have run. */
    public static function apply(): void
    {
        $fields = self::fields();
        self::$envDefaults ??= collect($fields)->mapWithKeys(fn ($f, $key) => [$key => config($key)])->all();

        $saved = self::saved();
        $values = [];
        foreach ($fields as $key => $field) {
            if (array_key_exists($key, $saved)) {
                $values[$key] = self::cast($field, $saved[$key]);
                self::$applied[$key] = true;
            } elseif (isset(self::$applied[$key])) {
                $values[$key] = self::$envDefaults[$key];
                unset(self::$applied[$key]);
            }
        }
        if ($values) {
            // Mailers are built once and kept: rebuild them when the mail settings change (long-running queue workers)
            $mail = collect($values)->contains(fn ($v, $k) => str_starts_with($k, 'mail.') && config($k) !== $v);
            config($values);
            if ($mail && app()->resolved('mail.manager')) {
                app('mail.manager')->forgetMailers();
            }
        }
    }

    /** @return array<string, string> decrypted saved values, keyed by config key */
    public static function saved(): array
    {
        try {
            $rows = Cache::rememberForever(self::CACHE, fn () => DB::table('platform_settings')->pluck('value', 'key')->all());
        } catch (\Throwable) {
            return [];   // no table yet (fresh install, before migrate) or no database at all
        }

        $out = [];
        foreach ($rows as $key => $value) {
            try {
                $out[$key] = Crypt::decryptString($value);
            } catch (\Throwable) {
                // APP_KEY changed: the value can't be read, treat it as not set
            }
        }

        return $out;
    }

    /** Save (non-empty) or clear (null / '') values, then apply them. @param array<string, mixed> $values */
    public static function put(array $values): void
    {
        $fields = self::fields();
        foreach ($values as $key => $value) {
            if (! isset($fields[$key])) {
                continue;
            }
            if ($value === null || $value === '') {
                DB::table('platform_settings')->where('key', $key)->delete();
            } else {
                $value = $fields[$key]['type'] === 'bool' ? ($value ? '1' : '0') : trim((string) $value);
                DB::table('platform_settings')->updateOrInsert(['key' => $key], ['value' => Crypt::encryptString($value), 'updated_at' => now(), 'created_at' => now()]);
            }
        }
        Cache::forget(self::CACHE);
        self::apply();
    }

    /** Where each value comes from now: db | env | null (not set). */
    public static function source(string $key): ?string
    {
        if (array_key_exists($key, self::saved())) {
            return 'db';
        }

        $env = self::$envDefaults[$key] ?? config($key);

        return $env !== null && $env !== '' && $env !== false ? 'env' : null;
    }

    private static function cast(array $field, string $value): mixed
    {
        return match (true) {
            $field['type'] === 'bool' => $value === '1',
            ($field['cast'] ?? null) === 'int' => (int) $value,
            default => $value,
        };
    }
}
