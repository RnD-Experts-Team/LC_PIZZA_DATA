<?php

namespace Tests\Unit\Services;

use Tests\TestCase;
use App\Services\Import\Processors\DetailOrdersProcessor;
use Illuminate\Support\Facades\DB;

class BaseTableProcessorTest extends TestCase
{
    /** @test */
    public function it_can_process_and_import_data()
    {
        $processor = new DetailOrdersProcessor();

        $testData = [
            [
                'franchise_store' => '03795',
                'business_date' => now()->toDateString(),
                'order_id' => 'ORD001',
                'gross_sales' => '25.99',
                'customer_count' => '2',
            ]
        ];

        $count = $processor->process($testData, now()->toDateString());

        $this->assertEquals(1, $count);

        $this->assertOperationalDatabaseHas('detail_orders_hot', [
            'franchise_store' => '03795',
            'order_id' => 'ORD001',
        ]);
    }

    /** @test */
    public function it_transforms_numeric_values()
    {
        $processor = new DetailOrdersProcessor();

        $testData = [
            [
                'franchise_store' => '03795',
                'business_date' => now()->toDateString(),
                'order_id' => 'ORD001',
                'gross_sales' => '25.99',
                'customer_count' => '2',
            ]
        ];

        $processor->process($testData, now()->toDateString());

        $record = DB::connection('operational')
            ->table('detail_orders_hot')
            ->where('order_id', 'ORD001')
            ->first();

        $this->assertIsFloat($record->gross_sales);
        $this->assertEquals(25.99, $record->gross_sales);
    }

    /** @test */
    public function it_handles_empty_data()
    {
        $processor = new DetailOrdersProcessor();

        $count = $processor->process([], now()->toDateString());

        $this->assertEquals(0, $count);
    }

    /** @test */
    public function it_upserts_on_duplicate_keys()
    {
        $processor = new DetailOrdersProcessor();

        // First insert
        $testData = [
            [
                'franchise_store' => '03795',
                'business_date' => now()->toDateString(),
                'order_id' => 'ORD001',
                'gross_sales' => '25.99',
            ]
        ];

        $processor->process($testData, now()->toDateString());

        // Update same record
        $testData[0]['gross_sales'] = '30.00';
        $processor->process($testData, now()->toDateString());

        $record = DB::connection('operational')
            ->table('detail_orders_hot')
            ->where('order_id', 'ORD001')
            ->first();

        $this->assertEquals(30.00, $record->gross_sales);

        // Should only have one record
        $count = DB::connection('operational')
            ->table('detail_orders_hot')
            ->where('order_id', 'ORD001')
            ->count();

        $this->assertEquals(1, $count);
    }

    /** @test */
    public function a_reimported_store_day_drops_orders_the_source_no_longer_has()
    {
        $day = now()->subDays(3)->toDateString();
        $nextDay = now()->subDays(2)->toDateString();
        $row = fn (string $date, string $order, string $royalty) => [
            'franchise_store' => '03795-00004',
            'business_date' => $date,
            'order_id' => $order,
            'transaction_type' => 'Original',
            'royalty_obligation' => $royalty,
        ];

        // First import: the source files order 1261109 under the first day.
        (new DetailOrdersProcessor())->process([
            $row($day, '1261100', '10.00'),
            $row($day, '1261109', '11.98'),
        ], $day);

        // Later imports (each a new processor, like every daily import): the source moved
        // 1261109 to the next day, so the first day's file no longer lists it.
        (new DetailOrdersProcessor())->process([$row($day, '1261100', '10.00')], $day);
        (new DetailOrdersProcessor())->process([$row($nextDay, '1261109', '11.98')], $nextDay);

        $orders = DB::connection('operational')->table('detail_orders_hot')
            ->orderBy('business_date')->orderBy('order_id')
            ->get(['business_date', 'order_id'])
            ->map(fn ($r) => substr((string) $r->business_date, 0, 10) . ' ' . $r->order_id)
            ->all();

        $this->assertSame(["{$day} 1261100", "{$nextDay} 1261109"], $orders);
    }

    /** @test */
    public function an_order_listed_twice_in_one_file_keeps_one_row()
    {
        $day = now()->subDays(3)->toDateString();
        $row = ['franchise_store' => '03795-00004', 'business_date' => $day, 'order_id' => '1', 'transaction_type' => 'Original'];

        (new DetailOrdersProcessor())->process([$row + ['gross_sales' => '5.00'], $row + ['gross_sales' => '6.00']], $day);

        $rows = DB::connection('operational')->table('detail_orders_hot')->get();
        $this->assertCount(1, $rows);
        $this->assertEquals(6.00, $rows[0]->gross_sales);
    }
}
