<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('task_triggers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained('task_templates')->cascadeOnDelete();
            // store number, e.g. 03795-00012
            $table->string('store_id', 50);
            // calendar, store_open, store_close, shift_start, shift_end, clock_out, birthday,
            // sensor_out_of_range, pos_ready, follow_up, report_it
            $table->string('type', 30);
            $table->integer('offset_minutes')->default(0);
            $table->integer('appear_before_minutes')->default(0);
            $table->integer('late_after_minutes')->nullable();

            // daily, weekly, monthly, yearly (calendar triggers)
            $table->string('frequency_type', 20)->nullable();
            $table->unsignedSmallInteger('interval')->default(1);
            $table->unsignedTinyInteger('month_day')->nullable();
            $table->tinyInteger('week_of_month')->nullable(); // 1..4 or -1 (last)
            $table->unsignedTinyInteger('week_day')->nullable(); // ISO 1..7
            $table->unsignedTinyInteger('year_month')->nullable();

            $table->time('due_time')->nullable();
            $table->unsignedTinyInteger('due_day_offset')->default(0);
            // store, or an IANA zone such as Asia/Damascus
            $table->string('due_zone', 64)->default('store');
            // any, only, skip
            $table->string('busy_days', 10)->default('any');

            $table->date('starts_at');
            $table->date('ends_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['store_id', 'type', 'is_active']);
            $table->index('template_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_triggers');
    }
};
