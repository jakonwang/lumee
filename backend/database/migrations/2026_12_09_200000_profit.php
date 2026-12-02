<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Profit ledger (利润台账): each order line keeps the variant's cost at the time of the sale (store currency, minor
 * units), so later cost changes don't rewrite past profit. Existing lines take today's cost once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedBigInteger('unit_cost')->nullable()->after('price');
        });
        DB::table('order_items')->whereNull('unit_cost')->whereNotNull('variant_id')->update([
            'unit_cost' => DB::raw('(SELECT cost FROM product_variants WHERE product_variants.id = order_items.variant_id)'),
        ]);
    }

    public function down(): void
    {
        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn('unit_cost'));
    }
};
