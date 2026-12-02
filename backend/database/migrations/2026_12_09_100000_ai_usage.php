<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every Claude call outside the AI manager's own runs (product rewrites, lead scoring, outreach, photo checks…), so the
 * monthly AI budget covers all of it; and what an hourly check last looked at, so a quiet hour doesn't call the AI.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_usage', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('feature', 40)->default('other');
            $table->string('model', 40);
            $table->unsignedInteger('input_tokens')->default(0);    // incl. cache reads and writes
            $table->unsignedInteger('output_tokens')->default(0);
            $table->decimal('cost_usd', 8, 4)->default(0);
            $table->timestamp('created_at')->nullable();
            $table->index(['store_id', 'created_at']);
        });
        Schema::table('operator_runs', function (Blueprint $table) {
            $table->string('signals', 40)->nullable()->after('error');   // hourly: fingerprint of the exceptions it was shown
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usage');
        Schema::table('operator_runs', fn (Blueprint $table) => $table->dropColumn('signals'));
    }
};
