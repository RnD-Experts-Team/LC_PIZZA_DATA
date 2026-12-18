<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('store_cash_settings', function (Blueprint $table) {
            $table->id();
            // store number, e.g. 03795-00012
            $table->string('store_id', 50)->unique();
            $table->decimal('safe_fund_amount', 10, 2)->nullable();
            $table->decimal('register_float', 10, 2)->default(50);
            $table->decimal('over_short_tolerance', 10, 2)->default(5);
            $table->unsignedTinyInteger('deposit_weekday')->nullable(); // ISO 1..7
            $table->string('bank_name')->nullable();
            $table->string('bank_account_ending', 8)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_cash_settings');
    }
};
