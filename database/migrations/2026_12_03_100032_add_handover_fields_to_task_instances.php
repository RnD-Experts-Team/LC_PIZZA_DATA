<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Leave a task": a manager leaves a task for the next person, the whole store or one manager.
 * The pictures they add are help items of that one instance.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_instances', function (Blueprint $table) {
            $table->string('title', 200)->nullable()->after('note');
            $table->text('details')->nullable()->after('title');
            $table->unsignedBigInteger('left_by_user_id')->nullable()->after('details')->index();
        });

        Schema::table('task_help_items', function (Blueprint $table) {
            $table->foreignId('instance_id')->nullable()->after('step_id')->constrained('task_instances')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('task_help_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('instance_id');
        });

        Schema::table('task_instances', function (Blueprint $table) {
            $table->dropIndex(['left_by_user_id']);
            $table->dropColumn(['title', 'details', 'left_by_user_id']);
        });
    }
};
