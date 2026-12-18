<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('task_report_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained('task_templates')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->string('label');
            // The role that must OK a report of this type at its store. Null = no confirmation.
            $table->string('approval_role')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['template_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_report_types');
    }
};
