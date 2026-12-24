<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // A step that wants every screen of the store saves the room name of the screen each screenshot is from.
        Schema::table('task_proofs', function (Blueprint $table) {
            $table->string('camera_tile')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('task_proofs', function (Blueprint $table) {
            $table->string('camera_tile', 20)->nullable()->change();
        });
    }
};
