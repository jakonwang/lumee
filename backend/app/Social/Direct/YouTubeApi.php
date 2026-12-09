<?php

namespace App\Social\Direct;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * YouTube Data API v3 for 社媒账号: Google sign-in (offline: a refresh token), the user's channel, a resumable
 * upload (vertical videos up to 3 minutes become Shorts) and the numbers. Until the platform's Google project passes
 * YouTube's API audit, YouTube keeps every API upload private; the default upload quota is 100 a day per project.
 */
class YouTubeApi
{
    public const SCOPES = ['https://www.googleapis.com/auth/youtube.upload', 'https://www.googleapis.com/auth/youtube.readonly'];

    public static function configured(): bool
    {
        return (bool) config('services.youtube.client_id') && (bool) config('services.youtube.client_secret');
    }

    public function authorizeUrl(string $redirectUri, string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => config('services.youtube.client_id'), 'redirect_uri' => $redirectUri, 'response_type' => 'code', 'state' => $state,
            'scope' => implode(' ', self::SCOPES), 'access_type' => 'offline', 'prompt' => 'consent', 'include_granted_scopes' => 'true',
        ]);
    }

    /** @return array{access_token: string, refresh_token: ?string, expires_in: int} */
    public function tokens(string $code, string $redirectUri): array
    {
        return $this->token(['code' => $code, 'redirect_uri' => $redirectUri, 'grant_type' => 'authorization_code']);
    }

    /** @return array{access_token: string, refresh_token: ?string, expires_in: int} */
    public function refresh(string $refreshToken): array
    {
        return $this->token(['refresh_token' => $refreshToken, 'grant_type' => 'refresh_token']);
    }

    /** @return array<int, array{external_id: string, name: string, username: ?string, picture_url: ?string}> */
    public function channels(string $accessToken): array
    {
        $items = $this->call(fn () => Http::withToken($accessToken)->acceptJson()->timeout(30)->get('https://www.googleapis.com/youtube/v3/channels', ['part' => 'snippet', 'mine' => 'true']))['items'] ?? [];

        return array_map(fn ($c) => ['external_id' => (string) $c['id'], 'name' => (string) ($c['snippet']['title'] ?? $c['id']),
            'username' => $c['snippet']['customUrl'] ?? null, 'picture_url' => $c['snippet']['thumbnails']['default']['url'] ?? null], $items);
    }

    /** Upload a video (resumable, one piece); returns its id */
    public function upload(string $accessToken, string $bytes, string $title, string $description, array $tags): string
    {
        $meta = ['snippet' => ['title' => $title, 'description' => $description, 'tags' => array_slice($tags, 0, 15), 'categoryId' => '22'],
            'status' => ['privacyStatus' => 'public', 'selfDeclaredMadeForKids' => false]];
        $session = $this->raw(fn () => Http::withToken($accessToken)->timeout(60)->withHeaders(['X-Upload-Content-Type' => 'video/mp4', 'X-Upload-Content-Length' => (string) strlen($bytes)])
            ->post('https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&part=snippet,status', $meta));
        $location = $session->header('Location') ?: throw new SocialApiException('YouTube 没有返回上传地址', transient: true);
        $video = $this->call(fn () => Http::withToken($accessToken)->timeout(600)->withBody($bytes, 'video/mp4')->put($location));

        return (string) ($video['id'] ?? throw new SocialApiException('YouTube 没有返回视频 ID'));
    }

    /** @return array<string, array{views: ?int, likes: ?int, comments: ?int, privacy: ?string}> video id => numbers */
    public function stats(string $accessToken, array $ids): array
    {
        $items = $this->call(fn () => Http::withToken($accessToken)->acceptJson()->timeout(30)->get('https://www.googleapis.com/youtube/v3/videos', ['part' => 'statistics,status', 'id' => implode(',', $ids)]))['items'] ?? [];
        $n = fn ($v) => $v === null ? null : (int) $v;

        return collect($items)->mapWithKeys(fn ($v) => [$v['id'] => ['views' => $n($v['statistics']['viewCount'] ?? null), 'likes' => $n($v['statistics']['likeCount'] ?? null),
            'comments' => $n($v['statistics']['commentCount'] ?? null), 'privacy' => $v['status']['privacyStatus'] ?? null]])->all();
    }

    private function token(array $params): array
    {
        $t = $this->call(fn () => Http::asForm()->acceptJson()->timeout(30)->post('https://oauth2.googleapis.com/token', $params + [
            'client_id' => config('services.youtube.client_id'), 'client_secret' => config('services.youtube.client_secret'),
        ]));

        return ['access_token' => (string) ($t['access_token'] ?? throw new SocialApiException('Google 没有返回登录凭证')),
            'refresh_token' => $t['refresh_token'] ?? null, 'expires_in' => (int) ($t['expires_in'] ?? 3600)];
    }

    private function call(callable $send): array
    {
        return (array) $this->raw($send)->json();
    }

    /** Google errors: {error: {code, message, errors: [{reason}]}} or, for tokens, {error: "invalid_grant", error_description} */
    private function raw(callable $send): Response
    {
        try {
            /** @var Response $res */
            $res = $send();
        } catch (ConnectionException) {
            throw new SocialApiException('YouTube 暂时连不上', transient: true);
        }
        if ($res->successful()) {
            return $res;
        }
        $e = $res->json('error');
        $reason = is_array($e) ? (string) ($e['errors'][0]['reason'] ?? '') : (string) $e;
        $msg = is_array($e) ? (string) ($e['message'] ?? '') : (string) ($res->json('error_description') ?? $e);
        $msg = trim(strip_tags($msg)) ?: 'HTTP '.$res->status();
        if (in_array($reason, ['quotaExceeded', 'uploadLimitExceeded', 'rateLimitExceeded', 'userRateLimitExceeded'], true)) {
            throw new SocialApiException('YouTube 今天的上传额度用完了，明天会自动再试', transient: true);
        }

        throw new SocialApiException('YouTube: '.mb_substr($msg, 0, 300), transient: $res->status() >= 500 || $res->status() === 429,
            reconnect: $res->status() === 401 || $reason === 'invalid_grant');
    }
}
