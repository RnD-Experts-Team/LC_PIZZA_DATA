<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Store-manager incentives: the 13 tables of BACKEND_DESIGN.md section 1.
 * Goals stay in the existing `goals` table; Items / closing / LC audit go in
 * the existing `entered_key_values`. Weeks are identified by their Tuesday.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ── Weekly scorecard ────────────────────────────────────────────────
        Schema::create('inc_weeks', function (Blueprint $table) {
            $table->id();
            $table->date('week_start')->unique();
            $table->string('status')->default('draft'); // draft | published
            $table->unsignedInteger('version')->default(0);
            $table->unsignedBigInteger('published_by')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });

        // Append-only: the latest row per (store, week, metric, field) wins.
        Schema::create('inc_score_overrides', function (Blueprint $table) {
            $table->id();
            $table->string('store_id');
            $table->date('week_start');
            $table->string('metric')->nullable(); // null for whole-card fields
            $table->string('field');               // goal | actual | points | closing_online | closing_store | total
            $table->string('old_value')->nullable();
            $table->string('new_value')->nullable(); // null = back to calculated
            $table->text('reason');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();
            $table->index(['week_start', 'store_id']);
        });

        Schema::create('inc_week_scores', function (Blueprint $table) {
            $table->id();
            $table->date('week_start');
            $table->string('store_id');
            $table->unsignedInteger('version');
            $table->decimal('points_total', 8, 2);
            $table->decimal('closing_penalty', 8, 2)->default(0);
            $table->decimal('score', 8, 2);
            $table->string('label');
            $table->boolean('total_overridden')->default(false);
            $table->json('lines');   // [{metric,label,goal,actual,points,max,lost}]
            $table->json('closing'); // {online, store, penalty}
            $table->timestamps();
            $table->unique(['week_start', 'store_id', 'version']);
        });

        // ── Disputes (copy from the Toolbox + the decision here) ────────────
        Schema::create('disputes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('toolbox_dispute_id')->nullable()->unique();
            $table->string('store_id');
            $table->date('week_start');
            $table->unsignedBigInteger('submitted_by')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->text('explanation')->nullable();
            $table->string('status')->default('submitted'); // submitted | under_review | decided
            $table->boolean('is_late')->default(false);
            $table->json('attachments')->nullable(); // [{name,url}]
            $table->timestamps();
            $table->index(['week_start', 'store_id']);
        });

        Schema::create('dispute_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dispute_id')->constrained('disputes')->cascadeOnDelete();
            $table->string('metric'); // a metric key, or 'closing'
            $table->json('snapshot'); // {goal, actual, points, max, lost} at submission
            $table->string('recommended_category')->nullable();
            $table->decimal('recommended_percent', 5, 2)->nullable();
            $table->text('recommendation_note')->nullable();
            $table->timestamps();
            $table->unique(['dispute_id', 'metric']);
        });

        // Append-only: latest row per item is the decision in force.
        Schema::create('dispute_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dispute_item_id')->constrained('dispute_items')->cascadeOnDelete();
            $table->string('category')->nullable(); // null = rejected
            $table->decimal('percent', 5, 2);
            $table->decimal('points_returned', 8, 2);
            $table->text('note')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamps();
        });

        // ── People and assignments ──────────────────────────────────────────
        Schema::create('inc_people', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique(); // pizzasys account
            $table->string('name');
            $table->string('position'); // Store Manager | Doubler | Senior
            $table->unsignedTinyInteger('shift')->nullable(); // 2 | 3
            $table->date('start_date')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('inc_assignments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->date('week_start');
            $table->string('store_id'); // 'ALL' for a Senior
            $table->unsignedTinyInteger('days')->default(7);
            $table->timestamps();
            $table->unique(['user_id', 'week_start', 'store_id']);
            $table->index(['week_start', 'store_id']);
        });

        // ── Coverage (copy from the Toolbox) ────────────────────────────────
        Schema::create('inc_coverages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('toolbox_coverage_id')->unique();
            $table->date('date');
            $table->unsignedBigInteger('absent_user_id');
            $table->unsignedBigInteger('covered_by_user_id');
            $table->text('note')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->text('deleted_reason')->nullable();
            $table->timestamps();
            $table->index('date');
        });

        // ── Month and KPI ───────────────────────────────────────────────────
        Schema::create('inc_months', function (Blueprint $table) {
            $table->id();
            $table->string('month', 7)->unique(); // Y-m
            $table->string('status')->default('open'); // open | locked | finalized
            $table->json('weeks')->nullable(); // ['Y-m-d' Tuesdays]
            $table->string('store_of_month')->nullable();
            $table->unsignedBigInteger('store_of_month_by')->nullable();
            $table->timestamp('store_of_month_at')->nullable();
            $table->json('store_of_month_people')->nullable(); // user_ids; null = everyone assigned there
            $table->unsignedBigInteger('locked_by')->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->unsignedBigInteger('finalized_by')->nullable();
            $table->timestamp('finalized_at')->nullable();
            $table->timestamps();
        });

        Schema::create('inc_kpi_results', function (Blueprint $table) {
            $table->id();
            $table->string('month', 7);
            $table->unsignedBigInteger('user_id');
            $table->decimal('average', 8, 2)->nullable();
            $table->decimal('absence', 8, 2)->default(0);
            $table->decimal('coverage', 8, 2)->default(0);
            $table->decimal('store_of_month', 8, 2)->default(0);
            $table->decimal('final_percent', 8, 2)->nullable();
            $table->decimal('lc_amount', 8, 2)->default(0);
            $table->string('excluded_reason')->nullable();
            $table->json('lines');
            $table->timestamps();
            $table->unique(['month', 'user_id']);
        });

        Schema::create('inc_kpi_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kpi_result_id')->constrained('inc_kpi_results')->cascadeOnDelete();
            $table->string('field'); // final_percent | lc_amount
            $table->decimal('old_value', 8, 2)->nullable();
            $table->decimal('new_value', 8, 2);
            $table->text('reason');
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });

        // ── One log for everything ──────────────────────────────────────────
        Schema::create('inc_audit_log', function (Blueprint $table) {
            $table->id();
            $table->string('subject'); // goal | assignment | person | override | publish | decision | coverage | month | kpi
            $table->string('subject_id')->nullable();
            $table->string('field')->nullable();
            $table->text('before')->nullable();
            $table->text('after')->nullable();
            $table->text('reason')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['subject', 'subject_id']);
        });
    }

    public function down(): void
    {
        foreach ([
            'inc_audit_log', 'inc_kpi_corrections', 'inc_kpi_results', 'inc_months',
            'inc_coverages', 'inc_assignments', 'inc_people', 'dispute_decisions',
            'dispute_items', 'disputes', 'inc_week_scores', 'inc_score_overrides', 'inc_weeks',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
