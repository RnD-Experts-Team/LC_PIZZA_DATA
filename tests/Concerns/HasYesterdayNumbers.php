<?php

namespace Tests\Concerns;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a pos_limit trigger reads: the daily store summary columns it needs (on the test's aggregation
 * connection) and waste_hot (the operational connection, here one more in-memory sqlite).
 */
trait HasYesterdayNumbers
{
    protected function setUpYesterdayNumbers(): void
    {
        Schema::connection('aggregation')->table('daily_store_summary', function (Blueprint $table) {
            $table->decimal('net_sales', 15, 2)->default(0);
            $table->integer('cancelled_orders')->default(0);
            $table->integer('refunded_orders')->default(0);
            $table->integer('portal_used_orders')->default(0);
            $table->decimal('portal_on_time_rate', 5, 2)->default(0);
        });

        config(['database.connections.operational' => config('database.connections.sqlite')]);
        DB::purge('operational');
        Schema::connection('operational')->create('waste_hot', function (Blueprint $table) {
            $table->id();
            $table->date('business_date');
            $table->string('franchise_store', 20);
            $table->decimal('item_cost', 8, 4)->nullable();
            $table->integer('quantity')->nullable();
        });
    }

    protected function day(string $store, string $date, array $numbers = []): void
    {
        DB::connection('aggregation')->table('daily_store_summary')->insert(['franchise_store' => $store, 'business_date' => $date] + $numbers);
    }

    protected function waste(string $store, string $date, float $cost, int $quantity): void
    {
        DB::connection('operational')->table('waste_hot')->insert(['franchise_store' => $store, 'business_date' => $date, 'item_cost' => $cost, 'quantity' => $quantity]);
    }
}
