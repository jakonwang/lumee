<?php

use App\Models\ProductImage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Standardizing images replaced their files without moving the product's stored cover URL (featured_image),
 * so product lists and storefront cards pointed at deleted files. Points every product with images back at its first one.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('product_images')->select('product_id')->distinct()->orderBy('product_id')
            ->chunk(500, fn ($rows) => $rows->each(fn ($r) => ProductImage::syncCover((int) $r->product_id)));
    }

    public function down(): void {}
};
