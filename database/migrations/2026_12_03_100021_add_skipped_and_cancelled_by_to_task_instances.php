<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('task_instances', function (Blueprint $table) {
            // Who skipped the task (like completed_by_user_id for done).
            $table->unsignedBigInteger('skipped_by_user_id')->nullable()->after('skip_reason');
            // A report filed by mistake, taken back by the one who filed it.
            $table->dateTime('cancelled_at')->nullable()->after('completed_at');
            $table->unsignedBigInteger('cancelled_by_user_id')->nullable()->after('cancelled_at');
        });
    }

    public function down(): void
    {
        Schema::table('task_instances', function (Blueprint $table) {
            $table->dropColumn(['skipped_by_user_id', 'cancelled_at', 'cancelled_by_user_id']);
        });
    }
};
