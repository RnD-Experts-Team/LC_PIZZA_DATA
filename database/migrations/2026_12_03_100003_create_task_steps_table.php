<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('task_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained('task_templates')->cascadeOnDelete();
            $table->integer('position');
            $table->string('slug');
            $table->string('title');
            $table->text('tip')->nullable();
            // none, boolean, number, money, decimal, text, choice, employee
            $table->string('answer_type', 20)->default('none');
            $table->boolean('answer_required')->default(false);
            // none, camera, photo, video, file, camera_or_photo
            $table->string('proof_type', 20)->default('none');
            $table->boolean('proof_required')->default(false);
            $table->boolean('proof_multiple')->default(false);
            // making, landing, boh, register, any
            $table->string('camera_tile', 20)->nullable();
            // equals_setting, within_pos_tolerance
            $table->string('check_type', 30)->nullable();
            // register_float, safe_fund
            $table->string('check_setting', 30)->nullable();
            $table->timestamps();

            $table->unique(['template_id', 'slug']);
            $table->index(['template_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_steps');
    }
};
