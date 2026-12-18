<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('task_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('instance_id')->unique()->constrained('task_instances')->cascadeOnDelete();
            // The role that may decide it at the instance's store (copied from the report type).
            $table->string('role_name');
            // pending, approved, rejected
            $table->string('status', 20)->default('pending');
            $table->dateTime('requested_at');
            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->dateTime('decided_at')->nullable();
            // Required when rejected.
            $table->text('reason')->nullable();
            $table->timestamps();

            $table->index(['status', 'role_name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_approvals');
    }
};
