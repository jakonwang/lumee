<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Talking to the AI store manager (和 AI 店长对话): a conversation is one operator run of kind 'chat' (so cost,
 * actions and the audit log are the same as for scheduled runs); its messages are kept here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operator_runs', function (Blueprint $table) {
            $table->string('title', 120)->nullable()->after('kind');   // chats: the first message, trimmed
        });

        Schema::create('operator_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('run_id')->constrained('operator_runs')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('role', 10);                    // user | assistant | tool
            $table->json('content');                       // blocks: text {text} | tool_use {name, input, action_id, status} | tool_result {name, status, summary}
            $table->timestamp('created_at')->nullable();
            $table->index(['store_id', 'run_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operator_messages');
        Schema::table('operator_runs', function (Blueprint $table) {
            $table->dropColumn('title');
        });
    }
};
