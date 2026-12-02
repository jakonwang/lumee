<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Structured product data (规格参数 · 认证 · 资料下载 · 视频):
 *  - product_attributes: the store's spec library (name, group, unit, type), optionally a template per product line;
 *    filterable ones become collection filters, comparable ones rows on /compare
 *  - product_attribute_values: one value per product per attribute (value_num for numbers: ranges and sorting)
 *  - products: highlights (≤6 bullets), materials, care, certifications (CE, FCC… + custom labels)
 *  - product_images: media_type image|video with the video link (YouTube / Vimeo, see App\Themes\VideoEmbed); path = poster
 *  - product_files: public spec sheets / manuals anyone can download from the product page (not paid digital delivery)
 * See App\Catalog\ProductSpecs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_attributes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_line_id')->nullable()->constrained('product_lines')->nullOnDelete();   // spec template of a line; null = every product
            $table->string('name', 80);
            $table->string('group', 60)->nullable();          // Dimensions, Material…
            $table->string('unit', 20)->nullable();           // cm, g, mAh…
            $table->string('type', 8)->default('text');       // text | number | bool | select
            $table->json('options')->nullable();              // select: allowed values
            $table->boolean('filterable')->default(false);
            $table->boolean('comparable')->default(true);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
            $table->index(['store_id', 'product_line_id', 'position']);
        });

        Schema::create('product_attribute_values', function (Blueprint $table) {
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('attribute_id')->constrained('product_attributes')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('value', 255);
            $table->decimal('value_num', 16, 4)->nullable();
            $table->primary(['product_id', 'attribute_id']);
            $table->index(['store_id', 'attribute_id', 'value_num']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->json('highlights')->nullable();
            $table->text('materials')->nullable();
            $table->text('care')->nullable();
            $table->json('certifications')->nullable();
        });

        Schema::table('product_images', function (Blueprint $table) {
            $table->string('media_type', 8)->default('image');
            $table->string('video_url', 500)->nullable();
        });

        Schema::table('product_files', function (Blueprint $table) {
            $table->boolean('public')->default(false);
            $table->string('label', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('product_files', fn (Blueprint $table) => $table->dropColumn(['public', 'label']));
        Schema::table('product_images', fn (Blueprint $table) => $table->dropColumn(['media_type', 'video_url']));
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['highlights', 'materials', 'care', 'certifications']));
        Schema::dropIfExists('product_attribute_values');
        Schema::dropIfExists('product_attributes');
    }
};
