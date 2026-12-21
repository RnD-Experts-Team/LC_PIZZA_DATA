<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The `pos_limit` trigger ("Yesterday's number missed its limit"): the metric, how it is compared and
 * the limit. The task it makes keeps what it was made with, since saving triggers replaces them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_triggers', function (Blueprint $table) {
            $table->string('metric', 40)->nullable()->after('supplier');
            // above, below, either_way (the absolute value above the limit)
            $table->string('comparison', 12)->nullable()->after('metric');
            $table->decimal('limit_value', 12, 2)->nullable()->after('comparison');
        });

        Schema::table('task_instances', function (Blueprint $table) {
            $table->string('limit_metric', 40)->nullable()->after('left_by_user_id');
            $table->string('limit_comparison', 12)->nullable()->after('limit_metric');
            $table->decimal('limit_value', 12, 2)->nullable()->after('limit_comparison');
            // Yesterday's number that missed the limit.
            $table->decimal('limit_actual', 14, 4)->nullable()->after('limit_value');
        });
    }

    public function down(): void
    {
        Schema::table('task_instances', function (Blueprint $table) {
            $table->dropColumn(['limit_metric', 'limit_comparison', 'limit_value', 'limit_actual']);
        });

        Schema::table('task_triggers', function (Blueprint $table) {
            $table->dropColumn(['metric', 'comparison', 'limit_value']);
        });
    }
};
