<?php

namespace App\Social\Direct;

use App\Models\SocialAccount;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Connecting social accounts with the platforms' own sign-in. The admin asks for a sign-in URL (start); the platform
 * sends the browser back to one platform address (callback), which reads the accounts and keeps them under a one-time
 * ticket; the admin page — signed in, in the store it started from — redeems the ticket (complete). So a sign-in link
 * sent by someone else can never attach accounts to a store the clicker doesn't own, nor the clicker's accounts to
 * someone else's store.
 */
class SocialConnect
{
    public const PROVIDERS = ['meta', 'google'];

    private const STATE_MINUTES = 15;

    private const TICKET_MINUTES = 10;

    public function __construct(private MetaApi $meta, private YouTubeApi $youtube) {}

    public static function configured(string $provider): bool
    {
        return match ($provider) {
            'meta' => MetaApi::configured(),
            'google' => YouTubeApi::configured(),
            default => false,
        };
    }

    public static function callbackUrl(string $provider): string
    {
        return rtrim((string) config('app.url'), '/')."/social/oauth/{$provider}/callback";
    }

    public function start(Store $store, User $user, string $provider): string
    {
        if (! self::configured($provider)) {
            throw new RuntimeException(__('平台还没有配置这个社媒的应用，请联系平台管理员'));
        }
        $state = Crypt::encryptString(json_encode(['store' => $store->id, 'user' => $user->id, 'provider' => $provider, 'exp' => now()->addMinutes(self::STATE_MINUTES)->timestamp, 'n' => Str::random(16)]));

        return $provider === 'meta' ? $this->meta->authorizeUrl(self::callbackUrl('meta'), $state) : $this->youtube->authorizeUrl(self::callbackUrl('google'), $state);
    }

    /** The platform answered: read the accounts, keep them under a ticket. Returns the admin URL to go back to. */
    public function callback(string $provider, array $query): string
    {
        $back = rtrim((string) config('lumee.admin_url'), '/').'/social/accounts';
        try {
            $state = json_decode(Crypt::decryptString((string) ($query['state'] ?? '')), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return $back.'?'.http_build_query(['error' => 'invalid']);
        }
        if (($state['provider'] ?? '') !== $provider || ($state['exp'] ?? 0) < now()->timestamp) {
            return $back.'?'.http_build_query(['error' => 'expired']);
        }
        if (! empty($query['error']) || empty($query['code'])) {
            return $back.'?'.http_build_query(['error' => 'cancelled']);
        }
        try {
            $accounts = $provider === 'meta' ? $this->metaAccounts((string) $query['code']) : $this->googleAccounts((string) $query['code']);
        } catch (SocialApiException $e) {
            report($e);

            return $back.'?'.http_build_query(['error' => 'failed', 'message' => mb_substr($e->getMessage(), 0, 200)]);
        }
        $ticket = Str::random(48);
        Cache::put("social-connect:{$ticket}", ['store' => $state['store'], 'user' => $state['user'], 'provider' => $provider, 'accounts' => Crypt::encryptString(json_encode($accounts))], now()->addMinutes(self::TICKET_MINUTES));

        return $back.'?'.http_build_query(['ticket' => $ticket]);
    }

    /**
     * The admin redeems the ticket: the accounts are saved to its store (signing in again refreshes them).
     *
     * @return array<int, SocialAccount>
     */
    public function complete(Store $store, User $user, string $ticket): array
    {
        $data = Cache::get('social-connect:'.$ticket);
        if (! is_array($data) || (int) $data['store'] !== $store->id || (int) $data['user'] !== $user->id) {
            throw new RuntimeException(__('授权已过期或不属于这个店铺，请重新连接'));
        }
        Cache::forget('social-connect:'.$ticket);
        $saved = [];
        foreach (json_decode(Crypt::decryptString($data['accounts']), true) as $a) {
            $account = SocialAccount::firstOrNew(['platform' => $a['platform'], 'external_id' => $a['external_id']]);
            $account->fill([
                'provider' => $data['provider'], 'name' => mb_substr($a['name'], 0, 200), 'username' => $a['username'] ? mb_substr($a['username'], 0, 120) : null,
                'picture_url' => $a['picture_url'] ? mb_substr($a['picture_url'], 0, 1000) : null, 'access_token' => $a['token'],
                'token_expires_at' => $a['expires_at'] ?? null, 'status' => 'active', 'error' => null, 'connected_by' => $user->id,
            ]);
            if (! empty($a['refresh_token'])) {
                $account->refresh_token = $a['refresh_token'];   // Google only sends one on the first consent
            }
            $account->save();
            $saved[] = $account;
        }

        return $saved;
    }

    private function metaAccounts(string $code): array
    {
        $accounts = $this->meta->accounts($this->meta->userToken($code, self::callbackUrl('meta')));
        if (! $accounts) {
            throw new SocialApiException(__('这个 Facebook 账号下没有可以发布的主页。Instagram 需要是专业账号并关联到一个 Facebook 主页'));
        }

        return $accounts;
    }

    private function googleAccounts(string $code): array
    {
        $t = $this->youtube->tokens($code, self::callbackUrl('google'));
        $channels = $this->youtube->channels($t['access_token']);
        if (! $channels) {
            throw new SocialApiException(__('这个 Google 账号还没有 YouTube 频道'));
        }

        return array_map(fn ($c) => $c + ['platform' => 'youtube', 'token' => $t['access_token'], 'refresh_token' => $t['refresh_token'],
            'expires_at' => now()->addSeconds($t['expires_in'] - 60)->toDateTimeString()], $channels);
    }
}
