<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sample catalogue (template library): the products and collections an empty store imports with an
 * industry template are marked, so they can be listed and removed in one go before the store opens.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['products', 'collections'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->boolean('is_sample')->default(false);
            });
        }
    }

    public function down(): void
    {
        foreach (['products', 'collections'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropColumn('is_sample');
            });
        }
    }
};
