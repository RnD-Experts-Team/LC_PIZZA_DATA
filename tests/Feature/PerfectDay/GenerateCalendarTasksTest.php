<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\BusyDay;
use App\Models\PerfectDay\StoreCashSetting;
use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskTriggerWeekDay;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\TestCase;
use Tests\Concerns\SetsUpPerfectDayCommands;

class GenerateCalendarTasksTest extends TestCase
{
    use SetsUpPerfectDayCommands;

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

    public function test_weekly_tuesday_is_judged_on_the_store_local_date(): void
    {
        $template = $this->template();
        $trigger = $this->trigger($template, 'calendar', [
            'frequency_type' => 'weekly', 'starts_at' => '2026-12-01', 'due_time' => '10:00:00', 'appear_before_minutes' => 0,
        ]);
        TaskTriggerWeekDay::query()->create(['trigger_id' => $trigger->id, 'iso_day' => 2]);

        // 03:00 UTC on Tuesday is still Monday 21:00 in Chicago: today = Mon, tomorrow = Tue.
        Carbon::setTestNow('2026-12-08 03:00:00');
        $this->generate();

        $rows = $this->instances();
        $this->assertCount(1, $rows);
        $this->assertSame('2026-12-08', $rows[0]->business_date->toDateString());
        $this->assertSame('calendar', $rows[0]->source_type);
        $this->assertSame(0, $rows[0]->assignee_key);
        $this->assertNull($rows[0]->assigned_user_id);
        $this->assertSame('open', $rows[0]->status);
        // 10:00 Chicago (UTC-6) on Tuesday; appears at the start of that local day.
        $this->assertSame($this->at('2026-12-08 16:00'), $rows[0]->due_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-08 06:00'), $rows[0]->appears_at->toDateTimeString());
        $this->assertNull($rows[0]->late_at);

        // Wednesday morning UTC is Tuesday evening in Chicago: Tuesday is today now, Wednesday is not a day.
        Carbon::setTestNow('2026-12-09 03:00:00');
        $this->generate();
        $this->assertCount(1, $this->instances());
    }

    public function test_no_due_time_is_23_59_store_local_and_late_follows_the_due_time(): void
    {
        $this->trigger($this->template(), 'calendar', [
            'due_time' => null, 'offset_minutes' => 0, 'late_after_minutes' => 30, 'appear_before_minutes' => 60,
        ]);

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();

        $today = $this->instances()->first();
        $this->assertSame('2026-12-03', $today->business_date->toDateString());
        // 23:59 Chicago = 05:59 UTC next day; appears an hour before the local day starts (06:00 UTC).
        $this->assertSame($this->at('2026-12-04 05:59'), $today->due_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-04 06:29'), $today->late_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-03 05:00'), $today->appears_at->toDateTimeString());
    }

    public function test_a_damascus_deadline_is_due_the_next_morning_in_damascus_time(): void
    {
        $trigger = $this->trigger($this->template(), 'calendar', [
            'frequency_type' => 'weekly', 'starts_at' => '2026-12-01', 'due_time' => '03:00:00',
            'due_day_offset' => 1, 'due_zone' => 'Asia/Damascus', 'offset_minutes' => 0,
        ]);
        TaskTriggerWeekDay::query()->create(['trigger_id' => $trigger->id, 'iso_day' => 5]);

        // Thursday 15:00 UTC: tomorrow is Friday in Chicago.
        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();

        $rows = $this->instances();
        $this->assertCount(1, $rows);
        $this->assertSame('2026-12-04', $rows[0]->business_date->toDateString());
        $this->assertSame(
            Carbon::parse('2026-12-05 03:00:00', 'Asia/Damascus')->utc()->toDateTimeString(),
            $rows[0]->due_at->toDateTimeString(),
        );
        // It appears at the start of the Chicago Friday.
        $this->assertSame($this->at('2026-12-04 06:00'), $rows[0]->appears_at->toDateTimeString());
    }

    public function test_busy_days_only_and_skip(): void
    {
        $only = $this->template();
        $skip = $this->template();
        $this->trigger($only, 'calendar', ['busy_days' => 'only']);
        $this->trigger($skip, 'calendar', ['busy_days' => 'skip']);

        $this->store('03795-00002');
        BusyDay::query()->create(['store_id' => '03795-00002', 'date' => '2026-12-03', 'label' => 'other store']);
        BusyDay::query()->create(['store_id' => '03795-00001', 'date' => '2026-12-04', 'label' => 'ours']);

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();

        $byTemplate = fn ($id) => $this->instances()->where('template_id', $id)->pluck('business_date')
            ->map(fn ($d) => $d->toDateString())->all();

        $this->assertSame(['2026-12-04'], $byTemplate($only->id));
        $this->assertSame(['2026-12-03'], $byTemplate($skip->id));

        // A row with no store is busy for every store.
        BusyDay::query()->create(['store_id' => null, 'date' => '2026-12-03', 'label' => 'everyone']);
        $this->generate();

        $this->assertSame(['2026-12-03', '2026-12-04'], $byTemplate($only->id));
        $this->assertSame([], array_diff($byTemplate($skip->id), ['2026-12-03']), 'skip never fires on a busy day');
    }

    public function test_each_manager_makes_one_instance_per_active_matching_role_at_the_store(): void
    {
        $template = $this->template(['fill_mode' => 'each_manager'], ['Store Manager']);
        $this->trigger($template, 'calendar');

        $roles = [
            [1, 5, '03795-00001', 'Store Manager', true],
            [2, 6, '03795-00001', 'Store Manager', false],
            [3, 7, '03795-00001', 'Shift Lead', true],
            [4, 8, '03795-00002', 'Store Manager', true],
            [5, 9, null, 'Store Manager', true],
        ];
        foreach ($roles as [$id, $user, $store, $role, $active]) {
            \App\Models\UserStoreRole::query()->create([
                'id' => $id, 'user_id' => $user, 'store_id' => $store, 'role_name' => $role, 'active' => $active,
            ]);
        }

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();

        $rows = $this->instances();
        $this->assertCount(2, $rows, 'user 5 on today and tomorrow, nobody else');
        $this->assertSame([5], $rows->pluck('assignee_key')->unique()->all());
        $this->assertSame([5], $rows->pluck('assigned_user_id')->unique()->all());

        // A second manager joining later gets their own instances; the first keeps theirs.
        \App\Models\UserStoreRole::query()->create([
            'id' => 6, 'user_id' => 10, 'store_id' => '03795-00001', 'role_name' => 'Store Manager', 'active' => true,
        ]);
        $this->generate();
        $this->assertCount(4, $this->instances());
    }

    public function test_store_once_and_shift_owner_make_one_store_wide_instance(): void
    {
        $this->trigger($this->template(['fill_mode' => 'store_once']), 'calendar');
        $this->trigger($this->template(['fill_mode' => 'shift_owner']), 'calendar');

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();

        $this->assertCount(4, $this->instances());
        $this->assertSame([0], $this->instances()->pluck('assignee_key')->unique()->all());
    }

    public function test_running_twice_changes_nothing(): void
    {
        $this->trigger($this->template(), 'calendar', ['due_time' => '09:00:00']);
        $this->trigger($this->template(['fill_mode' => 'each_manager'], ['Store Manager']), 'calendar');
        \App\Models\UserStoreRole::query()->create([
            'id' => 1, 'user_id' => 5, 'store_id' => '03795-00001', 'role_name' => 'Store Manager', 'active' => true,
        ]);

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();
        $first = TaskInstance::query()->count();
        $this->generate();

        $this->assertSame(4, $first);
        $this->assertSame($first, TaskInstance::query()->count());
    }

    public function test_inactive_triggers_templates_and_stores_are_ignored(): void
    {
        $this->trigger($this->template(), 'calendar', ['is_active' => false]);
        $this->trigger($this->template(['is_active' => false]), 'calendar');
        $trashed = $this->template();
        $this->trigger($trashed, 'calendar');
        $trashed->delete();
        $this->trigger($this->template(), 'calendar', ['starts_at' => '2027-01-01']);
        $this->store('03795-00009', 'America/Chicago', ['is_active' => false]);
        $this->trigger($this->template(), 'calendar', [], '03795-00009');

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();

        $this->assertCount(0, $this->instances());
    }

    public function test_follow_up_and_report_it_triggers_are_never_generated(): void
    {
        $this->trigger($this->template(), 'follow_up');
        $this->trigger($this->template(), 'report_it');

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();

        $this->assertCount(0, $this->instances());
    }

    public function test_open_instances_more_than_24_hours_overdue_become_missed(): void
    {
        $template = $this->template();
        $stale = TaskInstance::factory()->create(['template_id' => $template->id, 'due_at' => '2026-12-02 14:59:00']);
        $recent = TaskInstance::factory()->create(['template_id' => $template->id, 'due_at' => '2026-12-02 15:01:00']);
        $done = TaskInstance::factory()->done()->create(['template_id' => $template->id, 'due_at' => '2026-11-20 10:00:00']);

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();

        $this->assertSame('missed', $stale->fresh()->status);
        $this->assertSame('open', $recent->fresh()->status);
        $this->assertSame('done', $done->fresh()->status);
    }

    public function test_the_command_prints_nothing(): void
    {
        $this->trigger($this->template(), 'calendar');

        Carbon::setTestNow('2026-12-03 15:00:00');

        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('tasks:generate'));
        $this->assertSame('', \Illuminate\Support\Facades\Artisan::output());
        $this->assertCount(2, $this->instances());
    }

    public function test_the_key_has_no_time_in_it_and_an_edited_trigger_moves_the_open_instance(): void
    {
        $template = $this->template();
        $trigger = $this->trigger($template, 'calendar', ['due_time' => '10:00:00', 'late_after_minutes' => null]);

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();

        $this->assertSame(['cal:2026-12-03', 'cal:2026-12-04'], $this->instances()->pluck('occurrence_key')->all());
        $this->assertSame($this->at('2026-12-03 16:00'), $this->instances()[0]->due_at->toDateTimeString());

        // The trigger is edited: later, with a late limit. The same two instances move; no second ones appear.
        $trigger->update(['due_time' => '11:30:00', 'late_after_minutes' => 30]);
        $this->generate();

        $rows = $this->instances();
        $this->assertCount(2, $rows);
        $this->assertSame($this->at('2026-12-03 17:30'), $rows[0]->due_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-03 18:00'), $rows[0]->late_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-04 17:30'), $rows[1]->due_at->toDateTimeString());

        // An offset change moves it too; a done instance does not move.
        $rows[0]->update(['status' => 'done']);
        $trigger->update(['offset_minutes' => -60]);
        $this->generate();

        $rows = $this->instances();
        $this->assertCount(2, $rows);
        $this->assertSame($this->at('2026-12-03 17:30'), $rows[0]->due_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-04 16:30'), $rows[1]->due_at->toDateTimeString());

        // And a second run changes nothing.
        $updated = $rows[1]->updated_at;
        Carbon::setTestNow('2026-12-03 15:01:00');
        $this->generate();
        $this->assertCount(2, $this->instances());
        $this->assertEquals($updated, $this->instances()[1]->updated_at);
    }

    public function test_each_manager_calendar_instances_all_move_when_the_trigger_is_edited(): void
    {
        $template = $this->template(['fill_mode' => 'each_manager'], ['Store Manager']);
        $trigger = $this->trigger($template, 'calendar', ['due_time' => '09:00:00']);
        foreach ([[1, 5], [2, 6]] as [$id, $user]) {
            \App\Models\UserStoreRole::query()->create([
                'id' => $id, 'user_id' => $user, 'store_id' => '03795-00001', 'role_name' => 'Store Manager', 'active' => true,
            ]);
        }

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->generate();
        $trigger->update(['due_time' => '10:00:00']);
        $this->generate();

        $rows = $this->instances();
        $this->assertCount(4, $rows);
        $this->assertSame([$this->at('2026-12-03 16:00'), $this->at('2026-12-03 16:00'), $this->at('2026-12-04 16:00'), $this->at('2026-12-04 16:00')],
            $rows->map(fn ($i) => $i->due_at->toDateTimeString())->all());
    }

    public function test_a_deposit_day_trigger_fires_on_the_store_deposit_weekday_only(): void
    {
        $this->trigger($this->template(), 'deposit_day', ['due_time' => '17:00:00', 'late_after_minutes' => 120, 'appear_before_minutes' => 0]);

        // No deposit weekday set: nothing.
        Carbon::setTestNow('2026-12-03 15:00:00'); // Thursday in Chicago, tomorrow Friday
        $this->generate();
        $this->assertCount(0, $this->instances());

        StoreCashSetting::query()->create(['store_id' => '03795-00001', 'deposit_weekday' => 5]);
        $this->generate();

        $rows = $this->instances();
        $this->assertCount(1, $rows);
        $this->assertSame('2026-12-04', $rows[0]->business_date->toDateString());
        $this->assertSame('calendar', $rows[0]->source_type);
        // 17:00 Chicago = 23:00 UTC, late two hours later.
        $this->assertSame($this->at('2026-12-04 23:00'), $rows[0]->due_at->toDateTimeString());
        $this->assertSame($this->at('2026-12-05 01:00'), $rows[0]->late_at->toDateTimeString());

        // The next day is not a deposit day.
        Carbon::setTestNow('2026-12-04 15:00:00');
        $this->generate();
        $this->assertCount(1, $this->instances());
    }
}
