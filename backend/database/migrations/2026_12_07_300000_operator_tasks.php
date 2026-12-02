<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * To-dos the AI store manager leaves for the merchant and shop staff: what it can't or may not do itself (put a
 * best seller in a shop window, reshoot a product line, call a supplier, change an ad budget, check an order).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operator_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('run_id')->nullable()->constrained('operator_runs')->nullOnDelete();
            $table->string('area', 12);                    // offline | products | ads | orders | inventory | … (OperatorTask::AREAS)
            $table->string('title', 200);
            $table->text('body')->nullable();
            $table->string('priority', 8)->default('normal');   // low | normal | high
            $table->date('due_on')->nullable();
            $table->string('subject_type', 40)->nullable();  // order | product | product_line | location | …
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('status', 10)->default('open');   // open | done | dismissed
            $table->timestamps();
            $table->index(['store_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operator_tasks');
    }
};
