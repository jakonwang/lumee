<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Product lines (产品线 / 品牌 / 系列): a brand, product line or series as its own branded catalog —
 * landing page at /lines/{handle} with hero, story and highlights, a nav/menu target, a filter on
 * collection pages. Brands can hold series (parent_id). Each product belongs to at most one line.
 * See App\Catalog\ProductLines.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('product_lines')->nullOnDelete();   // brand > series
            $table->string('kind', 12)->default('line');            // brand | line | series
            $table->string('title');
            $table->string('handle');
            $table->string('tagline')->nullable();
            $table->text('story')->nullable();
            $table->foreignId('hero_image_id')->nullable()->constrained('store_media')->nullOnDelete();
            $table->foreignId('logo_id')->nullable()->constrained('store_media')->nullOnDelete();
            $table->string('accent', 9)->nullable();                // #RRGGBB
            $table->json('highlights')->nullable();                 // up to 4 [{title, text}]
            $table->unsignedInteger('position')->default(0);
            $table->boolean('published')->default(true);
            $table->json('seo')->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'handle']);
            $table->index(['store_id', 'parent_id', 'position']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('product_line_id')->nullable()->after('supplier_id')->constrained('product_lines')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('product_line_id');
        });
        Schema::dropIfExists('product_lines');
    }
};
