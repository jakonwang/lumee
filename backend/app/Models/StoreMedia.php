<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/** A theme image (logo, banners, block images): the theme media library, with alt text and focal points. */
class StoreMedia extends Model
{
    use BelongsToStore;

    protected $table = 'store_media';

    protected $fillable = ['disk', 'path', 'width', 'height', 'size', 'alt', 'focal_x', 'focal_y', 'focal_mobile_x', 'focal_mobile_y'];

    protected function casts(): array
    {
        return ['focal_x' => 'integer', 'focal_y' => 'integer', 'focal_mobile_x' => 'integer', 'focal_mobile_y' => 'integer'];
    }

    public function url(): string
    {
        return Storage::disk($this->disk)->url($this->path);
    }

    /** MediaItem for the admin: focal points 0–100 (mobile null = same as desktop). */
    public function toApi(): array
    {
        return [
            'id' => $this->id, 'url' => $this->url(), 'width' => $this->width, 'height' => $this->height,
            'alt' => (string) ($this->alt ?? ''),
            'focal_x' => $this->focal_x ?? 50, 'focal_y' => $this->focal_y ?? 50,
            'focal_mobile_x' => $this->focal_mobile_x, 'focal_mobile_y' => $this->focal_mobile_y,
            'created_at' => $this->created_at,
        ];
    }
}
