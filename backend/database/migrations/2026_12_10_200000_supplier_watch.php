<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Supplier watch (供应商监控): when each product's supplier page was last re-read and what was found. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_sources', function (Blueprint $table) {
            $table->timestamp('checked_at')->nullable()->after('currency');
            $table->string('check_status', 16)->nullable()->after('checked_at');   // ok | price_up | gone | blocked | extension
            $table->string('check_note', 300)->nullable()->after('check_status');
            $table->index(['store_id', 'checked_at']);
        });
    }

    public function down(): void
    {
        Schema::table('product_sources', function (Blueprint $table) {
            $table->dropIndex(['store_id', 'checked_at']);
            $table->dropColumn(['checked_at', 'check_status', 'check_note']);
        });
    }
};
