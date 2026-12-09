<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Social accounts the merchant connected with the platforms' own sign-in (OAuth): Instagram professional accounts and
 * Facebook Pages (one Meta sign-in), YouTube channels (Google). lumee posts to them itself through the platforms'
 * APIs — no computer needed. Tokens are encrypted. Posts made this way point at the account (social_account_id),
 * keep the platform's id (external_id) and the views / likes / comments read back from the platform.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 16);              // meta | google
            $table->string('platform', 20);              // instagram | facebook | youtube
            $table->string('external_id', 80);
            $table->string('name', 200);
            $table->string('username', 120)->nullable();
            $table->string('picture_url', 1000)->nullable();
            $table->text('access_token');
            $table->text('refresh_token')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->string('status', 16)->default('active');   // active | broken (sign in again)
            $table->string('error', 500)->nullable();
            $table->unsignedBigInteger('connected_by')->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'platform', 'external_id']);
        });
        Schema::table('social_posts', function (Blueprint $table) {
            $table->foreignId('social_account_id')->nullable()->after('social_video_id')->constrained()->nullOnDelete();
            $table->string('external_id', 80)->nullable()->after('klipmill_post_id');
            $table->string('remote_stage', 20)->nullable()->after('external_id');
            $table->unsignedInteger('views')->nullable()->after('clicks');
            $table->unsignedInteger('likes')->nullable()->after('views');
            $table->unsignedInteger('comments')->nullable()->after('likes');
            $table->timestamp('stats_at')->nullable()->after('comments');
        });
    }

    public function down(): void
    {
        Schema::table('social_posts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('social_account_id');
            $table->dropColumn(['external_id', 'remote_stage', 'views', 'likes', 'comments', 'stats_at']);
        });
        Schema::dropIfExists('social_accounts');
    }
};
