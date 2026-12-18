<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('task_template_overseer_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained('task_templates')->cascadeOnDelete();
            // Whoever holds this role at a store sees the template's results there in Task review.
            $table->string('role_name');

            $table->unique(['template_id', 'role_name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_template_overseer_roles');
    }
};
