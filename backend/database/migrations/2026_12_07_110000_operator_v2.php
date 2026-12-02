<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI store manager v2: runs of different kinds (hourly check, daily plan, weekly review, chat), actions that
 * wait for the merchant's approval or can be undone, and a memory (goals, KPIs, lessons) kept between runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operator_runs', function (Blueprint $table) {
            $table->string('kind', 10)->default('daily')->after('trigger');   // hourly | daily | weekly | chat
            $table->index(['store_id', 'kind', 'created_at']);
        });

        Schema::table('operator_actions', function (Blueprint $table) {
            // status: ok | error | blocked | pending (waiting for approval) | undone
            $table->string('approval', 10)->nullable()->after('status');      // null = ran on its own | pending | approved | rejected | expired
            $table->foreignId('decided_by')->nullable()->after('approval')->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable()->after('decided_by');
            $table->json('undo')->nullable()->after('subject_id');             // what it takes to reverse it, e.g. {type: product_status, product_id, from}
            $table->timestamp('undone_at')->nullable()->after('undo');
            $table->unsignedBigInteger('undone_by')->nullable()->after('undone_at');
            $table->index(['store_id', 'approval']);
        });

        Schema::create('operator_memories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 12);                    // goal | kpi | note | lesson | decision
            $table->string('title', 200);
            $table->text('body')->nullable();
            $table->json('data')->nullable();              // kpi: {metric, market_id, target, period}
            $table->string('source', 10)->default('merchant');   // merchant | ai
            $table->boolean('pinned')->default(false);
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->index(['store_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operator_memories');
        Schema::table('operator_actions', function (Blueprint $table) {
            $table->dropIndex(['store_id', 'approval']);
            $table->dropConstrainedForeignId('decided_by');
            $table->dropColumn(['approval', 'decided_at', 'undo', 'undone_at', 'undone_by']);
        });
        Schema::table('operator_runs', function (Blueprint $table) {
            $table->dropIndex(['store_id', 'kind', 'created_at']);
            $table->dropColumn('kind');
        });
    }
};
