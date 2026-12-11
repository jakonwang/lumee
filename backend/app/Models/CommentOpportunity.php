<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

/** A video worth a comment from the brand's own account, with a draft. See App\Social\CommentRadar. */
class CommentOpportunity extends Model
{
    use BelongsToStore;

    public const STATUSES = ['new', 'commented', 'skipped'];

    protected $fillable = ['comment_watch_id', 'platform', 'external_id', 'url', 'title', 'channel', 'channel_url', 'snippet', 'published_at', 'views',
        'keyword', 'country', 'score', 'score_reasons', 'draft', 'draft_zh', 'status', 'commented_at', 'commented_by'];

    protected function casts(): array
    {
        return ['score_reasons' => 'array', 'score' => 'integer', 'views' => 'integer', 'published_at' => 'datetime', 'commented_at' => 'datetime'];
    }
}
