<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The target of the second number ("Pressed now" of the 18 oz dough), copied when saved like expected.
        Schema::table('task_result_items', function (Blueprint $table) {
            $table->decimal('second_expected', 14, 4)->nullable()->after('second_value');
        });
    }

    public function down(): void
    {
        Schema::table('task_result_items', fn (Blueprint $table) => $table->dropColumn('second_expected'));
    }
};
