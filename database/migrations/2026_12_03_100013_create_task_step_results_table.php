<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('task_step_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('instance_id')->constrained('task_instances')->cascadeOnDelete();
            $table->foreignId('step_id')->constrained('task_steps')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->text('value_text')->nullable();
            $table->decimal('value_number', 14, 4)->nullable();
            $table->boolean('value_boolean')->nullable();
            $table->foreignId('choice_id')->nullable()->constrained('task_step_choices')->nullOnDelete();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->text('note')->nullable();
            $table->boolean('check_passed')->nullable();
            $table->boolean('is_mistaken')->default(false);
            $table->dateTime('superseded_at')->nullable();
            $table->unsignedBigInteger('corrected_from_id')->nullable();
            $table->timestamps();

            $table->foreign('corrected_from_id')->references('id')->on('task_step_results')->nullOnDelete();
            $table->index(['instance_id', 'step_id', 'is_mistaken']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_step_results');
    }
};
