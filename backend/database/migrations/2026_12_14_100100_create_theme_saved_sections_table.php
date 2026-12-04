<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saved sections (theme upgrade phase 3): a store's library of sections the merchant saved from the editor,
 * to insert again on any page. "section" = {type, settings, blocks}, already sanitized for "theme".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('theme_saved_sections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('type', 40);
            $table->string('theme', 20);
            $table->json('section');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->index('store_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('theme_saved_sections');
    }
};
