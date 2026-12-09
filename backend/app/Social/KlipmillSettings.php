<?php

namespace App\Social;

use App\Models\Store;
use Illuminate\Support\Facades\Crypt;

/**
 * Which Klipmill account a store generates with: its own API key (stores.settings['klipmill']['api_key'], encrypted),
 * or — only for a store the platform admin owns — the platform's key from KLIPMILL_API_KEY. Other merchants never
 * spend the platform's points.
 */
class KlipmillSettings
{
    public static function ownKey(Store $store): ?string
    {
        $enc = $store->settings['klipmill']['api_key'] ?? null;

        return $enc ? rescue(fn () => Crypt::decryptString($enc), null, false) : null;
    }

    public static function platformAvailable(Store $store): bool
    {
        return (bool) config('services.klipmill.key') && (bool) $store->owner?->is_platform_admin;
    }

    public static function key(Store $store): ?string
    {
        return self::ownKey($store) ?: (self::platformAvailable($store) ? (string) config('services.klipmill.key') : null);
    }

    public static function client(Store $store): ?Klipmill
    {
        $key = self::key($store);

        return $key ? new Klipmill((string) config('services.klipmill.url'), $key) : null;
    }

    public static function save(Store $store, ?string $key): void
    {
        $settings = $store->settings ?? [];
        $settings['klipmill']['api_key'] = $key ? Crypt::encryptString($key) : null;
        $store->settings = $settings;
        $store->save();
    }

    /** @return array{connected: bool, own_key: bool, platform: bool, key_hint: ?string} */
    public static function status(Store $store): array
    {
        $own = self::ownKey($store);

        return [
            'connected' => (bool) self::key($store),
            'own_key' => (bool) $own,
            'platform' => ! $own && self::platformAvailable($store),
            'key_hint' => $own ? substr($own, 0, 10).'…' : null,
        ];
    }
}
