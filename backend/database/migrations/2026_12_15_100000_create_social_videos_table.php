<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Social videos (社媒素材): short vertical videos made from a product photo by Klipmill's image-to-video, kept here to
 * be published later. status: queued → generating → ready | failed. klipmill_job_id is Klipmill's task id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_videos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('product_image_id')->nullable()->constrained()->nullOnDelete();
            $table->text('prompt');
            $table->string('aspect_ratio', 8)->default('9:16');
            $table->unsignedTinyInteger('duration_sec')->default(5);
            $table->string('status', 16)->default('queued');
            $table->string('klipmill_job_id', 80)->nullable();
            $table->string('error', 500)->nullable();
            $table->string('disk', 20)->nullable();
            $table->string('path')->nullable();
            $table->unsignedInteger('size')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
            $table->index(['store_id', 'status']);
            $table->index(['status', 'submitted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_videos');
    }
};
