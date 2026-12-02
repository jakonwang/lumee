<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 门店 POS: registers (收银机) at a location, cash shifts (班次) with a counted drawer, and the order "channel"
 * (online | pos | b2b | api | subscription) so reports can split sales by where they happened.
 * orders.source stays as it was (who created it); channel is the sales channel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_registers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->text('receipt_header')->nullable();
            $table->text('receipt_footer')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->index(['store_id', 'location_id']);
        });

        Schema::create('pos_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('register_id')->constrained('pos_registers')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->bigInteger('opening_cash')->default(0);
            $table->bigInteger('expected_cash')->default(0);
            $table->bigInteger('counted_cash')->nullable();
            $table->bigInteger('difference')->nullable();
            $table->string('note', 500)->nullable();
            $table->json('totals')->nullable();                        // {cash, card, other, refunds, orders}
            $table->timestamps();
            $table->index(['store_id', 'register_id', 'closed_at']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('channel', 12)->default('online');          // online | pos | b2b | api | subscription
            $table->unsignedBigInteger('pos_shift_id')->nullable();
            $table->unsignedBigInteger('staff_user_id')->nullable();
            $table->json('tenders')->nullable();                       // [{method: cash|card|other, amount, reference, change}]
            $table->index(['store_id', 'channel']);
        });

        Schema::table('refunds', function (Blueprint $table) {
            $table->unsignedBigInteger('pos_shift_id')->nullable();       // refunded at a till: counts in that shift's drawer
            $table->string('pos_method', 8)->nullable();                // cash | card | other
        });

        if (! Schema::hasColumn('customers', 'phone_normalized')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->string('phone_normalized', 20)->nullable();
                $table->index(['store_id', 'phone_normalized']);
            });
        }
        if (! Schema::hasColumn('product_variants', 'barcode')) {
            Schema::table('product_variants', function (Blueprint $table) {
                $table->string('barcode', 64)->nullable();             // EAN / UPC / ISBN, scanned at the till
                $table->index('barcode');
            });
        }

        $this->backfill();
    }

    /** Existing orders get a channel from who created them; customers get a searchable phone. Safe to re-run. */
    public function backfill(): void
    {
        DB::table('orders')->whereIn('source', ['admin', 'quote', 'wholesale_api'])->whereNotNull('company_id')->update(['channel' => 'b2b']);
        DB::table('orders')->where('source', 'wholesale_api')->update(['channel' => 'b2b']);
        DB::table('orders')->where('source', 'api')->update(['channel' => 'api']);
        DB::table('orders')->whereNotNull('subscription_id')->update(['channel' => 'subscription']);

        DB::table('customers')->whereNotNull('phone')->whereNull('phone_normalized')->orderBy('id')
            ->select('id', 'phone')->chunkById(500, function ($rows) {
                foreach ($rows as $r) {
                    $digits = preg_replace('/\D+/', '', (string) $r->phone);
                    $digits !== '' && DB::table('customers')->where('id', $r->id)->update(['phone_normalized' => substr($digits, -20)]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['store_id', 'channel']);
            $table->dropColumn(['channel', 'pos_shift_id', 'staff_user_id', 'tenders']);
        });
        Schema::table('refunds', fn (Blueprint $t) => $t->dropColumn(['pos_shift_id', 'pos_method']));
        Schema::dropIfExists('pos_shifts');
        Schema::dropIfExists('pos_registers');
    }
};
