<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('task_proofs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('result_id')->constrained('task_step_results')->cascadeOnDelete();
            // camera, photo, video, file
            $table->string('kind', 20);
            $table->string('camera_tile', 20)->nullable();
            $table->string('disk', 50);
            $table->string('file_path', 500);
            $table->string('original_name');
            $table->string('mime_type', 150);
            $table->unsignedBigInteger('size');
            $table->dateTime('captured_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_proofs');
    }
};
