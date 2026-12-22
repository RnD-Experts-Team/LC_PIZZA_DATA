<?php

namespace Tests\Feature\PerfectDay;

use App\Models\InventoryOrder;
use App\Models\PerfectDay\TaskInstance;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\TestCase;
use Tests\Concerns\SetsUpPerfectDayCommands;

/** `order_delivery`: one receiving task per inventory order delivered today or tomorrow. */
class GenerateOrderDeliveryTasksTest extends TestCase
{
    use SetsUpPerfectDayCommands;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPerfectDayCommands();
        $this->artisan('migrate', [
            '--path' => database_path('migrations/2026_06_16_133248_create_inventory_orders_table.php'),
            '--realpath' => true,
            '--force' => true,
        ])->assertExitCode(0);
    }

    private function generate(): void
    {
        $this->artisan('tasks:generate')->assertSuccessful();
    }

    private function order(string $date, string $vendor, string $invoice = 'INV-1', string $store = '03795-00001'): InventoryOrder
    {
        return InventoryOrder::query()->create([
            'delivery_date' => $date, 'invoice_no' => $invoice, 'store_number' => $store, 'vendor_number' => 'V1',
            'vendor_name' => $vendor, 'asn_total' => 10, 'invoice_total' => 10, 'order_status' => 'Ordered',
        ]);
    }

    public function test_one_task_per_order_delivered_today_or_tomorrow_due_at_closing(): void
    {
        // Close 22:00 Chicago = 04:00 UTC the next day.
        $this->store('03795-00001', 'America/Chicago', ['open_utc' => '13:00:00', 'close_utc' => '03:00:00']);
        $template = $this->template();
        $this->trigger($template, 'order_delivery', ['offset_minutes' => -60, 'late_after_minutes' => 30, 'appear_before_minutes' => 120]);

        $today = $this->order('2026-12-03', 'Blue Line Distribution', 'INV-A');
        $tomorrow = $this->order('2026-12-04', 'PepsiCo', 'INV-B');
        $this->order('2026-12-02', 'Old', 'INV-C');
        $this->order('2026-12-05', 'Later', 'INV-D');
        $this->order('2026-12-03', 'Elsewhere', 'INV-E', '03795-00002');

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();
        $this->generate();

        $rows = $this->instances();
        $this->assertCount(2, $rows);
        $this->assertSame(["order:{$today->id}", "order:{$tomorrow->id}"], $rows->pluck('occurrence_key')->all());
        $this->assertSame(['order', 'order'], $rows->pluck('source_type')->all());
        $this->assertSame(['INV-A', 'INV-B'], $rows->pluck('source_ref')->all());
        $this->assertSame(['Blue Line Distribution', 'PepsiCo'], $rows->pluck('subject_name')->all());
        $this->assertSame(['2026-12-03', '2026-12-04'], $rows->map(fn ($i) => $i->business_date->toDateString())->all());

        // Close 04:00 UTC the next day, an hour earlier; late 30 minutes after; appears two hours before the due time.
        $this->assertSame($this->at('2026-12-04 03:00'), $rows[0]->due_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-04 03:30'), $rows[0]->late_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-04 01:00'), $rows[0]->appears_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-05 03:00'), $rows[1]->due_at->toDateTimeString());
    }

    public function test_a_store_without_a_close_time_is_due_at_23_59_local(): void
    {
        $this->store('03795-00001', 'America/Chicago');
        $template = $this->template();
        $this->trigger($template, 'order_delivery');
        $this->order('2026-12-03', 'Blue Line');

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();

        $this->assertSame($this->at('2026-12-04 05:59'), $this->instances()->first()->due_at->toDateTimeString());
    }

    public function test_the_supplier_filter_keeps_vendors_whose_name_contains_it_ignoring_case(): void
    {
        $this->store('03795-00001', 'America/Chicago');
        $blue = $this->template();
        $all = $this->template();
        $this->trigger($blue, 'order_delivery', ['supplier' => 'blue line']);
        $this->trigger($all, 'order_delivery');
        $a = $this->order('2026-12-03', 'BLUE LINE FOODS', 'INV-A');
        $this->order('2026-12-03', 'PepsiCo', 'INV-B');

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();

        $this->assertSame(["order:{$a->id}"], $this->instances()->where('template_id', $blue->id)->pluck('occurrence_key')->all());
        $this->assertCount(2, $this->instances()->where('template_id', $all->id));
    }

    public function test_the_due_time_follows_the_store_hours_and_a_done_task_does_not_move(): void
    {
        $store = $this->store('03795-00001', 'America/Chicago', ['open_utc' => '13:00:00', 'close_utc' => '03:00:00']);
        $template = $this->template();
        $this->trigger($template, 'order_delivery');
        $this->order('2026-12-03', 'Blue Line');
        $this->order('2026-12-04', 'Blue Line', 'INV-2');

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();

        $rows = $this->instances();
        $rows[1]->update(['status' => 'done']);
        $store->update(['close_utc' => '04:00:00']);
        $this->generate();

        $rows = $this->instances();
        $this->assertSame($this->at('2026-12-04 05:00'), $rows[0]->due_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-05 04:00'), $rows[1]->due_at->toDateTimeString());
        $this->assertCount(2, $rows);
    }

    public function test_busy_day_skip_applies_to_the_delivery_date(): void
    {
        $this->store('03795-00001', 'America/Chicago');
        $template = $this->template();
        $this->trigger($template, 'order_delivery', ['busy_days' => 'skip']);
        $this->order('2026-12-03', 'Blue Line', 'INV-A');
        $b = $this->order('2026-12-04', 'Blue Line', 'INV-B');
        \App\Models\PerfectDay\BusyDay::query()->create(['store_id' => null, 'date' => '2026-12-03', 'label' => 'x']);

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();

        $this->assertSame(["order:{$b->id}"], TaskInstance::query()->pluck('occurrence_key')->all());
    }
}
