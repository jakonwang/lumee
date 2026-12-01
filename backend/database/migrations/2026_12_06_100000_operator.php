<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI store manager (AI 店长, App\Operator): once a day Claude looks at the store's numbers and runs the
 * store's own tools (research, collecting, publishing, SEO pages, lead searches, outreach, emails, campaign
 * designs) within the merchant's daily limits. Every run and every action is kept here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operator_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('trigger', 10)->default('schedule');   // schedule | manual
            $table->string('status', 10)->default('queued');      // queued | running | done | failed
            $table->text('summary')->nullable();                  // the manager's own report of the day
            $table->json('plan')->nullable();                     // [{area, title, done}] what it set out to do
            $table->unsignedSmallInteger('actions_count')->default(0);
            $table->unsignedSmallInteger('turns')->default(0);
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedSmallInteger('web_searches')->default(0);
            $table->decimal('cost_usd', 8, 4)->default(0);        // the manager's own thinking (sub-tasks such as AI rewrites are billed on top)
            $table->string('error', 500)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['store_id', 'created_at']);
        });

        Schema::create('operator_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('run_id')->constrained('operator_runs')->cascadeOnDelete();
            $table->string('tool', 40);
            $table->string('area', 12)->nullable();               // products | seo | leads | email | design | research
            $table->string('reason', 500)->nullable();            // why the manager did it
            $table->json('input')->nullable();
            $table->json('result')->nullable();
            $table->string('status', 10);                         // ok | error | blocked (limit or switched off)
            $table->string('subject_type', 40)->nullable();       // product | seo_page | lead_search | email_campaign | theme_schedule | collected_item
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->timestamps();
            $table->index(['store_id', 'tool', 'status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operator_actions');
        Schema::dropIfExists('operator_runs');
    }
};
