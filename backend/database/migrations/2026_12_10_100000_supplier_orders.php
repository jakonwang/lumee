<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dropship purchasing (代发采购): that the merchant has bought a paid order's goods from the supplier, with the
 * supplier's order number. Orders still to buy have no row (App\Orders\Dropship works them out from the orders).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('supplier_ref', 120)->nullable();   // the supplier's order number
            $table->unsignedBigInteger('cost')->nullable();     // what the purchase really cost (store currency, minor)
            $table->string('note', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique('order_id');
            $table->index(['store_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_orders');
    }
};
