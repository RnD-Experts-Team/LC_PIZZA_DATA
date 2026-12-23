<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // One disputed line of one store's weekly score.
        Schema::create('score_disputes', function (Blueprint $table) {
            $table->id();
            $table->string('store_id', 50);
            $table->date('week_start');
            // The score's line: labor, hnr_plus, ... or non_negotiable (the penalty).
            $table->string('line', 50);
            $table->string('category', 50);
            $table->text('reason');
            $table->unsignedBigInteger('submitted_by_user_id');
            // Share of the lost points given back; null = not decided yet, 0 = rejected. The points
            // themselves are always worked out from the current score, never stored.
            $table->decimal('approved_percent', 5, 2)->nullable();
            $table->text('decision_note')->nullable();
            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['store_id', 'week_start', 'line']);
            $table->index('week_start');
        });

        Schema::create('score_dispute_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dispute_id')->constrained('score_disputes')->cascadeOnDelete();
            $table->string('file_path');
            $table->string('original_name');
            $table->string('mime_type')->nullable();
            $table->timestamps();
        });

        // A week moved out of its own fiscal period: into another one, or (nulls) into none.
        // One row per week, so a week can never count in two periods.
        Schema::create('kpi_week_overrides', function (Blueprint $table) {
            $table->id();
            $table->date('week_start')->unique();
            $table->unsignedSmallInteger('year')->nullable();
            $table->unsignedTinyInteger('period')->nullable();
            $table->timestamps();

            $table->index(['year', 'period']);
        });

        Schema::create('kpi_stores_of_month', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('period');
            $table->string('store_id', 50);
            $table->timestamps();

            $table->unique(['year', 'period']);
        });

        // Picked by hand for each period; everyone else counts as a Store Manager.
        Schema::create('kpi_doublers', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('period');
            $table->unsignedBigInteger('user_id');
            $table->timestamps();

            $table->unique(['year', 'period', 'user_id']);
        });

        // Who ran each store in a week; a null user = nobody did. A store-week without any
        // row uses today's Store Manager roles.
        Schema::create('kpi_manager_weeks', function (Blueprint $table) {
            $table->id();
            $table->date('week_start');
            $table->string('store_id', 50);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();

            $table->unique(['week_start', 'store_id', 'user_id']);
        });

        // A day one manager took off and another one covered.
        Schema::create('kpi_flex_days', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->unsignedBigInteger('absent_user_id');
            $table->unsignedBigInteger('covering_user_id');
            $table->unsignedBigInteger('created_by_user_id');
            $table->timestamps();

            $table->unique(['date', 'absent_user_id']);
        });

        // What each person was paid on. Rows are only added: paying a period again is a new version.
        Schema::create('kpi_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('period');
            $table->unsignedSmallInteger('version');
            $table->unsignedBigInteger('user_id');
            $table->string('position', 20);
            $table->decimal('base', 8, 2)->nullable();
            $table->decimal('flex', 8, 2);
            $table->decimal('bonus', 8, 2);
            $table->decimal('kpi', 8, 2);
            $table->unsignedBigInteger('saved_by_user_id');
            $table->timestamps();

            $table->unique(['year', 'period', 'version', 'user_id']);
        });
    }

    public function down(): void
    {
        foreach (['kpi_payments', 'kpi_flex_days', 'kpi_manager_weeks', 'kpi_doublers', 'kpi_stores_of_month', 'kpi_week_overrides', 'score_dispute_files', 'score_disputes'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
