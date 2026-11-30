<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Platform settings (App\Support\PlatformSettings): payment provider and service keys set in the ops
 * console instead of the server .env. Values are encrypted with APP_KEY; a saved value wins over .env.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_settings', function (Blueprint $table) {
            $table->string('key', 100)->primary();   // config key, e.g. services.stripe.secret
            $table->text('value');                   // encrypted
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_settings');
    }
};
