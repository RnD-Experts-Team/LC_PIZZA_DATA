<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('task_instances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained('task_templates')->cascadeOnDelete();
            // store number, e.g. 03795-00012
            $table->string('store_id', 50);
            // store-local date; all *_at columns are UTC
            $table->date('business_date');
            $table->foreignId('trigger_id')->nullable()->constrained('task_triggers')->nullOnDelete();
            // calendar, store_open, store_close, shift, clock_out, birthday, sensor, pos, follow_up, report_it
            $table->string('source_type', 30);
            $table->string('source_ref')->nullable();
            $table->string('occurrence_key', 120);
            // user id for each_manager, else 0
            $table->unsignedInteger('assignee_key')->default(0);
            $table->unsignedBigInteger('assigned_user_id')->nullable();
            $table->unsignedBigInteger('subject_employee_id')->nullable();
            $table->string('subject_name')->nullable();
            $table->foreignId('parent_instance_id')->nullable()->constrained('task_instances')->nullOnDelete();
            $table->dateTime('appears_at');
            $table->dateTime('due_at');
            $table->dateTime('late_at')->nullable();
            // open, done, skipped, missed, cancelled, waiting_approval, rejected
            $table->string('status', 20)->default('open');
            $table->text('skip_reason')->nullable();
            $table->unsignedBigInteger('completed_by_user_id')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('snoozed_until')->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->dateTime('notified_due_at')->nullable();
            $table->dateTime('notified_late_at')->nullable();
            $table->timestamps();

            $table->unique(['template_id', 'store_id', 'occurrence_key', 'assignee_key'], 'task_instances_occurrence_unique');
            $table->index(['store_id', 'business_date']);
            $table->index(['status', 'due_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_instances');
    }
};
