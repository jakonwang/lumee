<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lead finder: automatic AI analysis only runs on leads whose rule score reaches the store's threshold.
 * Each search counts how many leads were sent to the AI and how many the rules filtered out.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_searches', function (Blueprint $table) {
            $table->unsignedInteger('ai_analyzed')->nullable()->default(0)->after('to_enrich');
            $table->unsignedInteger('ai_skipped')->nullable()->default(0)->after('ai_analyzed');
        });
    }

    public function down(): void
    {
        Schema::table('lead_searches', fn (Blueprint $table) => $table->dropColumn(['ai_analyzed', 'ai_skipped']));
    }
};
