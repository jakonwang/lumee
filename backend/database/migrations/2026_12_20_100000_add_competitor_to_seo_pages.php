<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Alternative to {brand}" pages: an SEO landing page for people searching for another brand's alternatives.
 * `competitor` is that brand's name (the page's keyword becomes "{brand} alternative" in the page's language);
 * `match_keyword` is what the store's products are matched by instead (say "phone case"). See App\Marketing\SeoPages.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seo_pages', function (Blueprint $table) {
            $table->string('competitor', 80)->nullable()->after('keyword');
            $table->string('match_keyword', 120)->nullable()->after('competitor');
        });
    }

    public function down(): void
    {
        Schema::table('seo_pages', function (Blueprint $table) {
            $table->dropColumn(['competitor', 'match_keyword']);
        });
    }
};
