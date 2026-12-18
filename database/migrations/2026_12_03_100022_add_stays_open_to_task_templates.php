<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('task_templates', function (Blueprint $table) {
            // An exception that must be resolved: its instances are never marked missed, they stay overdue until done.
            $table->boolean('stays_open')->default(false)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('task_templates', function (Blueprint $table) {
            $table->dropColumn('stays_open');
        });
    }
};
