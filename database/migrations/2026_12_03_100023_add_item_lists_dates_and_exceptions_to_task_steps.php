<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('task_steps', function (Blueprint $table) {
            // answer_type item_list: where the rows come from (fixed, free, dough_sauce, pressed_dough, hnr_items),
            // the labels of its one or two number columns, and when a row is flagged.
            $table->string('item_source', 30)->nullable()->after('check_setting');
            $table->string('item_value_label', 60)->nullable()->after('item_source');
            $table->string('item_second_label', 60)->nullable()->after('item_value_label');
            $table->string('item_flag_rule', 30)->nullable()->after('item_second_label');
            // check_type percent_of_target: the share of the target that passes (85 = 85%).
            $table->unsignedTinyInteger('check_percent')->nullable()->after('item_flag_rule');
            // A flagged row or a failed check opens one task of this template, which stays open until resolved.
            $table->foreignId('exception_template_id')->nullable()->after('check_percent')->constrained('task_templates')->nullOnDelete();
        });

        Schema::table('task_step_results', function (Blueprint $table) {
            $table->date('value_date')->nullable()->after('value_boolean');
        });
    }

    public function down(): void
    {
        Schema::table('task_step_results', function (Blueprint $table) {
            $table->dropColumn('value_date');
        });

        Schema::table('task_steps', function (Blueprint $table) {
            $table->dropConstrainedForeignId('exception_template_id');
            $table->dropColumn(['item_source', 'item_value_label', 'item_second_label', 'item_flag_rule', 'check_percent']);
        });
    }
};
