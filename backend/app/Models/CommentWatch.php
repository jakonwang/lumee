<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

/** A keyword + country whose new videos are looked for (every day when `daily`). See App\Social\CommentRadar. */
class CommentWatch extends Model
{
    use BelongsToStore;

    protected $fillable = ['keyword', 'country', 'platforms', 'daily', 'last_run_at', 'error'];

    protected function casts(): array
    {
        return ['platforms' => 'array', 'daily' => 'boolean', 'last_run_at' => 'datetime'];
    }
}
