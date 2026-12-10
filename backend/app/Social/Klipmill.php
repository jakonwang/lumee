<?php

namespace App\Social;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Klipmill cloud API, called with a Klipmill API key (kmk_…): upload a picture, start an image-to-video task,
 * read the task, download the result. Generation is billed in Klipmill points on the key's account.
 * Errors come back as {ok: false, code, error}; the message is Klipmill's own, already readable.
 */
class Klipmill
{
    public function __construct(private string $baseUrl, private string $key) {}

    /** @return array{fileId: string} */
    public function upload(string $bytes, string $mime): array
    {
        $res = $this->http(120)->withBody($bytes, $mime)->put($this->url('/api/v1/files'));

        return ['fileId' => (string) $this->json($res)['fileId']];
    }

    /** Start an image-to-video task; returns the job ({id, status, …}). */
    public function createVideo(string $imageFileId, string $prompt, string $aspectRatio, int $durationSec): array
    {
        $res = $this->http(60)->post($this->url('/api/v1/ai/jobs'), [
            'kind' => 'video', 'prompt' => $prompt, 'imageFileIds' => [$imageFileId],
            'aspectRatio' => $aspectRatio, 'durationSec' => $durationSec, 'purpose' => 'lumee-social-video',
        ]);

        return (array) $this->json($res)['job'];
    }

    /**
     * Stitch generated shots into one video, each kept to its length.
     *
     * @param  array<int, array{fileId: string, durationSec: int|float}>  $clips
     */
    public function compose(array $clips, string $aspectRatio): array
    {
        $res = $this->http(60)->post($this->url('/api/v1/ai/jobs'), ['kind' => 'compose', 'clips' => $clips, 'aspectRatio' => $aspectRatio, 'purpose' => 'lumee-social-video']);

        return (array) $this->json($res)['job'];
    }

    /**
     * Burn on-screen lines into a video at their times.
     *
     * @param  array<int, array{text: string, startSec: float, endSec: float}>  $captions
     */
    public function captions(string $videoFileId, array $captions): array
    {
        $res = $this->http(60)->post($this->url('/api/v1/ai/jobs'), [
            'kind' => 'watermark', 'videoFileId' => $videoFileId, 'options' => ['captions' => $captions, 'captionPosition' => 'bottom'], 'purpose' => 'lumee-social-video',
        ]);

        return (array) $this->json($res)['job'];
    }

    /** @return array{id: string, status: string, outputFileId?: string, outputMime?: string, error?: string} */
    public function job(string $id): array
    {
        return (array) $this->json($this->http(30)->get($this->url('/api/v1/ai/jobs/'.rawurlencode($id))))['job'];
    }

    public function download(string $fileId): string
    {
        $res = $this->http(300)->get($this->url('/api/v1/files/'.rawurlencode($fileId)));
        if (! $res->successful()) {
            $this->json($res);
        }

        return $res->body();
    }

    /**
     * Social accounts the key's computer can post to (GeeLark cloud phones). online=false: Klipmill isn't open on it.
     *
     * @return array{online: bool, accounts: array<int, array{uid: string, name: string, platform: string, group?: string}>}
     */
    public function publishAccounts(): array
    {
        $body = $this->json($this->http(150)->get($this->url('/api/v1/publish/accounts')));

        return ['online' => (bool) ($body['online'] ?? false), 'accounts' => (array) ($body['accounts'] ?? [])];
    }

    /**
     * Hand an uploaded video to the computer, which posts it through a GeeLark cloud phone (now, or at $scheduleAt).
     *
     * @return array{id: string, state: string, error?: string, link?: string}
     */
    public function publish(string $fileId, string $fileName, string $accountUid, string $caption, ?string $scheduleAt, string $sourceRef): array
    {
        $res = $this->http(150)->post($this->url('/api/v1/publish/posts'), array_filter([
            'fileId' => $fileId, 'fileName' => $fileName, 'accountUid' => $accountUid, 'caption' => $caption, 'scheduleAt' => $scheduleAt, 'sourceRef' => $sourceRef,
        ], fn ($v) => $v !== null));

        return (array) $this->json($res)['post'];
    }

    /**
     * Where posts are now (the computer asks GeeLark first). online=false: nothing could be checked.
     *
     * @param  string[]  $ids
     * @return array{online: bool, posts: array<int, array{id: string, state: string, error?: string, link?: string}>}
     */
    public function publishStatus(array $ids): array
    {
        $body = $this->json($this->http(150)->get($this->url('/api/v1/publish/posts'), ['ids' => implode(',', $ids)]));

        return ['online' => (bool) ($body['online'] ?? false), 'posts' => (array) ($body['posts'] ?? [])];
    }

    /** Checks the key: the account behind it */
    public function me(): array
    {
        return (array) $this->json($this->http(15)->get($this->url('/api/v1/me')));
    }

    private function http(int $timeout): PendingRequest
    {
        return Http::withToken($this->key)->acceptJson()->timeout($timeout)->connectTimeout(10);
    }

    private function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').$path;
    }

    private function json(Response $res): array
    {
        $body = (array) $res->json();
        if ($res->successful() && ($body['ok'] ?? false)) {
            return $body;
        }
        $error = trim((string) ($body['error'] ?? ''));
        throw new KlipmillException(match (true) {
            $res->status() === 401 => __('Klipmill API Key 无效或已删除'),
            $error !== '' => 'Klipmill: '.$error,
            default => __('Klipmill 暂时连不上（HTTP :p0）', ['p0' => $res->status()]),
        }, $res->status(), (string) ($body['code'] ?? ''));
    }

    /**
     * Wraps a connection failure in the same exception, saying what went wrong: a refused connection or an unknown
     * host means the Klipmill address (services.klipmill.url) is wrong, not that Klipmill is busy.
     */
    public static function guard(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (ConnectionException $e) {
            throw self::unreachable($e);
        }
    }

    public static function unreachable(ConnectionException $e): KlipmillException
    {
        $url = (string) config('services.klipmill.url');
        $host = parse_url($url, PHP_URL_HOST) ?: $url;
        $port = parse_url($url, PHP_URL_PORT);
        $where = $port ? $host.':'.$port : $host;
        $raw = $e->getMessage();
        Log::warning('Klipmill unreachable', ['url' => $url, 'error' => $raw]);
        [$message, $code] = match (true) {
            (bool) preg_match('/cURL error 28|timed out/i', $raw) => [__('连接 Klipmill 超时，请稍后再试'), 'TIMEOUT'],
            (bool) preg_match('/cURL error 6|resolve host/i', $raw) => [__('找不到 Klipmill 服务地址 :p0，请联系平台检查 Klipmill 服务地址配置', ['p0' => $where]), 'BAD_HOST'],
            (bool) preg_match('/cURL error 7|refused|Failed to connect/i', $raw) => [__('Klipmill 服务地址 :p0 拒绝连接，请联系平台检查 Klipmill 服务地址配置', ['p0' => $where]), 'REFUSED'],
            (bool) preg_match('/cURL error (35|51|60)|SSL/i', $raw) => [__('和 Klipmill（:p0）建立安全连接失败，请稍后再试', ['p0' => $where]), 'TLS'],
            default => [__('Klipmill 暂时连不上，请稍后再试'), 'UNREACHABLE'],
        };

        return new KlipmillException($message, 0, $code);
    }
}
