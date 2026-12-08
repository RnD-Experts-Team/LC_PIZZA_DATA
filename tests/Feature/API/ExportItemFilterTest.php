<?php

namespace Tests\Feature\API;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * item_ids on GET /api/export/csv and /api/export/json: the item models return
 * only the listed items; other models refuse the parameter. The aggregation and
 * operational databases are in-memory sqlite with just the columns read here.
 */
class ExportItemFilterTest extends TestCase
{
    private const HOURLY_COLUMNS = [
        'franchise_store', 'business_date', 'hour', 'item_id', 'menu_item_name', 'menu_item_account',
        'quantity_sold', 'gross_sales', 'net_sales', 'avg_item_price',
        'delivery_quantity', 'carryout_quantity', 'modified_quantity', 'refunded_quantity',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $memory = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false];
        config([
            'database.connections.aggregation' => $memory,
            'database.connections.operational' => $memory,
            'cache.default' => 'array',
        ]);
        DB::purge('aggregation');
        DB::purge('operational');

        Schema::connection('aggregation')->create('hourly_item_summary', function (Blueprint $table) {
            $table->id();
            foreach (self::HOURLY_COLUMNS as $column) {
                $table->string($column)->nullable();
            }
        });
        $rows = [];
        foreach (['101001', '101002', '101003'] as $item) {
            foreach (['03795', '03796'] as $store) {
                $rows[] = [
                    'franchise_store' => $store, 'business_date' => '2026-11-02', 'hour' => '12', 'item_id' => $item,
                ] + array_fill_keys(self::HOURLY_COLUMNS, null);
            }
        }
        DB::connection('aggregation')->table('hourly_item_summary')->insert($rows);

        Schema::connection('operational')->create('order_line_hot', function (Blueprint $table) {
            $table->id();
            $table->string('franchise_store');
            $table->date('business_date');
            $table->string('item_id')->nullable();
        });
        $today = now()->toDateString();
        DB::connection('operational')->table('order_line_hot')->insert([
            ['franchise_store' => '03795', 'business_date' => $today, 'item_id' => '101001'],
            ['franchise_store' => '03795', 'business_date' => $today, 'item_id' => '101002'],
            ['franchise_store' => '03795', 'business_date' => $today, 'item_id' => '101003'],
        ]);
    }

    public function test_json_filters_an_aggregation_model_by_a_comma_list(): void
    {
        $response = $this->withoutMiddleware()
            ->getJson('/api/export/json?model=hourly_item_summary&start=2026-11-02&end=2026-11-02&item_ids=101001,%20101003,101001')
            ->assertOk();

        $this->assertSame(4, $response->json('record_count'));
        $this->assertEqualsCanonicalizing(['101001', '101003'], array_unique(array_column($response->json('data'), 'item_id')));
    }

    public function test_json_takes_repeated_item_ids_and_combines_with_store(): void
    {
        $response = $this->withoutMiddleware()
            ->getJson('/api/export/json?model=hourly_item_summary&store=03796&item_ids[]=101002&item_ids[]=101003')
            ->assertOk();

        $data = $response->json('data');
        $this->assertCount(2, $data);
        $this->assertSame(['03796'], array_values(array_unique(array_column($data, 'franchise_store'))));
        $this->assertEqualsCanonicalizing(['101002', '101003'], array_column($data, 'item_id'));
    }

    public function test_json_filters_a_hot_warehouse_model(): void
    {
        $today = now()->toDateString();
        $response = $this->withoutMiddleware()
            ->getJson("/api/export/json?model=order_line&start={$today}&end={$today}&item_ids=101002")
            ->assertOk();

        $this->assertSame(['101002'], array_column($response->json('data'), 'item_id'));
    }

    public function test_no_or_empty_item_ids_returns_every_item(): void
    {
        foreach (['', '&item_ids=', '&item_ids=,%20,'] as $suffix) {
            $this->withoutMiddleware()
                ->getJson('/api/export/json?model=hourly_item_summary' . $suffix)
                ->assertOk()
                ->assertJsonPath('record_count', 6);
        }
    }

    public function test_csv_writes_only_the_listed_items(): void
    {
        $response = $this->withoutMiddleware()
            ->get('/api/export/csv?model=hourly_item_summary&start=2026-11-02&end=2026-11-02&item_ids=101002')
            ->assertOk();

        $lines = array_map('str_getcsv', array_filter(explode("\n", file_get_contents($response->baseResponse->getFile()->getPathname()))));
        $header = array_shift($lines);
        $this->assertSame(self::HOURLY_COLUMNS, $header);
        $this->assertCount(2, $lines);
        $itemIndex = array_search('item_id', $header, true);
        $this->assertSame(['101002', '101002'], array_column($lines, $itemIndex));
    }

    public function test_item_ids_are_refused_for_models_without_menu_items(): void
    {
        foreach (['hourly_store_summary', 'waste', 'alta_inventory_waste'] as $model) {
            $this->withoutMiddleware()
                ->getJson("/api/export/json?model={$model}&item_ids=101001")
                ->assertStatus(422)
                ->assertJsonValidationErrors(['item_ids']);
        }

        foreach (['all', 'detail_orders'] as $model) {
            $this->withoutMiddleware()
                ->getJson("/api/export/csv?model={$model}&item_ids=101001")
                ->assertStatus(422)
                ->assertJsonValidationErrors(['item_ids']);
        }
    }

    public function test_too_many_or_too_long_item_ids_are_refused(): void
    {
        $this->withoutMiddleware()
            ->getJson('/api/export/json?model=hourly_item_summary&item_ids=' . implode(',', range(1, 1001)))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['item_ids']);

        $this->withoutMiddleware()
            ->getJson('/api/export/json?model=hourly_item_summary&item_ids=' . str_repeat('9', 21))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['item_ids']);
    }
}
