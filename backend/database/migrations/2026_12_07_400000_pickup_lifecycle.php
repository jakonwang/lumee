<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 到店自提 lifecycle and the storefront store locator (门店地图):
 *  - orders.pickup_status: null (not a pickup order) | preparing | ready | picked_up, with the moments it became ready
 *    and was collected, and who handed it over.
 *  - locations.show_on_locator: listed on /stores (shops and pop-ups); locations.pickup_requires_stock: pickup is only
 *    offered at checkout when every item in the bag is in stock at that shop.
 *
 * (Named 400000: 2026_12_07_300000 is taken by operator_tasks.)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('pickup_status', 12)->nullable();
            $table->timestamp('pickup_ready_at')->nullable();
            $table->timestamp('picked_up_at')->nullable();
            $table->string('picked_up_by', 80)->nullable();
            $table->index(['store_id', 'pickup_status']);
        });
        Schema::table('locations', function (Blueprint $table) {
            $table->boolean('show_on_locator')->default(true);
            $table->boolean('pickup_requires_stock')->default(true);
        });

        $this->backfill();
    }

    /**
     * Existing pickup orders get a status from their fulfilment; pickup shops holding no stock of their own (the old
     * "pickup points", supplied from the warehouse) keep offering pickup without the stock check.
     */
    public function backfill(): void
    {
        DB::table('orders')->whereNull('pickup_status')->where('shipping_method', 'like', '%"type":"pickup"%')->orderBy('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $o) {
                    $done = $o->fulfillment_status === 'fulfilled';
                    DB::table('orders')->where('id', $o->id)->update([
                        'pickup_status' => $done ? 'picked_up' : 'preparing',
                        'picked_up_at' => $done ? ($o->fulfilled_at ?? $o->updated_at) : null,
                    ]);
                }
            });

        $stocked = DB::table('inventory_levels')->where('available', '>', 0)->distinct()->pluck('location_id')->all();
        DB::table('locations')->where('pickup_enabled', true)->whereNotIn('id', $stocked ?: [0])->update(['pickup_requires_stock' => false]);
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['store_id', 'pickup_status']);
            $table->dropColumn(['pickup_status', 'pickup_ready_at', 'picked_up_at', 'picked_up_by']);
        });
        Schema::table('locations', function (Blueprint $table) {
            $table->dropColumn(['show_on_locator', 'pickup_requires_stock']);
        });
    }
};
