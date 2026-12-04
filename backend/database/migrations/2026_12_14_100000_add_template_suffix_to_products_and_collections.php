<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Alternate theme templates (theme upgrade phase 3): a product or collection can use "product.{suffix}" /
 * "collection.{suffix}" of the theme instead of the default template. Null = the default one. A suffix the
 * theme doesn't have falls back to the default template, so nothing is checked against the theme here.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['products', 'collections'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->string('template_suffix', 40)->nullable()->after('handle');
            });
        }
    }

    public function down(): void
    {
        foreach (['products', 'collections'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropColumn('template_suffix');
            });
        }
    }
};
