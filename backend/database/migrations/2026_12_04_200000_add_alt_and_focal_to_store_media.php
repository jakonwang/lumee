<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Theme media library: alt text and focal points (0–100 %; mobile null = same as desktop). */
    public function up(): void
    {
        Schema::table('store_media', function (Blueprint $table) {
            $table->string('alt', 255)->nullable();
            $table->unsignedTinyInteger('focal_x')->default(50);
            $table->unsignedTinyInteger('focal_y')->default(50);
            $table->unsignedTinyInteger('focal_mobile_x')->nullable();
            $table->unsignedTinyInteger('focal_mobile_y')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('store_media', function (Blueprint $table) {
            $table->dropColumn(['alt', 'focal_x', 'focal_y', 'focal_mobile_x', 'focal_mobile_y']);
        });
    }
};
