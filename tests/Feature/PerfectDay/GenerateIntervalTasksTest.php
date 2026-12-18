<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\BusyDay;
use App\Models\PerfectDay\TaskInstance;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\TestCase;
use Tests\Concerns\SetsUpPerfectDayCommands;

/** `interval`: a recurring check from open + repeat to close, slots made as they come within the hour. */
class GenerateIntervalTasksTest extends TestCase
{
    use SetsUpPerfectDayCommands;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPerfectDayCommands();
        // Open 08:00 Chicago (14:00 UTC), close 22:00 Chicago (04:00 UTC the next day).
        $this->store('03795-00001', 'America/Chicago', ['open_utc' => '13:00:00', 'close_utc' => '03:00:00']);
    }

    private function generate(): void
    {
        $this->artisan('tasks:generate')->assertSuccessful();
    }

    private function keys(int $templateId): array
    {
        return $this->instances()->where('template_id', $templateId)->pluck('occurrence_key')->values()->all();
    }

    /** @return array<int, string> the keys of one store-local day */
    private function dayKeys(int $templateId, string $date): array
    {
        return array_values(array_filter($this->keys($templateId), fn ($key) => str_starts_with($key, "int:{$date}:")));
    }

    public function test_every_slot_of_today_and_tomorrow_exists_from_the_start(): void
    {
        $template = $this->template();
        $this->trigger($template, 'interval', ['repeat_minutes' => 60, 'late_after_minutes' => 15, 'appear_before_minutes' => 5]);

        // 07:30 Chicago, before the store opens: the whole day is there already (open 14:00 UTC, close 04:00 UTC).
        Carbon::setTestNow('2026-12-03 13:30:00');
        $this->generate();

        $hours = ['0900', '1000', '1100', '1200', '1300', '1400', '1500', '1600', '1700', '1800', '1900', '2000', '2100', '2200'];
        $this->assertSame(array_map(fn ($h) => "int:2026-12-03:{$h}", $hours), $this->dayKeys($template->id, '2026-12-03'));
        $this->assertSame(array_map(fn ($h) => "int:2026-12-04:{$h}", $hours), $this->dayKeys($template->id, '2026-12-04'));

        $first = $this->instances()->first();
        $this->assertSame('interval', $first->source_type);
        $this->assertSame('2026-12-03', $first->business_date->toDateString());
        $this->assertSame($this->at('2026-12-03 15:00'), $first->due_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-03 15:15'), $first->late_at->toDateTimeString());
        // The store list shows a slot from here on (all of them with include_upcoming).
        $this->assertSame($this->at('2026-12-03 14:55'), $first->appears_at->toDateTimeString());

        // Running again makes nothing twice.
        $count = $this->instances()->count();
        Carbon::setTestNow('2026-12-03 16:30:00');
        $this->generate();
        $this->assertCount($count, $this->instances());
    }

    public function test_the_offset_moves_the_due_time(): void
    {
        $template = $this->template();
        $this->trigger($template, 'interval', ['repeat_minutes' => 60, 'offset_minutes' => 30]);

        Carbon::setTestNow('2026-12-03 14:45:00');
        $this->generate();

        $first = $this->instances()->first();
        $this->assertSame('int:2026-12-03:0900', $first->occurrence_key);
        $this->assertSame($this->at('2026-12-03 15:30'), $first->due_at->toDateTimeString());
    }

    public function test_the_last_slot_is_the_close_itself_and_none_comes_after_it(): void
    {
        $template = $this->template();
        $this->trigger($template, 'interval', ['repeat_minutes' => 120]);

        // 21:30 Chicago: today's slots 16:00 .. 04:00 UTC are all due within the hour.
        Carbon::setTestNow('2026-12-04 03:30:00');
        $this->generate();

        $keys = $this->dayKeys($template->id, '2026-12-03');
        $this->assertSame(
            ['int:2026-12-03:1000', 'int:2026-12-03:1200', 'int:2026-12-03:1400', 'int:2026-12-03:1600', 'int:2026-12-03:1800', 'int:2026-12-03:2000', 'int:2026-12-03:2200'],
            $keys,
        );
        $this->assertSame($this->at('2026-12-04 04:00'), TaskInstance::query()->where('occurrence_key', 'int:2026-12-03:2200')->value('due_at')->toDateTimeString());
    }

    public function test_a_step_under_five_minutes_or_none_makes_nothing(): void
    {
        $this->trigger($this->template(), 'interval', ['repeat_minutes' => 4]);
        $this->trigger($this->template(), 'interval', ['repeat_minutes' => null]);

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();

        $this->assertCount(0, $this->instances());
    }

    public function test_a_store_without_both_hours_gets_nothing(): void
    {
        $this->store('03795-00002', 'America/Chicago', ['open_utc' => '13:00:00', 'close_utc' => null]);
        $this->store('03795-00003', 'America/Chicago', ['open_utc' => null, 'close_utc' => '03:00:00']);
        $template = $this->template();
        $this->trigger($template, 'interval', ['repeat_minutes' => 60], '03795-00002');
        $this->trigger($template, 'interval', ['repeat_minutes' => 60], '03795-00003');

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();

        $this->assertCount(0, $this->instances());
    }

    public function test_busy_days_and_the_trigger_window_apply(): void
    {
        $skip = $this->template();
        $only = $this->template();
        $ended = $this->template();
        $this->trigger($skip, 'interval', ['repeat_minutes' => 60, 'busy_days' => 'skip']);
        $this->trigger($only, 'interval', ['repeat_minutes' => 60, 'busy_days' => 'only']);
        $this->trigger($ended, 'interval', ['repeat_minutes' => 60, 'ends_at' => '2026-12-02']);
        BusyDay::query()->create(['store_id' => '03795-00001', 'date' => '2026-12-03', 'label' => 'today']);

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();

        // Skip: nothing today (busy), tomorrow's 14 slots as usual.
        $this->assertSame([], $this->dayKeys($skip->id, '2026-12-03'));
        $this->assertCount(14, $this->dayKeys($skip->id, '2026-12-04'));
        // Only today is a busy day: today's 14 slots, none tomorrow.
        $this->assertCount(14, $this->keys($only->id));
        $this->assertSame([], $this->dayKeys($only->id, '2026-12-04'));
        $this->assertSame([], $this->keys($ended->id));
    }

    public function test_slots_are_independent_a_missed_one_stays_missed_and_a_done_one_stays_done(): void
    {
        $template = $this->template();
        $this->trigger($template, 'interval', ['repeat_minutes' => 60]);

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();

        $nine = TaskInstance::query()->where('occurrence_key', 'int:2026-12-03:0900')->firstOrFail();
        $ten = TaskInstance::query()->where('occurrence_key', 'int:2026-12-03:1000')->firstOrFail();
        $ten->update(['status' => 'done', 'completed_at' => '2026-12-03 16:05:00']);

        // A day and a half later the 09:00 slot was never done: missed. The 10:00 one is done and stays so.
        Carbon::setTestNow('2026-12-04 15:30:00');
        $this->generate();

        $this->assertSame('missed', $nine->fresh()->status);
        $this->assertSame('done', $ten->fresh()->status);
        // The new day's slots are their own instances.
        $this->assertSame('open', TaskInstance::query()->where('occurrence_key', 'int:2026-12-04:0900')->value('status'));
    }

    public function test_an_open_slot_moves_when_the_trigger_offset_changes(): void
    {
        $template = $this->template();
        $trigger = $this->trigger($template, 'interval', ['repeat_minutes' => 60]);

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();

        $trigger->update(['offset_minutes' => 10]);
        $this->generate();

        $this->assertSame($this->at('2026-12-03 15:10'), TaskInstance::query()->where('occurrence_key', 'int:2026-12-03:0900')->first()->due_at->toDateTimeString());
        $this->assertCount(28, $this->instances());
    }
}
