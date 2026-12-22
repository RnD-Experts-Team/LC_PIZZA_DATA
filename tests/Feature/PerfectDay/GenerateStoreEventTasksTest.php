<?php

namespace Tests\Feature\PerfectDay;

use App\Models\Employee;
use App\Models\PerfectDay\TaskInstance;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SetsUpPerfectDayCommands;

/** Store open / close, birthdays and POS-ready instances. */
class GenerateStoreEventTasksTest extends TestCase
{
    use SetsUpPerfectDayCommands;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPerfectDayCommands();
    }

    private function generate(): void
    {
        $this->artisan('tasks:generate')->assertSuccessful();
    }

    private function dues(int $templateId): array
    {
        return $this->instances()->where('template_id', $templateId)
            ->map(fn (TaskInstance $i) => $i->business_date->toDateString().' '.$i->due_at->format('Y-m-d H:i'))->values()->all();
    }

    public function test_store_open_and_close_follow_the_stores_utc_hours_and_close_crosses_midnight(): void
    {
        // Stored 13:00 UTC = 08:00 Chicago on the day the hours were written (summer); in December that is 14:00 UTC.
        $this->store('03795-00001', 'America/Chicago', ['open_utc' => '13:00:00', 'close_utc' => '03:30:00']);
        $open = $this->template();
        $close = $this->template();
        $this->trigger($open, 'store_open', ['offset_minutes' => -30, 'appear_before_minutes' => 15, 'late_after_minutes' => 10]);
        $this->trigger($close, 'store_close');

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();

        $this->assertSame(['2026-12-03 2026-12-03 13:30', '2026-12-04 2026-12-04 13:30'], $this->dues($open->id));
        $this->assertSame(['2026-12-03 2026-12-04 04:30', '2026-12-04 2026-12-05 04:30'], $this->dues($close->id));

        $first = $this->instances()->where('template_id', $open->id)->first();
        $this->assertSame($this->at('2026-12-03 13:15'), $first->appears_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-03 13:40'), $first->late_at->toDateTimeString());
        $this->assertSame('store_open', $first->source_type);
    }

    public function test_close_at_or_before_open_is_the_next_day_and_a_later_close_is_the_same_day(): void
    {
        $this->store('03795-00001', 'America/Chicago', ['open_utc' => '13:00:00', 'close_utc' => '13:00:00']);
        $this->store('03795-00002', 'America/Chicago', ['open_utc' => '11:00:00', 'close_utc' => '19:00:00']);
        $close = $this->template();
        $this->trigger($close, 'store_close', [], '03795-00001');
        $this->trigger($close, 'store_close', [], '03795-00002');

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();

        $by = fn (string $store) => $this->instances()->where('store_id', $store)->first()->due_at->toDateTimeString();
        $this->assertSame($this->at('2026-12-04 14:00'), $by('03795-00001'));
        $this->assertSame($this->at('2026-12-03 20:00'), $by('03795-00002'));
    }

    public function test_hours_resolve_to_the_stores_local_day_when_utc_is_on_another_date(): void
    {
        // Damascus: 08:00 local is 05:00 UTC (or 06:00 on older rules); the local day starts the evening before in UTC.
        $this->store('03795-00001', 'Asia/Damascus', ['open_utc' => '05:00:00', 'close_utc' => '19:00:00']);
        $open = $this->template();
        $this->trigger($open, 'store_open');

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();

        $this->assertSame(['2026-12-03 2026-12-03 05:00', '2026-12-04 2026-12-04 05:00'], $this->dues($open->id));
    }

    public function test_a_store_without_the_hours_gets_nothing(): void
    {
        $this->store('03795-00001', 'America/Chicago', ['open_utc' => null, 'close_utc' => '03:30:00']);
        $this->trigger($this->template(), 'store_open');

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();

        $this->assertCount(0, $this->instances());
    }

    public function test_birthdays_are_for_active_employees_of_the_store_born_on_the_local_date(): void
    {
        $this->store();
        $template = $this->template();
        $this->trigger($template, 'birthday', ['due_time' => null]);

        $employees = [
            [1, 'Sam', 'Rivera', '03795-00001', true, '1995-12-03'],   // today
            [2, 'Ann', 'Lee', '03795-00001', true, '1990-12-04'],      // tomorrow
            [3, 'Old', 'Hand', '03795-00001', false, '1990-12-03'],    // inactive
            [4, 'Far', 'Away', '03795-00002', true, '1990-12-03'],     // another store
            [5, 'Not', 'Today', '03795-00001', true, '1990-12-05'],
            [6, 'No', 'Date', '03795-00001', true, null],
        ];
        foreach ($employees as [$id, $first, $last, $store, $active, $birth]) {
            Employee::query()->create([
                'id' => $id, 'first_name' => $first, 'last_name' => $last, 'store_id' => $store,
                'active' => $active, 'birth_date' => $birth,
            ]);
        }

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();

        $rows = $this->instances();
        $this->assertCount(2, $rows);
        $this->assertSame(['bday:1:2026', 'bday:2:2026'], $rows->pluck('occurrence_key')->all());
        $this->assertSame(['Sam Rivera', 'Ann Lee'], $rows->pluck('subject_name')->all());
        $this->assertSame([1, 2], $rows->pluck('subject_employee_id')->all());
        $this->assertSame(['2026-12-03', '2026-12-04'], $rows->map(fn ($i) => $i->business_date->toDateString())->all());
        // No due time: 23:59 Chicago.
        $this->assertSame($this->at('2026-12-04 05:59'), $rows[0]->due_at->toDateTimeString());

        $this->generate();
        $this->assertCount(2, $this->instances());
    }

    private function summary(string $store, string $date): void
    {
        DB::connection('aggregation')->table('daily_store_summary')->insert([
            'franchise_store' => $store, 'business_date' => $date, 'cash_sales' => 100, 'over_short' => -2,
        ]);
    }

    public function test_pos_ready_appears_once_yesterdays_summary_row_exists(): void
    {
        $this->store();
        $template = $this->template();
        $this->trigger($template, 'pos_ready', ['offset_minutes' => 10, 'appear_before_minutes' => 5, 'late_after_minutes' => 60]);

        // Another store's row, and the day before yesterday, do not count.
        $this->summary('03795-00002', '2026-12-02');
        $this->summary('03795-00001', '2026-12-01');

        Carbon::setTestNow('2026-12-03 15:00:30');
        $this->generate();
        $this->assertCount(0, $this->instances());

        $this->summary('03795-00001', '2026-12-02');
        $this->generate();

        $rows = $this->instances();
        $this->assertCount(1, $rows);
        $this->assertSame('pos', $rows[0]->source_type);
        $this->assertSame('pos:2026-12-02', $rows[0]->occurrence_key);
        $this->assertSame('2026-12-03', $rows[0]->business_date->toDateString());
        // Event = the minute the row is first seen; due = event + offset.
        $this->assertSame($this->at('2026-12-03 15:10'), $rows[0]->due_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-03 15:05'), $rows[0]->appears_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-03 16:10'), $rows[0]->late_at->toDateTimeString());

        // Later runs, even minutes on, do not make another.
        Carbon::setTestNow('2026-12-03 15:20:00');
        $this->generate();
        $this->assertCount(1, $this->instances());
    }

    public function test_open_and_close_keys_have_no_time_and_changed_store_hours_move_the_open_instances(): void
    {
        $store = $this->store('03795-00001', 'America/Chicago', ['open_utc' => '13:00:00', 'close_utc' => '03:30:00']);
        $open = $this->template();
        $close = $this->template();
        $this->trigger($open, 'store_open');
        $this->trigger($close, 'store_close', ['offset_minutes' => 15]);

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();

        $this->assertSame(
            ['close:2026-12-03', 'close:2026-12-04', 'open:2026-12-03', 'open:2026-12-04'],
            $this->instances()->pluck('occurrence_key')->sort()->values()->all(),
        );

        $store->update(['open_utc' => '14:00:00', 'close_utc' => '04:00:00']);
        $this->generate();

        $this->assertCount(4, $this->instances());
        $this->assertSame(['2026-12-03 2026-12-03 15:00', '2026-12-04 2026-12-04 15:00'], $this->dues($open->id));
        $this->assertSame(['2026-12-03 2026-12-04 05:15', '2026-12-04 2026-12-05 05:15'], $this->dues($close->id));

        // A done one stays as it was when the hours change again.
        $this->instances()->where('template_id', $open->id)->first()->update(['status' => 'done']);
        $store->update(['open_utc' => '15:00:00']);
        $this->generate();
        $this->assertSame(['2026-12-03 2026-12-03 15:00', '2026-12-04 2026-12-04 16:00'], $this->dues($open->id));
    }

    public function test_the_pos_ready_instance_keeps_the_minute_it_was_first_seen(): void
    {
        $this->store();
        $template = $this->template();
        $this->trigger($template, 'pos_ready');
        DB::connection('aggregation')->table('daily_store_summary')->insert([
            'franchise_store' => '03795-00001', 'business_date' => '2026-12-02', 'cash_sales' => 10, 'over_short' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();
        $due = $this->instances()->first()->due_at->toDateTimeString();

        Carbon::setTestNow('2026-12-03 15:07:00');
        $this->generate();

        $this->assertCount(1, $this->instances());
        $this->assertSame($due, $this->instances()->first()->due_at->toDateTimeString());
    }

    public function test_the_store_opens_at_the_same_local_time_in_winter_and_in_summer(): void
    {
        // 14:00 UTC as written on 2026-10-29 (summer time) = 10:00 New York.
        $store = $this->store('03795-00001', 'America/New_York', ['open_utc' => '14:00:00', 'close_utc' => '03:00:00']);

        foreach (['2026-12-15' => ['15:00', '04:00'], '2027-07-15' => ['14:00', '03:00']] as $date => [$open, $close]) {
            [$o, $c] = $store->hoursOn(Carbon::parse($date, 'America/New_York')->startOfDay());
            $this->assertSame("{$date} {$open}", $o->format('Y-m-d H:i'), "open on {$date}");
            $this->assertSame('10:00', $o->copy()->setTimezone('America/New_York')->format('H:i'));
            $this->assertSame('23:00', $c->copy()->setTimezone('America/New_York')->format('H:i'));
            $this->assertSame(Carbon::parse($date)->addDay()->format('Y-m-d')." {$close}", $c->format('Y-m-d H:i'), "close on {$date}");
        }

        // A store without a time zone is treated as New York, visibly.
        $none = $this->store('03795-00002', 'America/New_York', ['timezone' => null]);
        $this->assertSame(['America/New_York', false], [$none->zone(), $none->hasZone()]);
    }
}
