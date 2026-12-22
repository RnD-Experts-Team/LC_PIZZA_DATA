<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // The fixed rows of an item_list step (item_source fixed), in order.
        Schema::create('task_step_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('step_id')->constrained('task_steps')->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            $table->string('label', 120);
            $table->string('unit', 30)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_step_items');
    }
};
