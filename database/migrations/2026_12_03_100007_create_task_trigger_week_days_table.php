<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('task_trigger_week_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trigger_id')->constrained('task_triggers')->cascadeOnDelete();
            $table->unsignedTinyInteger('iso_day'); // 1 (Mon) .. 7 (Sun)

            $table->unique(['trigger_id', 'iso_day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_trigger_week_days');
    }
};
