<?php

namespace App\Console\Commands;

use App\Content\ImageStudio;
use App\Models\ProductImage;
use App\Models\Store;
use App\Tenancy\CurrentStore;
use Illuminate\Console\Command;

/**
 * One-off after the 2026-12 change to ImageStudio: product shots on their own backdrop (white studio photos)
 * standardized before it showed that backdrop as a box on the brand colour, and a product the photo cuts
 * through stopped short in mid-air. Re-runs them from their originals. Scene photos and cut-outs are left alone.
 */
class RestandardizeProductShots extends Command
{
    protected $signature = 'lumee:restandardize-product-shots';

    protected $description = 'Re-standardize product shots so their backdrop blends into the brand colour and cut-off products reach the frame edge';

    public function handle(ImageStudio $studio, CurrentStore $current): int
    {
        $done = 0;
        ProductImage::withoutGlobalScope('store')->whereNotNull('original_path')->whereNotNull('processed')->lazyById(100)
            ->each(function (ProductImage $img) use ($studio, $current, &$done) {
                $p = (array) $img->processed;
                if (! isset($p['ratio']) || array_key_exists('clipped', $p) || ($p['scene'] ?? false) || ($p['removed_background'] ?? false)) {
                    return;   // not brand-standardized, already done the new way, or a scene / cut-out (unchanged)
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
        $this->info("Re-standardized {$done} product shot(s).");

        return self::SUCCESS;
    }
}
