<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // What each person gains or loses on an LC Audit, in dollars. It holds from the period
        // it was set in until a later period sets another one.
        Schema::create('kpi_lc_audit_amounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('period');
            $table->unsignedBigInteger('user_id');
            $table->decimal('amount', 8, 2);
            $table->timestamps();

            $table->unique(['year', 'period', 'user_id']);
        });

        // Dollars, beside the KPI. Null = nothing known when it was paid.
        Schema::table('kpi_payments', function (Blueprint $table) {
            $table->decimal('lc_audit', 8, 2)->nullable()->after('kpi');
        });
    }

    public function down(): void
    {
        Schema::table('kpi_payments', function (Blueprint $table) {
            $table->dropColumn('lc_audit');
        });
        Schema::dropIfExists('kpi_lc_audit_amounts');
    }
};
