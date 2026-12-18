<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('task_instances', function (Blueprint $table) {
            // The type picked when a report_it task was filed (null for every other task).
            $table->foreignId('report_type_id')->nullable()->after('trigger_id')->constrained('task_report_types')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('task_instances', function (Blueprint $table) {
            $table->dropConstrainedForeignId('report_type_id');
        });
    }
};
