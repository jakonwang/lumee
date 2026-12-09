<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/** A short video made from a product photo by Klipmill (社媒素材). See App\Social\SocialVideos. */
class SocialVideo extends Model
{
    use BelongsToStore;

    public const STATUSES = ['queued', 'generating', 'ready', 'failed'];

    public const RATIOS = ['9:16', '1:1', '16:9'];

    public const DURATIONS = [5, 8, 10];

    /** Where a generating video is: its shots, the stitching, the burned-in captions */
    public const STAGES = ['shots', 'compose', 'captions'];

    /** Shots per video and their lengths (seconds) */
    public const MAX_SHOTS = 5;

    protected $fillable = ['product_id', 'product_image_id', 'prompt', 'aspect_ratio', 'duration_sec', 'shots', 'captions_on', 'caption', 'hashtags',
        'status', 'stage', 'stage_job_id', 'klipmill_job_id', 'error', 'disk', 'path', 'size', 'created_by', 'submitted_at'];

    protected function casts(): array
    {
        return ['duration_sec' => 'integer', 'size' => 'integer', 'submitted_at' => 'datetime', 'shots' => 'array', 'hashtags' => 'array', 'captions_on' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::deleted(function (SocialVideo $video) {
            if ($video->disk && $video->path) {
                Storage::disk($video->disk)->delete($video->path);
            }
        });
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function image(): BelongsTo
    {
        return $this->belongsTo(ProductImage::class, 'product_image_id');
    }

    public function url(): ?string
    {
        return $this->disk && $this->path ? Storage::disk($this->disk)->url($this->path) : null;
    }
}
