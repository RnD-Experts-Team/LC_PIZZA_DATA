<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\StoreSupplierSchedule;
use App\Models\PerfectDay\TaskInstance;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\TestCase;
use Tests\Concerns\SetsUpPerfectDayCommands;

/**
 * `supplier_cutoff`: the check before an order cutoff, offset by days, recalculated when the schedule changes.
 * Chicago is UTC-6 in December; 2026-12-07 is a Monday and 2026-12-10 a Thursday.
 */
class GenerateSupplierCutoffTasksTest extends TestCase
{
    use SetsUpPerfectDayCommands;

    private const THREE_DAYS = -4320;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPerfectDayCommands();
        $this->store();
    }

    private function generate(): void
    {
        $this->artisan('tasks:generate')->assertSuccessful();
    }

    private function schedule(string $supplier, int $weekday, string $time = '14:00:00', array $extra = [], string $store = '03795-00001'): StoreSupplierSchedule
    {
        return StoreSupplierSchedule::query()->create($extra + [
            'store_id' => $store, 'supplier' => $supplier, 'cutoff_weekday' => $weekday, 'cutoff_time' => $time,
        ]);
    }

    private function statuses(): array
    {
        return $this->instances()->pluck('status', 'occurrence_key')->all();
    }

    public function test_the_task_is_made_three_days_before_the_next_cutoff_in_store_time(): void
    {
        $template = $this->template();
        $this->trigger($template, 'supplier_cutoff', ['supplier' => 'blueline', 'offset_minutes' => self::THREE_DAYS, 'late_after_minutes' => 120]);
        $this->schedule('blueline', 4); // Thursday 14:00 Chicago = 20:00 UTC

        // Saturday: the check is due on Monday, not today or tomorrow.
        Carbon::setTestNow('2026-12-05 15:00:00');
        $this->generate();
        $this->assertCount(0, $this->instances());

        // Sunday: Monday is tomorrow.
        Carbon::setTestNow('2026-12-06 15:00:00');
        $this->generate();

        $rows = $this->instances();
        $this->assertCount(1, $rows);
        $this->assertSame('cutoff:blueline:2026-12-10', $rows[0]->occurrence_key);
        $this->assertSame('supplier', $rows[0]->source_type);
        $this->assertSame('2026-12-10', $rows[0]->source_ref);
        $this->assertSame('Blue Line', $rows[0]->subject_name);
        $this->assertSame('2026-12-07', $rows[0]->business_date->toDateString());
        $this->assertSame($this->at('2026-12-07 20:00'), $rows[0]->due_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-07 22:00'), $rows[0]->late_at->toDateTimeString());

        // Monday, Tuesday: the same cutoff, the same instance.
        foreach (['2026-12-07 15:00:00', '2026-12-08 15:00:00'] as $now) {
            Carbon::setTestNow($now);
            $this->generate();
        }
        $this->assertCount(1, $this->instances());
    }

    public function test_the_next_cutoff_counts_from_the_start_of_today_even_when_its_time_has_passed(): void
    {
        $this->trigger($this->template(), 'supplier_cutoff', ['supplier' => 'blueline', 'offset_minutes' => 0]);
        $this->schedule('blueline', 1); // Monday 14:00 Chicago

        Carbon::setTestNow('2026-12-07 21:00:00'); // Monday 15:00 local
        $this->generate();

        $this->assertSame(['cutoff:blueline:2026-12-07'], $this->instances()->pluck('occurrence_key')->all());
    }

    public function test_the_cutoff_time_is_in_the_store_zone(): void
    {
        $this->store('03795-00002', 'Asia/Damascus');
        $this->trigger($this->template(), 'supplier_cutoff', ['supplier' => 'blueline', 'offset_minutes' => 0], '03795-00002');
        $this->schedule('blueline', 4, '09:00:00', [], '03795-00002'); // Thursday 09:00 Damascus (UTC+3)

        Carbon::setTestNow('2026-12-10 03:00:00');
        $this->generate();

        $this->assertSame($this->at('2026-12-10 06:00'), $this->instances()->first()->due_at->toDateTimeString());
    }

    public function test_pepsi_covers_pepsico_or_gj_and_blueline_only_its_own(): void
    {
        $this->store('03795-00002');
        $pepsi = $this->template();
        $blue = $this->template();
        foreach (['03795-00001', '03795-00002'] as $store) {
            $this->trigger($pepsi, 'supplier_cutoff', ['supplier' => 'pepsi', 'offset_minutes' => 0], $store);
            $this->trigger($blue, 'supplier_cutoff', ['supplier' => 'blueline', 'offset_minutes' => 0], $store);
        }
        $this->schedule('gj', 1);
        $this->schedule('blueline', 1);
        $this->schedule('pepsico', 1, '14:00:00', [], '03795-00002');

        Carbon::setTestNow('2026-12-07 15:00:00');
        $this->generate();

        $rows = $this->instances();
        $this->assertCount(3, $rows);
        $summary = $rows->map(fn ($i) => "{$i->store_id} {$i->occurrence_key} {$i->subject_name}")->sort()->values()->all();
        $this->assertSame([
            '03795-00001 cutoff:blueline:2026-12-07 Blue Line',
            '03795-00001 cutoff:pepsi:2026-12-07 G&J',
            '03795-00002 cutoff:pepsi:2026-12-07 PepsiCo',
        ], array_values(array_unique($summary)));
        // Store 2 has no Blue Line schedule: no blueline task there.
        $this->assertCount(0, $rows->where('store_id', '03795-00002')->where('template_id', $blue->id));
        $this->assertCount(1, $rows->where('store_id', '03795-00002')->where('template_id', $pepsi->id));
    }

    public function test_a_one_off_date_wins_while_it_is_today_or_later_and_a_past_one_is_ignored(): void
    {
        $this->trigger($this->template(), 'supplier_cutoff', ['supplier' => 'blueline', 'offset_minutes' => 0]);
        $row = $this->schedule('blueline', 4, '14:00:00', ['next_cutoff_on' => '2026-12-09']);

        Carbon::setTestNow('2026-12-09 15:00:00'); // Wednesday: the date is today
        $this->generate();
        $this->assertSame(['cutoff:blueline:2026-12-09'], $this->instances()->pluck('occurrence_key')->all());

        // Thursday: the date has passed, the weekday rules again (Thursday today).
        Carbon::setTestNow('2026-12-10 15:00:00');
        $this->generate();
        $this->assertSame(['cutoff:blueline:2026-12-09', 'cutoff:blueline:2026-12-10'], $this->instances()->pluck('occurrence_key')->all());
    }

    public function test_revising_the_cutoff_cancels_the_old_check_and_makes_the_new_one(): void
    {
        $template = $this->template();
        $this->trigger($template, 'supplier_cutoff', ['supplier' => 'blueline', 'offset_minutes' => self::THREE_DAYS]);
        $row = $this->schedule('blueline', 4);

        Carbon::setTestNow('2026-12-07 15:00:00');
        $this->generate();
        $this->assertSame(['cutoff:blueline:2026-12-10' => 'open'], $this->statuses());

        // The cutoff moves to Friday the 11th: due Tuesday the 8th, which is tomorrow.
        $row->update(['next_cutoff_on' => '2026-12-11']);
        $this->generate();

        $this->assertSame(['cutoff:blueline:2026-12-10' => 'cancelled', 'cutoff:blueline:2026-12-11' => 'open'], $this->statuses());
        $old = TaskInstance::query()->where('occurrence_key', 'cutoff:blueline:2026-12-10')->first();
        $this->assertNotNull($old->cancelled_at);
        $this->assertNull($old->cancelled_by_user_id);
        $new = TaskInstance::query()->where('occurrence_key', 'cutoff:blueline:2026-12-11')->first();
        $this->assertSame('2026-12-08', $new->business_date->toDateString());
        $this->assertSame($this->at('2026-12-08 20:00'), $new->due_at->toDateTimeString());

        // Put it back: the old one comes back, the new one goes.
        $row->update(['next_cutoff_on' => null]);
        $this->generate();
        $this->assertSame(['cutoff:blueline:2026-12-10' => 'open', 'cutoff:blueline:2026-12-11' => 'cancelled'], $this->statuses());
    }

    public function test_a_done_check_is_not_cancelled_and_neither_is_a_past_cutoff(): void
    {
        $template = $this->template();
        $this->trigger($template, 'supplier_cutoff', ['supplier' => 'blueline', 'offset_minutes' => self::THREE_DAYS]);
        $row = $this->schedule('blueline', 4);

        Carbon::setTestNow('2026-12-07 15:00:00');
        $this->generate();
        $first = TaskInstance::query()->first();
        $first->update(['status' => 'done']);

        $row->update(['next_cutoff_on' => '2026-12-11']);
        $this->generate();
        $this->assertSame('done', $first->fresh()->status);

        // The cutoff has passed (Friday 11th), the next one is a week later: the old open check is not touched.
        $stale = TaskInstance::factory()->create([
            'template_id' => $template->id, 'store_id' => '03795-00001', 'source_type' => 'supplier',
            'source_ref' => '2026-12-03', 'occurrence_key' => 'cutoff:blueline:2026-12-03', 'due_at' => '2026-12-14 10:00:00',
        ]);
        $row->update(['next_cutoff_on' => null]);
        Carbon::setTestNow('2026-12-14 15:00:00');
        $this->generate();
        $this->assertSame('open', $stale->fresh()->status);
    }

    public function test_deleting_the_schedule_cancels_the_open_check_ahead(): void
    {
        $this->trigger($this->template(), 'supplier_cutoff', ['supplier' => 'blueline', 'offset_minutes' => self::THREE_DAYS]);
        $row = $this->schedule('blueline', 4);

        Carbon::setTestNow('2026-12-07 15:00:00');
        $this->generate();
        $row->delete();
        $this->generate();

        $this->assertSame(['cutoff:blueline:2026-12-10' => 'cancelled'], $this->statuses());
    }
}
