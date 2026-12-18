<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('task_templates', function (Blueprint $table) {
            // One of TaskTemplate::ICONS: the picture a report_it template shows in the report picker and on its tasks.
            $table->string('icon', 30)->nullable()->after('category');
        });

        // The seeded report templates that already exist get theirs now (the catalog seeder does the same for new ones).
        foreach ([
            'report-cash-pull-drop' => 'arrow-down-up',
            'report-money-owed' => 'hand-coins',
            'report-item-turned-off' => 'package-x',
            'report-employee-transfer' => 'arrow-right-left',
            'report-employee-note' => 'user-round-pen',
            'report-sick-hours' => 'heart-pulse',
        ] as $slug => $icon) {
            DB::table('task_templates')->where('slug', $slug)->update(['icon' => $icon]);
        }
    }

    public function down(): void
    {
        Schema::table('task_templates', function (Blueprint $table) {
            $table->dropColumn('icon');
        });
    }
};
