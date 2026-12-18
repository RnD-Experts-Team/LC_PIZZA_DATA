<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            // null = pizzasys has no time zone for the store: it is treated as New York, and shown as missing.
            $table->string('timezone', 64)->nullable()->default(null)->change();
        });
    }

    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->string('timezone', 64)->default('America/New_York')->change();
        });
    }
};
