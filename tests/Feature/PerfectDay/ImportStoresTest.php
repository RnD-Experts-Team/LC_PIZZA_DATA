<?php

namespace Tests\Feature\PerfectDay;

use App\Models\Store;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\MigratesPerfectDay;

/** stores:import fills the stores replica from a CSV export of the pizza_auth stores table. */
class ImportStoresTest extends TestCase
{
    use MigratesPerfectDay;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migratePerfectDay();
    }

    /** @param array<int, array<int, mixed>> $rows */
    private function csv(array $rows, array $header = ['id', 'store_id', 'name', 'metadata', 'is_active']): string
    {
        $path = tempnam(sys_get_temp_dir(), 'stores');
        $handle = fopen($path, 'wb');
        fputcsv($handle, $header);
        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }
        fclose($handle);

        return $path;
    }

    private function import(string $path): void
    {
        $this->assertSame(0, Artisan::call('stores:import', ['csv' => $path]));
        $this->assertSame('', Artisan::output());
    }

    public function test_it_upserts_stores_parsing_the_metadata_like_the_event_handlers(): void
    {
        $path = $this->csv([
            [7, '03795-00012', 'Downtown', json_encode(['phone' => '+1', 'timezone' => 'America/Chicago', 'open_utc' => '14:00', 'close_utc' => '04:30']), 1],
            [8, '03795-00013', 'Uptown', '', 0],
            [9, '03795-00014', 'Odd', json_encode(['timezone' => 'Mars/Olympus', 'open_utc' => '25:00']), 'true'],
        ]);

        $this->import($path);

        $this->assertSame(3, Store::query()->count());

        $a = Store::query()->findOrFail(7);
        $this->assertSame('03795-00012', $a->store_number);
        $this->assertSame('Downtown', $a->name);
        $this->assertSame('America/Chicago', $a->timezone);
        $this->assertSame('14:00:00', $a->open_utc);
        $this->assertSame('04:30:00', $a->close_utc);
        $this->assertTrue($a->is_active);

        $b = Store::query()->findOrFail(8);
        $this->assertNull($b->timezone, 'no time zone stays visibly missing');
        $this->assertNull($b->open_utc);
        $this->assertFalse($b->is_active);

        $c = Store::query()->findOrFail(9);
        $this->assertNull($c->timezone, 'no time zone stays visibly missing');
        $this->assertNull($c->open_utc);
        $this->assertTrue($c->is_active);
    }

    public function test_it_is_idempotent_and_refreshes_existing_rows(): void
    {
        $row = [7, '03795-00012', 'Downtown', json_encode(['open_utc' => '14:00']), 1];

        $this->import($this->csv([$row]));
        $this->import($this->csv([$row]));
        $this->assertSame(1, Store::query()->count());

        $this->import($this->csv([[7, '03795-00012', 'Renamed', json_encode(['open_utc' => '15:00', 'timezone' => 'America/Denver']), 0]]));

        $store = Store::query()->findOrFail(7);
        $this->assertSame('Renamed', $store->name);
        $this->assertSame('15:00:00', $store->open_utc);
        $this->assertSame('America/Denver', $store->timezone);
        $this->assertFalse($store->is_active);
        $this->assertSame(1, Store::query()->count());
    }

    public function test_the_column_order_does_not_matter_and_unusable_rows_are_skipped(): void
    {
        $path = $this->csv([
            ['Downtown', 7, '03795-00012', 1],
            ['No number', 8, '', 1],
            ['No id', '', '03795-00099', 1],
        ], ['name', 'ID', 'Store_Id', 'is_active']);

        $this->import($path);

        $this->assertSame(['03795-00012'], Store::query()->pluck('store_number')->all());
        $this->assertNull(Store::query()->first()->timezone, 'no time zone stays visibly missing');
    }

    public function test_a_missing_file_or_a_csv_without_the_key_columns_fails(): void
    {
        $this->expectExceptionMessage('cannot read');
        Artisan::call('stores:import', ['csv' => sys_get_temp_dir().'/no-such-stores.csv']);
    }

    public function test_a_csv_without_the_key_columns_fails(): void
    {
        $this->expectExceptionMessage('no store_id column');
        Artisan::call('stores:import', ['csv' => $this->csv([[1, 'x']], ['id', 'name'])]);
    }
}
