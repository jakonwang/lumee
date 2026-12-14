<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The browser's User-Agent of each visit, so traffic that looks like crawlers can be traced to who sent it
        Schema::table('analytics_sessions', function (Blueprint $table) {
            $table->string('user_agent', 255)->nullable()->after('browser');
        });
    }

    public function down(): void
    {
        Schema::table('analytics_sessions', function (Blueprint $table) {
            $table->dropColumn('user_agent');
        });
    }
};
