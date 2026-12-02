<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-country delivery promise on the product page (按国家显示送达时间):
 *  - shipping_rates: optional transit time in business days (min–max) and a daily cutoff hour (store time zone):
 *    orders placed before it leave the same business day. See App\Shipping\DeliveryEstimate.
 * The per-market processing days override lives in markets.settings['delivery']['processing_days'].
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipping_rates', function (Blueprint $table) {
            $table->unsignedSmallInteger('transit_min_days')->nullable();
            $table->unsignedSmallInteger('transit_max_days')->nullable();
            $table->unsignedTinyInteger('cutoff_hour')->nullable();   // 0–23, store time zone
        });
    }

    public function down(): void
    {
        Schema::table('shipping_rates', function (Blueprint $table) {
            $table->dropColumn(['transit_min_days', 'transit_max_days', 'cutoff_hour']);
        });
    }
};
