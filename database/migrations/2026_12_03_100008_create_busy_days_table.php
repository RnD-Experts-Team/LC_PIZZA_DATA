<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('busy_days', function (Blueprint $table) {
            $table->id();
            // null = every store
            $table->string('store_id', 50)->nullable();
            $table->date('date');
            $table->string('label');
            $table->timestamps();

            $table->index(['store_id', 'date']);
            $table->index('date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('busy_days');
    }
};
