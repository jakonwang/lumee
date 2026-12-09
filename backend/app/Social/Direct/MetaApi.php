<?php

namespace App\Social\Direct;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Meta Graph API for 社媒账号: sign-in (Facebook Login), the Pages and Instagram professional accounts behind it,
 * Instagram Reels (container → wait → publish), Facebook Page Reels (start → hosted file → finish) and their numbers.
 * Videos are fetched by Meta from a public URL.
 */
class MetaApi
{
    public const SCOPES = ['pages_show_list', 'pages_read_engagement', 'pages_manage_posts', 'instagram_basic', 'instagram_content_publish', 'business_management'];

    public static function configured(): bool
    {
        return (bool) config('services.meta_social.app_id') && (bool) config('services.meta_social.app_secret');
    }

    public function authorizeUrl(string $redirectUri, string $state): string
    {
        return 'https://www.facebook.com/'.$this->version().'/dialog/oauth?'.http_build_query([
            'client_id' => config('services.meta_social.app_id'), 'redirect_uri' => $redirectUri, 'state' => $state,
            'scope' => implode(',', self::SCOPES), 'response_type' => 'code',
        ]);
    }

    /** Code → long-lived user token */
    public function userToken(string $code, string $redirectUri): string
    {
        $short = $this->call(fn () => $this->http()->get($this->url('oauth/access_token'), [
            'client_id' => config('services.meta_social.app_id'), 'client_secret' => config('services.meta_social.app_secret'), 'redirect_uri' => $redirectUri, 'code' => $code,
        ]))['access_token'] ?? null;
        $long = $this->call(fn () => $this->http()->get($this->url('oauth/access_token'), [
            'grant_type' => 'fb_exchange_token', 'client_id' => config('services.meta_social.app_id'), 'client_secret' => config('services.meta_social.app_secret'), 'fb_exchange_token' => $short,
        ]))['access_token'] ?? null;

        return (string) ($long ?: $short ?: throw new SocialApiException('Meta 没有返回登录凭证'));
    }

    /**
     * The Pages the user manages (page tokens from a long-lived user token don't expire) and their Instagram accounts.
     *
     * @return array<int, array{platform: string, external_id: string, name: string, username: ?string, picture_url: ?string, token: string}>
     */
    public function accounts(string $userToken): array
    {
        $pages = $this->call(fn () => $this->http()->get($this->url('me/accounts'), [
            'access_token' => $userToken, 'limit' => 100,
            'fields' => 'id,name,access_token,picture{url},instagram_business_account{id,username,name,profile_picture_url}',
        ]))['data'] ?? [];
        $out = [];
        foreach ($pages as $p) {
            if (empty($p['access_token'])) {
                continue;
            }
            $out[] = ['platform' => 'facebook', 'external_id' => (string) $p['id'], 'name' => (string) $p['name'], 'username' => null,
                'picture_url' => $p['picture']['data']['url'] ?? null, 'token' => (string) $p['access_token']];
            if ($ig = $p['instagram_business_account'] ?? null) {
                $out[] = ['platform' => 'instagram', 'external_id' => (string) $ig['id'], 'name' => (string) ($ig['name'] ?? $ig['username'] ?? $p['name']),
                    'username' => $ig['username'] ?? null, 'picture_url' => $ig['profile_picture_url'] ?? null, 'token' => (string) $p['access_token']];
            }
        }

        return $out;
    }

    /** Instagram: a Reels container from a public video URL; returns its id */
    public function instagramContainer(string $igUserId, string $token, string $videoUrl, string $caption): string
    {
        return (string) $this->call(fn () => $this->http()->asForm()->post($this->url("{$igUserId}/media"), [
            'media_type' => 'REELS', 'video_url' => $videoUrl, 'caption' => $caption, 'share_to_feed' => 'true', 'access_token' => $token,
        ]))['id'];
    }

    /** Instagram: the container's status_code (IN_PROGRESS, FINISHED, ERROR, EXPIRED, PUBLISHED) */
    public function instagramContainerStatus(string $containerId, string $token): array
    {
        return $this->call(fn () => $this->http()->get($this->url($containerId), ['fields' => 'status_code,status', 'access_token' => $token]));
    }

    /** Instagram: publish a finished container; returns [media id, permalink] */
    public function instagramPublish(string $igUserId, string $containerId, string $token): array
    {
        $id = (string) $this->call(fn () => $this->http()->asForm()->post($this->url("{$igUserId}/media_publish"), ['creation_id' => $containerId, 'access_token' => $token]))['id'];
        $link = rescue(fn () => $this->call(fn () => $this->http()->get($this->url($id), ['fields' => 'permalink', 'access_token' => $token]))['permalink'] ?? null, null, false);

        return [$id, $link];
    }

    /** Facebook Page Reel from a public video URL, published at once; returns the video id */
    public function facebookReel(string $pageId, string $token, string $videoUrl, string $description): string
    {
        $start = $this->call(fn () => $this->http()->post($this->url("{$pageId}/video_reels"), ['upload_phase' => 'start', 'access_token' => $token]));
        $videoId = (string) ($start['video_id'] ?? throw new SocialApiException('Facebook 没有返回视频 ID'));
        $this->call(fn () => $this->http(300)->withHeaders(['Authorization' => 'OAuth '.$token, 'file_url' => $videoUrl])
            ->post($start['upload_url'] ?? 'https://rupload.facebook.com/video-upload/'.$this->version().'/'.$videoId));
        $this->call(fn () => $this->http()->asForm()->post($this->url("{$pageId}/video_reels"), [
            'upload_phase' => 'finish', 'video_id' => $videoId, 'video_state' => 'PUBLISHED', 'description' => $description, 'access_token' => $token,
        ]));

        return $videoId;
    }

    /** Facebook: processing state of a video ('ready', 'processing', 'error'…) */
    public function facebookVideoStatus(string $videoId, string $token): array
    {
        $s = $this->call(fn () => $this->http()->get($this->url($videoId), ['fields' => 'status,permalink_url', 'access_token' => $token]));

        return ['state' => (string) ($s['status']['video_status'] ?? ''), 'error' => $s['status']['processing_phase']['errors'][0]['message'] ?? null,
            'link' => isset($s['permalink_url']) ? 'https://www.facebook.com'.(str_starts_with($s['permalink_url'], '/') ? $s['permalink_url'] : '/'.$s['permalink_url']) : null];
    }

    /** @return array{views: ?int, likes: ?int, comments: ?int} */
    public function instagramStats(string $mediaId, string $token): array
    {
        $rows = $this->call(fn () => $this->http()->get($this->url("{$mediaId}/insights"), ['metric' => 'views,likes,comments', 'access_token' => $token]))['data'] ?? [];
        $v = collect($rows)->mapWithKeys(fn ($r) => [$r['name'] => (int) ($r['values'][0]['value'] ?? $r['total_value']['value'] ?? 0)]);

        return ['views' => $v['views'] ?? null, 'likes' => $v['likes'] ?? null, 'comments' => $v['comments'] ?? null];
    }

    /** @return array{views: ?int, likes: ?int, comments: ?int} */
    public function facebookStats(string $videoId, string $token): array
    {
        $v = $this->call(fn () => $this->http()->get($this->url($videoId), ['fields' => 'likes.summary(true).limit(0),comments.summary(true).limit(0)', 'access_token' => $token]));
        $views = rescue(fn () => collect($this->call(fn () => $this->http()->get($this->url("{$videoId}/video_insights"), ['metric' => 'blue_reels_play_count', 'access_token' => $token]))['data'] ?? [])
            ->first()['values'][0]['value'] ?? null, null, false);

        return ['views' => $views === null ? null : (int) $views, 'likes' => isset($v['likes']['summary']['total_count']) ? (int) $v['likes']['summary']['total_count'] : null,
            'comments' => isset($v['comments']['summary']['total_count']) ? (int) $v['comments']['summary']['total_count'] : null];
    }

    private function version(): string
    {
        return (string) config('services.meta_social.version', 'v26.0');
    }

    private function url(string $path): string
    {
        return 'https://graph.facebook.com/'.$this->version().'/'.$path;
    }

    private function http(int $timeout = 60): PendingRequest
    {
        return Http::acceptJson()->timeout($timeout)->connectTimeout(10);
    }

    /** Graph errors: {error: {message, code, error_subcode, is_transient}}; code 190 = the sign-in is no longer valid */
    private function call(callable $send): array
    {
        try {
            /** @var Response $res */
            $res = $send();
        } catch (ConnectionException) {
            throw new SocialApiException('Meta 暂时连不上', transient: true);
        }
        $body = (array) $res->json();
        if ($res->successful() && ! isset($body['error'])) {
            return $body;
        }
        $e = (array) ($body['error'] ?? []);
        $msg = trim((string) ($e['error_user_msg'] ?? $e['message'] ?? '')) ?: 'HTTP '.$res->status();
        $code = (int) ($e['code'] ?? 0);

        throw new SocialApiException('Meta: '.mb_substr($msg, 0, 300),
            transient: ($e['is_transient'] ?? false) || $res->status() >= 500 || in_array($code, [1, 2, 4, 17, 32, 341, 613], true),
            reconnect: $code === 190 || $res->status() === 401);
    }
}
