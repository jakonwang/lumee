<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Social video attribution: each post gets a tracked short link (/v/{link_token}) that counts clicks and lands on
 * the product with utm_content=sp{post id}; visits keep utm_content so their orders can be credited to the post.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('analytics_sessions', function (Blueprint $table) {
            $table->string('utm_content', 100)->nullable()->after('utm_campaign');
            $table->index(['store_id', 'utm_content']);
        });
        Schema::table('social_posts', function (Blueprint $table) {
            $table->string('link_token', 16)->nullable()->unique()->after('link');
            $table->unsignedInteger('clicks')->default(0)->after('link_token');
        });
    }

    public function down(): void
    {
        Schema::table('social_posts', function (Blueprint $table) {
            $table->dropUnique(['link_token']);
            $table->dropColumn(['link_token', 'clicks']);
        });
        Schema::table('analytics_sessions', function (Blueprint $table) {
            $table->dropIndex(['store_id', 'utm_content']);
            $table->dropColumn('utm_content');
        });
    }
};
