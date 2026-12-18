<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('task_triggers', function (Blueprint $table) {
            // interval triggers: minutes between checks during the operating window
            $table->unsignedSmallInteger('repeat_minutes')->nullable()->after('due_zone');
            // supplier_cutoff: pepsi | blueline; order_delivery: a vendor name filter (contains)
            $table->string('supplier', 20)->nullable()->after('repeat_minutes');
        });
    }

    public function down(): void
    {
        Schema::table('task_triggers', function (Blueprint $table) {
            $table->dropColumn(['repeat_minutes', 'supplier']);
        });
    }
};
