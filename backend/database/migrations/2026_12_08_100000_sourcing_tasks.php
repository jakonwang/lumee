<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Product searches the AI store manager (or the merchant) hands to the browser extension: "search 1688 / Temu /
 * SHEIN / AliExpress for X and collect up to N products". The extension runs in the merchant's own logged-in
 * browser, picks a task up, scans the search results and sends the products to the review pool.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sourcing_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('run_id')->nullable()->constrained('operator_runs')->nullOnDelete();
            $table->string('site', 12);                       // 1688 | temu | shein | aliexpress
            $table->string('keyword', 120);
            $table->unsignedSmallInteger('max_items')->default(10);
            $table->string('note', 300)->nullable();          // what to look for (shown to the merchant)
            $table->string('status', 10)->default('queued');  // queued | running | done | failed | cancelled
            $table->unsignedSmallInteger('found')->default(0);      // products on the search pages
            $table->unsignedSmallInteger('collected')->default(0);  // sent to the review pool
            $table->string('error', 300)->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['store_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sourcing_tasks');
    }
};
