<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Public product Q&A (商品问答): shoppers ask on the product page, the merchant (or the AI store manager) answers,
 * published answers show on the page with FAQPage structured data. The asker gets an email once it's answered.
 * Not the AI shopping assistant's chat log (assistant_questions). See App\Catalog\ProductQuestions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 80);
            $table->string('email', 255)->nullable();
            $table->string('locale', 10)->nullable();          // the asker's language (answer email)
            $table->text('question');
            $table->text('answer')->nullable();
            $table->string('answered_by', 8)->nullable();       // user | ai
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('notified_at')->nullable();       // "your question was answered" email sent
            $table->string('status', 12)->default('pending');   // pending | published | hidden
            $table->unsignedInteger('helpful')->default(0);
            $table->timestamps();
            $table->index(['store_id', 'product_id', 'status']);
            $table->index(['store_id', 'status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_questions');
    }
};
