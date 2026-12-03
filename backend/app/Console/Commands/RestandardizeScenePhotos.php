<?php

namespace App\Console\Commands;

use App\Content\ImageStudio;
use App\Models\ProductImage;
use App\Models\Store;
use App\Tenancy\CurrentStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * One-off after the 2026-12 change to ImageStudio: scene photos (on-model, lifestyle) standardized before it
 * were shrunk into the margin, leaving wide empty bands. Re-runs them from their originals so they fill the frame.
 * Product shots on a plain background are left as they are.
 */
class RestandardizeScenePhotos extends Command
{
    protected $signature = 'lumee:restandardize-scene-photos';

    protected $description = 'Re-standardize scene photos so they fill the brand frame instead of floating in a margin';

    public function handle(ImageStudio $studio, CurrentStore $current): int
    {
        $done = 0;
        ProductImage::withoutGlobalScope('store')->whereNotNull('original_path')->whereNotNull('processed')->lazyById(100)
            ->each(function (ProductImage $img) use ($studio, $current, &$done) {
                $p = (array) $img->processed;
                if (! isset($p['ratio']) || array_key_exists('scene', $p)) {
                    return;   // not a brand-standardized image, or already done the new way
                }
                $bytes = rescue(fn () => Storage::disk($img->disk)->get($img->original_path), null, false);
                $src = $bytes ? @imagecreatefromstring($bytes) : false;
                if (! $src || ($p['removed_background'] ?? false) || ! $studio->isScene($src)) {
                    return;
                }
                $store = Store::find($img->store_id);
                if ($store) {
                    $current->set($store);
                    rescue(function () use ($studio, $store, $img, &$done) {
                        $studio->standardize($store, $img);
                        $done++;
                    });
                }
            });
        $current->set(null);
        $this->info("Re-standardized {$done} scene photo(s).");

        return self::SUCCESS;
    }
}
