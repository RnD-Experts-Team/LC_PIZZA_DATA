<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('task_step_choices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('step_id')->constrained('task_steps')->cascadeOnDelete();
            $table->integer('position');
            $table->string('label');
            $table->foreignId('follow_up_template_id')->nullable()->constrained('task_templates')->nullOnDelete();
            $table->integer('follow_up_due_minutes')->nullable();
            // operations_call_off, operations_no_show
            $table->string('action', 30)->nullable();
            $table->timestamps();

            $table->index(['step_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_step_choices');
    }
};
