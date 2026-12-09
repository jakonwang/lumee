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
        'klipmill_post_id', 'link', 'error', 'attempts', 'next_try_at', 'checked_at', 'submitted_at', 'published_at', 'created_by'];

    protected function casts(): array
    {
        return ['scheduled_at' => 'datetime', 'next_try_at' => 'datetime', 'checked_at' => 'datetime', 'submitted_at' => 'datetime', 'published_at' => 'datetime', 'attempts' => 'integer'];
    }

    public function video(): BelongsTo
    {
        return $this->belongsTo(SocialVideo::class, 'social_video_id');
    }
}
