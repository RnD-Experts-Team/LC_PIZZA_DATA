<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('task_help_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->nullable()->constrained('task_templates')->cascadeOnDelete();
            $table->foreignId('step_id')->nullable()->constrained('task_steps')->cascadeOnDelete();
            $table->integer('position')->default(0);
            // link, image, video, file
            $table->string('kind', 20);
            $table->string('label');
            $table->text('url')->nullable();
            $table->string('disk', 50)->nullable();
            $table->string('file_path', 500)->nullable();
            $table->string('mime_type', 150)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_help_items');
    }
};
