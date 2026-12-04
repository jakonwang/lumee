<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class ProductImage extends Model
{
    use BelongsToStore;

    protected $fillable = ['product_id', 'disk', 'path', 'alt', 'width', 'height', 'size', 'position', 'media_type', 'video_url'];

    protected function casts(): array
    {
        return ['width' => 'integer', 'height' => 'integer', 'size' => 'integer', 'position' => 'integer', 'processed' => 'array'];
    }

    protected static function booted(): void
    {
        // Remove the file when the record goes away
        static::deleted(function (ProductImage $img) {
            Storage::disk($img->disk)->delete(array_filter([$img->path, $img->original_path]));
            if ($img->path) {
                \App\Media\Img::forget($img->disk, $img->path);   // the storefront sizes made from it
            }
        });
        // Replaced file (content workshop standardize / revert): its old sizes are no longer used, and the
        // product's cover (featured_image, a stored URL the lists and storefront cards show) must follow it
        static::updated(function (ProductImage $img) {
            if ($img->wasChanged('path')) {
                \App\Media\Img::forget($img->disk, $img->getOriginal('path'));
                self::syncCover($img->product_id);
            }
        });
    }

    /** Point the product's featured_image at its current first image (the stored URL goes stale when a file is replaced). */
    public static function syncCover(?int $productId): void
    {
        if (! $productId) {
            return;
        }
        $first = self::withoutGlobalScopes()->where('product_id', $productId)->orderBy('position')->orderBy('id')->first();
        Product::withoutGlobalScopes()->whereKey($productId)->update(['featured_image' => $first?->url()]);
    }

    /** The picture: the image itself, or a video's poster (uploaded, else the YouTube still) */
    public function url(): string
    {
        if ($this->isVideo() && ! $this->path) {
            return self::videoStill($this->video_url) ?? '/brand/logo-mark.png';
        }

        return Storage::disk($this->disk)->url($this->path);
    }

    public function isVideo(): bool
    {
        return $this->media_type === 'video';
    }

    /** Player URL (YouTube / Vimeo embed) of a video item; null for images */
    public function embedUrl(): ?string
    {
        return $this->isVideo() ? \App\Themes\VideoEmbed::url($this->video_url) : null;
    }

    /** YouTube's own still for a video link (Vimeo needs an uploaded poster) */
    public static function videoStill(?string $link): ?string
    {
        $embed = \App\Themes\VideoEmbed::url($link);

        return $embed && preg_match('~youtube-nocookie\.com/embed/([A-Za-z0-9_-]+)~', $embed, $m) ? 'https://i.ytimg.com/vi/'.$m[1].'/hqdefault.jpg' : null;
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'url' => $this->url(),
            'alt' => $this->alt,
            'width' => $this->width,
            'height' => $this->height,
            'processed' => (bool) $this->original_path,   // standardized by the content workshop (revertable)
            'ai' => $this->processed['ai'] ?? null,         // "scene": made by an image generation service
            'media_type' => $this->media_type ?: 'image',
            'video_url' => $this->video_url,
        ];
    }
}
