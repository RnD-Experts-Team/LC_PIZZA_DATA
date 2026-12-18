<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('task_report_type_approval_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('report_type_id')->constrained('task_report_types')->cascadeOnDelete();
            // Whoever holds this role at the report's store may OK it. Any one of the type's roles decides.
            $table->string('role_name');

            $table->unique(['report_type_id', 'role_name']);
        });

        DB::table('task_report_types')->whereNotNull('approval_role')->where('approval_role', '!=', '')
            ->orderBy('id')->get(['id', 'approval_role'])
            ->each(fn ($type) => DB::table('task_report_type_approval_roles')
                ->insert(['report_type_id' => $type->id, 'role_name' => $type->approval_role]));

        Schema::table('task_report_types', function (Blueprint $table) {
            $table->dropColumn('approval_role');
        });
    }

    public function down(): void
    {
        Schema::table('task_report_types', function (Blueprint $table) {
            $table->string('approval_role')->nullable()->after('label');
        });

        DB::table('task_report_type_approval_roles')->orderBy('id')->get()->unique('report_type_id')
            ->each(fn ($row) => DB::table('task_report_types')->where('id', $row->report_type_id)
                ->update(['approval_role' => $row->role_name]));

        Schema::dropIfExists('task_report_type_approval_roles');
    }
};
