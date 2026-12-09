<?php

namespace App\Social\Direct;

use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\SocialVideo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Posting to an account connected with the platform's own sign-in, from lumee's server:
 *   Instagram  Reels container from the video's public URL → (check) publish once Meta has processed it
 *   Facebook   Page Reel from the public URL, published at once → (check) until Meta has processed it
 *   YouTube    upload of the file → done (vertical and short: a Short)
 * Each returns what the post now is: state processing | published, the platform's id, the link when known.
 */
class DirectPublisher
{
    public function __construct(private MetaApi $meta, private YouTubeApi $youtube) {}

    /** @return array{state: string, external_id: string, stage?: string, link?: ?string} */
    public function start(SocialPost $post, SocialAccount $account, SocialVideo $video): array
    {
        return match ($account->platform) {
            'instagram' => ['state' => 'processing', 'stage' => 'container',
                'external_id' => $this->meta->instagramContainer($account->external_id, $account->access_token, $this->publicUrl($video), $post->caption)],
            'facebook' => ['state' => 'processing', 'stage' => 'video',
                'external_id' => $this->meta->facebookReel($account->external_id, $account->access_token, $this->publicUrl($video), $post->caption)],
            'youtube' => $this->youtubeUpload($post, $account, $video),
            default => throw new SocialApiException("不支持的平台：{$account->platform}"),
        };
    }

    /** A post the platform is still processing: @return array{state: string, external_id?: string, link?: ?string, error?: string} */
    public function check(SocialPost $post, SocialAccount $account): array
    {
        if ($account->platform === 'instagram') {
            $s = $this->meta->instagramContainerStatus($post->external_id, $account->access_token);

            return match ($s['status_code'] ?? '') {
                'FINISHED' => (function () use ($post, $account) {
                    [$id, $link] = $this->meta->instagramPublish($account->external_id, $post->external_id, $account->access_token);

                    return ['state' => 'published', 'external_id' => $id, 'link' => $link];
                })(),
                'ERROR', 'EXPIRED' => ['state' => 'failed', 'error' => 'Instagram 处理视频失败：'.($s['status'] ?? $s['status_code'])],
                default => ['state' => 'processing'],
            };
        }
        if ($account->platform === 'facebook') {
            $s = $this->meta->facebookVideoStatus($post->external_id, $account->access_token);

            return match ($s['state']) {
                'ready' => ['state' => 'published', 'link' => $s['link'] ?? "https://www.facebook.com/reel/{$post->external_id}"],
                'error' => ['state' => 'failed', 'error' => 'Facebook 处理视频失败'.($s['error'] ? '：'.$s['error'] : '')],
                default => ['state' => 'processing'],
            };
        }

        return ['state' => 'published'];
    }

    /** @return array{views: ?int, likes: ?int, comments: ?int, privacy?: ?string} */
    public function stats(SocialPost $post, SocialAccount $account): array
    {
        return match ($account->platform) {
            'instagram' => $this->meta->instagramStats($post->external_id, $account->access_token),
            'facebook' => $this->meta->facebookStats($post->external_id, $account->access_token),
            'youtube' => $this->youtube->stats($this->googleToken($account), [$post->external_id])[$post->external_id]
                ?? throw new SocialApiException('YouTube 上找不到这个视频（可能已被删除）'),
            default => ['views' => null, 'likes' => null, 'comments' => null],
        };
    }

    private function youtubeUpload(SocialPost $post, SocialAccount $account, SocialVideo $video): array
    {
        $bytes = Storage::disk($video->disk)->get($video->path) ?? throw new SocialApiException('视频文件已被删除');
        // Title: the first line (YouTube allows 100 characters); #Shorts helps it show as a Short
        $first = trim(Str::before(trim($post->caption), "\n"));
        $title = Str::limit(preg_replace('/\s*#\S+/u', '', $first) ?: ($video->product?->title ?? 'New video'), 88, '').' #Shorts';
        $id = $this->youtube->upload($this->googleToken($account), $bytes, $title, $post->caption, $video->hashtags ?? []);

        return ['state' => 'published', 'external_id' => $id, 'link' => "https://www.youtube.com/shorts/{$id}"];
    }

    /** A fresh Google access token (they last an hour) */
    private function googleToken(SocialAccount $account): string
    {
        if ($account->token_expires_at && $account->token_expires_at->isFuture()) {
            return $account->access_token;
        }
        if (! $account->refresh_token) {
            throw new SocialApiException('YouTube 登录已过期，请重新连接', reconnect: true);
        }
        $t = $this->youtube->refresh($account->refresh_token);
        $account->forceFill(['access_token' => $t['access_token'], 'token_expires_at' => now()->addSeconds($t['expires_in'] - 60)])->save();

        return $t['access_token'];
    }

    /** Meta fetches the video itself: an absolute URL anyone can open */
    private function publicUrl(SocialVideo $video): string
    {
        $url = (string) $video->url();
        if ($url === '') {
            throw new SocialApiException('视频文件已被删除');
        }

        return str_starts_with($url, 'http') ? $url : rtrim((string) config('app.url'), '/').'/'.ltrim($url, '/');
    }
}
