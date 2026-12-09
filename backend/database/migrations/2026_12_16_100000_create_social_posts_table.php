<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Social posts (发布计划): a finished social video sent to one social account through Klipmill — the store owner's
 * computer hands it to a GeeLark cloud phone, which posts it at scheduled_at (null = right away).
 * status: queued (waiting for the computer) → submitted (GeeLark has it) → published | failed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_video_id')->constrained()->cascadeOnDelete();
            $table->string('account_uid', 200);
            $table->string('account_name', 200);
            $table->string('platform', 20);
            $table->text('caption');
            $table->timestamp('scheduled_at')->nullable();
            $table->string('status', 16)->default('queued');
            $table->string('klipmill_file_id', 120)->nullable();
            $table->string('klipmill_post_id', 80)->nullable();
            $table->string('link', 500)->nullable();
            $table->string('error', 500)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_try_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->index(['store_id', 'scheduled_at']);
            $table->index(['status', 'next_try_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_posts');
    }
};
