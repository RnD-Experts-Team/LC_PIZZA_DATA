<?php

namespace Tests\Feature\Console;

use App\Jobs\ProcessCsvImportJob;
use App\Services\Import\Processors\OrderLineProcessor;
use App\Services\Import\Processors\SummaryItemsProcessor;
use App\Services\Import\Processors\WasteProcessor;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Manual imports write each day where it is read from: recent days in the hot
 * tables, days past the 90-day cutoff in the archive, replacing what was there.
 */
class ImportOldDaysTest extends TestCase
{
    private const STORE = '03795-00008';

    private string $oldDay;

    private string $recentDay;

    protected function setUp(): void
    {
        parent::setUp();

        $memory = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false];
        config(['database.connections.operational' => $memory, 'database.connections.archive' => $memory, 'cache.default' => 'array']);
        DB::purge('operational');
        DB::purge('archive');

        $columns = [
            'order_line' => (fn () => $this->getFillableColumns())->call(new OrderLineProcessor()),
            'waste' => (fn () => $this->getFillableColumns())->call(new WasteProcessor()),
            'summary_items' => (fn () => $this->getFillableColumns())->call(new SummaryItemsProcessor()),
        ];
        foreach ($columns as $table => $names) {
            foreach (['operational' => '_hot', 'archive' => '_archive'] as $connection => $suffix) {
                Schema::connection($connection)->create($table . $suffix, function (Blueprint $blueprint) use ($table, $names) {
                    $blueprint->id();
                    foreach ($names as $name) {
                        $blueprint->string($name)->nullable();
                    }
                    if ($table === 'summary_items') {
                        $blueprint->unique(['franchise_store', 'business_date', 'menu_item_name', 'item_id']);
                    }
                });
            }
        }

        $this->oldDay = now()->subDays(91)->toDateString();
        $this->recentDay = now()->subDays(90)->toDateString();
    }

    public function test_an_old_day_replaces_its_archive_rows_and_keeps_every_chunk(): void
    {
        $this->line('archive', 'order_line_archive', self::STORE, $this->oldDay, 'stale');
        $this->line('operational', 'order_line_hot', self::STORE, $this->oldDay, 'stale');
        $this->line('archive', 'order_line_archive', '03795-00009', $this->oldDay, 'other store');

        $this->import(OrderLineProcessor::class, $this->orderLines($this->oldDay, 1201));

        $archive = DB::connection('archive')->table('order_line_archive');
        $this->assertSame(1201, (clone $archive)->where('franchise_store', self::STORE)->count());
        $this->assertSame(1201, (clone $archive)->where('franchise_store', self::STORE)->distinct()->count('order_id'));
        $this->assertSame(0, (clone $archive)->where('order_id', 'stale')->count());
        $this->assertSame(1, (clone $archive)->where('franchise_store', '03795-00009')->count());
        $this->assertSame(0, DB::connection('operational')->table('order_line_hot')->count());
    }

    public function test_importing_an_old_day_twice_does_not_double_it(): void
    {
        $this->import(OrderLineProcessor::class, $this->orderLines($this->oldDay, 700));
        $this->import(OrderLineProcessor::class, $this->orderLines($this->oldDay, 700));

        $this->assertSame(700, DB::connection('archive')->table('order_line_archive')->count());
    }

    public function test_one_file_can_hold_recent_and_old_days(): void
    {
        $this->import(OrderLineProcessor::class, [
            ...$this->orderLines($this->oldDay, 300),
            ...$this->orderLines($this->recentDay, 600),
        ]);

        $this->assertSame(300, DB::connection('archive')->table('order_line_archive')->where('business_date', $this->oldDay)->count());
        $this->assertSame(0, DB::connection('archive')->table('order_line_archive')->where('business_date', $this->recentDay)->count());
        $this->assertSame(600, DB::connection('operational')->table('order_line_hot')->count());
    }

    public function test_an_upsert_table_updates_the_archived_row(): void
    {
        $row = ['franchise_store' => self::STORE, 'business_date' => $this->oldDay, 'menu_item_name' => 'Crazy Bread', 'item_id' => '103001'];
        DB::connection('archive')->table('summary_items_archive')->insert($row + ['item_quantity' => '1']);

        $this->import(SummaryItemsProcessor::class, [$row + ['item_quantity' => '5']]);

        $this->assertSame(['5'], DB::connection('archive')->table('summary_items_archive')->pluck('item_quantity')->map(fn ($v) => (string) $v)->all());
        $this->assertSame(0, DB::connection('operational')->table('summary_items_hot')->count());
    }

    public function test_waste_keeps_every_chunk_and_the_other_stores(): void
    {
        foreach ([[$this->oldDay, 'archive', 'waste_archive'], [$this->recentDay, 'operational', 'waste_hot']] as [$day, $connection, $table]) {
            $this->line($connection, $table, '03795-00009', $day);
            $this->line($connection, $table, self::STORE, $day);

            $rows = [];
            for ($i = 1; $i <= 1100; $i++) {
                $rows[] = ['franchise_store' => self::STORE, 'business_date' => $day, 'cv_item_id' => (string) $i, 'quantity' => '1'];
            }
            $this->import(WasteProcessor::class, $rows);

            $waste = DB::connection($connection)->table($table);
            $this->assertSame(1100, (clone $waste)->where('franchise_store', self::STORE)->count());
            $this->assertSame(1, (clone $waste)->where('franchise_store', '03795-00009')->count());
        }
    }

    private function line(string $connection, string $table, string $store, string $day, ?string $order = null): void
    {
        DB::connection($connection)->table($table)->insert(
            ['franchise_store' => $store, 'business_date' => $day] + ($order === null ? [] : ['order_id' => $order])
        );
    }

    private function orderLines(string $day, int $count): array
    {
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            $rows[] = ['franchise_store' => self::STORE, 'business_date' => $day, 'order_id' => (string) (1000 + $i), 'item_id' => '101001', 'net_amount' => '6.79', 'quantity' => '1'];
        }

        return $rows;
    }

    /** Writes the rows to a CSV and runs the manual import job on it. */
    private function import(string $processor, array $rows): void
    {
        $path = tempnam(sys_get_temp_dir(), 'import');
        $file = fopen($path, 'w');
        fputcsv($file, array_keys($rows[0]));
        foreach ($rows as $row) {
            fputcsv($file, $row);
        }
        fclose($file);

        (new ProcessCsvImportJob('test', $path, 'test.csv', $processor, 1))->handle();
    }
}
