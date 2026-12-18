<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('task_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            // cash, people, scheduling, store, inventory, ordering, cleaning, reporting
            $table->string('category', 30);
            $table->text('description')->nullable();
            $table->text('tip')->nullable();
            // store_once, each_manager, shift_owner
            $table->string('fill_mode', 30);
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_templates');
    }
};
