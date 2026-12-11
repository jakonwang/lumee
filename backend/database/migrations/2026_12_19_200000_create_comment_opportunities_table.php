<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Comment opportunities (评论机会): recent videos about what the store sells, found for the keywords it watches,
 * scored (fresh, on topic, a comment still gets seen) and given a draft comment. A person posts the comment from the
 * brand's own account and marks it done — lumee never posts to other people's videos. See App\Social\CommentRadar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('comment_watches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('keyword', 120);
            $table->string('country', 2);
            $table->json('platforms');                               // youtube | tiktok | instagram
            $table->boolean('daily')->default(true);                 // searched again every day
            $table->timestamp('last_run_at')->nullable();
            $table->string('error', 300)->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'keyword', 'country']);
        });
        Schema::create('comment_opportunities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('comment_watch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('platform', 12);
            $table->string('external_id', 80);                       // the platform's video id
            $table->string('url', 500);
            $table->string('title', 300);
            $table->string('channel', 200)->nullable();
            $table->string('channel_url', 300)->nullable();
            $table->text('snippet')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->unsignedBigInteger('views')->nullable();
            $table->string('keyword', 120);
            $table->string('country', 2);
            $table->unsignedTinyInteger('score')->default(0);
            $table->json('score_reasons')->nullable();
            $table->text('draft')->nullable();                       // the comment, in the video's language
            $table->text('draft_zh')->nullable();
            $table->string('status', 12)->default('new');            // new | commented | skipped
            $table->timestamp('commented_at')->nullable();
            $table->unsignedBigInteger('commented_by')->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'platform', 'external_id']);
            $table->index(['store_id', 'status', 'score']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('comment_opportunities');
        Schema::dropIfExists('comment_watches');
    }
};
