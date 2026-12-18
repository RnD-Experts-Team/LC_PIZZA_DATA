<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('task_instances', function (Blueprint $table) {
            // Why a generator cancelled the task, in words the store reads ("Called off (Sick): recorded in the schedule.").
            $table->string('cancel_reason')->nullable()->after('cancelled_by_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('task_instances', function (Blueprint $table) {
            $table->dropColumn('cancel_reason');
        });
    }
};
