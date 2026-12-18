<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Replica of the pizzasys stores table (fed by auth.v1.store.* events).
     * `id` is the pizzasys primary key, so it is not auto-increment.
     */
    public function up(): void
    {
        Schema::create('stores', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
            $table->string('store_number', 50)->unique();
            $table->string('name')->nullable();
            $table->string('timezone', 64)->default('America/New_York');
            $table->time('open_utc')->nullable();
            $table->time('close_utc')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stores');
    }
};
