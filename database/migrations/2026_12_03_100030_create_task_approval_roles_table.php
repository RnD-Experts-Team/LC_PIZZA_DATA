<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('task_approval_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('approval_id')->constrained('task_approvals')->cascadeOnDelete();
            // The roles that may decide the approval at its store, as the report type had them when it was requested.
            $table->string('role_name');

            $table->unique(['approval_id', 'role_name']);
        });

        DB::table('task_approvals')->orderBy('id')->get(['id', 'role_name'])
            ->each(fn ($approval) => DB::table('task_approval_roles')
                ->insert(['approval_id' => $approval->id, 'role_name' => $approval->role_name]));

        Schema::table('task_approvals', function (Blueprint $table) {
            $table->dropIndex(['status', 'role_name']);
            $table->dropColumn('role_name');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::table('task_approvals', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->string('role_name')->default('')->after('instance_id');
        });

        DB::table('task_approval_roles')->orderBy('id')->get()->unique('approval_id')
            ->each(fn ($row) => DB::table('task_approvals')->where('id', $row->approval_id)
                ->update(['role_name' => $row->role_name]));

        Schema::table('task_approvals', function (Blueprint $table) {
            $table->index(['status', 'role_name']);
        });

        Schema::dropIfExists('task_approval_roles');
    }
};
