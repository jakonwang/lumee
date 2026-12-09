<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A social video sent to one social account through Klipmill and a GeeLark cloud phone. See App\Social\SocialPosts. */
class SocialPost extends Model
{
    use BelongsToStore;

    public const STATUSES = ['queued', 'submitted', 'published', 'failed'];

    /** Platforms a GeeLark cloud phone posts to */
    public const PLATFORMS = ['tiktok', 'instagram', 'youtube', 'facebook'];

    /** Accounts one post can go to at once */
    public const MAX_ACCOUNTS = 10;

    protected $fillable = ['social_video_id', 'account_uid', 'account_name', 'platform', 'caption', 'scheduled_at', 'status', 'klipmill_file_id',
        'klipmill_post_id', 'link', 'link_token', 'clicks', 'social_account_id', 'external_id', 'remote_stage', 'views', 'likes', 'comments', 'stats_at', 'error', 'attempts', 'next_try_at', 'checked_at', 'submitted_at', 'published_at', 'created_by'];

    protected function casts(): array
    {
        return ['scheduled_at' => 'datetime', 'next_try_at' => 'datetime', 'checked_at' => 'datetime', 'submitted_at' => 'datetime', 'published_at' => 'datetime', 'attempts' => 'integer', 'clicks' => 'integer', 'views' => 'integer', 'likes' => 'integer', 'comments' => 'integer', 'stats_at' => 'datetime'];
    }

    /** Platforms whose post text shows links that can be clicked: the tracked link goes into the text there */
    public const LINK_IN_TEXT = ['youtube', 'facebook'];

    /** utm_content of visits from this post's link */
    public function utmContent(): string
    {
        return 'sp'.$this->id;
    }

    /** The tracked short link on the store's own domain (counts the click, lands on the product with UTM tags) */
    public function trackedUrl(Store $store): ?string
    {
        return $this->link_token ? $store->storefrontUrl().'/v/'.$this->link_token : null;
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(SocialAccount::class, 'social_account_id');
    }

    /** Posted by lumee itself through the platform's API (not through Klipmill and a cloud phone) */
    public function direct(): bool
    {
        return $this->social_account_id !== null;
    }

    public function video(): BelongsTo
    {
        return $this->belongsTo(SocialVideo::class, 'social_video_id');
    }
}
