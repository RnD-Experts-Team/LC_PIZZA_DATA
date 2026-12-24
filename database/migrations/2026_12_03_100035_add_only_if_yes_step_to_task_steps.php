<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A step that is asked only when an earlier yes/no step of the same template is answered Yes. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_steps', function (Blueprint $table) {
            $table->foreignId('only_if_yes_step_id')->nullable()->constrained('task_steps')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('task_steps', function (Blueprint $table) {
            $table->dropConstrainedForeignId('only_if_yes_step_id');
        });
    }
};
