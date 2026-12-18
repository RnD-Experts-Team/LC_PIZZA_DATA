<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('store_supplier_schedules', function (Blueprint $table) {
            $table->id();
            // store number, e.g. 03795-00012
            $table->string('store_id', 50);
            // pepsico, gj, blueline (a store has at most one of pepsico / gj)
            $table->string('supplier', 20);
            $table->unsignedTinyInteger('cutoff_weekday'); // ISO 1..7
            $table->time('cutoff_time'); // in the store's time zone
            $table->unsignedTinyInteger('delivery_weekday')->nullable(); // ISO 1..7
            // a one-off date for the next cutoff; wins over the weekday while it is today or later
            $table->date('next_cutoff_on')->nullable();
            $table->timestamps();

            $table->unique(['store_id', 'supplier']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_supplier_schedules');
    }
};
