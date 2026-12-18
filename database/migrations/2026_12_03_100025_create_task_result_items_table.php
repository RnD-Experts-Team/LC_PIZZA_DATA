<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // The rows of an item_list answer. label, unit and expected are copied when saved, so a
        // result keeps what was asked even if the list or the plan changes later.
        Schema::create('task_result_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('result_id')->constrained('task_step_results')->cascadeOnDelete();
            $table->foreignId('step_item_id')->nullable()->constrained('task_step_items')->nullOnDelete();
            // The source's own key (dough_sauce_ingredients.key, hnr item id); null for fixed and free rows.
            $table->string('ref_key', 60)->nullable();
            $table->string('label', 120);
            $table->string('unit', 30)->nullable();
            $table->decimal('expected', 14, 4)->nullable();
            $table->decimal('value', 14, 4)->nullable();
            $table->decimal('second_value', 14, 4)->nullable();
            $table->boolean('resolved')->nullable();
            $table->string('note', 500)->nullable();
            $table->boolean('flagged')->default(false);
            $table->timestamps();

            $table->index(['result_id', 'flagged']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_result_items');
    }
};
