<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\StoreCashSetting;
use App\Models\Store;
use Illuminate\Support\Facades\Http;

/** The editor's schedule preview, and the trigger settings refused on save because nobody could do the task on time. */
class ApiTriggerPreviewTest extends ApiTestCase
{
    private const NY = '03795-00031';

    protected function setUp(): void
    {
        parent::setUp();

        // Opens 10:00 and closes 11:00 PM New York, all year (14:00 / 03:00 UTC as written in summer).
        Store::create(['id' => 31, 'store_number' => self::NY, 'name' => 'Hudson', 'timezone' => 'America/New_York', 'open_utc' => '14:00:00', 'close_utc' => '03:00:00', 'is_active' => true]);
    }

    private function preview(array $trigger, string $from, string $store = self::NY, array $extra = [])
    {
        $template = $this->template(['name' => 'Friday check']);

        return $this->sendApi('POST', "task-templates/{$template->id}/triggers/preview", ['store_id' => $store, 'from' => $from, 'trigger' => $trigger] + $extra);
    }

    private function friday(array $overrides = []): array
    {
        return $overrides + [
            'type' => 'calendar', 'frequency_type' => 'weekly', 'week_days' => [5],
            'due_time' => '03:00', 'due_day_offset' => 1, 'due_zone' => 'Asia/Damascus', 'late_after_minutes' => 60,
        ];
    }

    public function test_a_friday_task_due_saturday_3am_damascus_in_winter(): void
    {
        $json = $this->preview($this->friday(), '2026-12-14', extra: ['count' => 2])->assertOk()->json();

        $this->assertSame(['store_id' => self::NY, 'name' => 'Hudson', 'timezone' => 'America/New_York', 'timezone_set' => true, 'opens' => '10:00 AM', 'closes' => '11:00 PM'], $json['store']);
        $this->assertCount(2, $json['occurrences']);

        $first = $json['occurrences'][0];
        $this->assertSame('2026-12-18', $first['business_date']);
        $this->assertSame(['2026-12-18 00:00', '2026-12-18 08:00'], [$first['appears']['store'], $first['appears']['damascus']]);
        // Saturday 03:00 Damascus (UTC+3) = Friday 19:00 New York in winter (UTC-5).
        $this->assertSame(['2026-12-19 03:00', '2026-12-18 19:00', '2026-12-19T00:00:00Z'], [$first['due']['damascus'], $first['due']['store'], $first['due']['utc']]);
        $this->assertSame('2026-12-18 20:00', $first['late']['store']);
        $this->assertSame('2026-12-25', $json['occurrences'][1]['business_date']);

        $this->assertSame(
            'Every Friday at each store. Shows Friday 12:00 AM store time. Due Saturday 3:00 AM Damascus (Friday 7:00 PM New York). Late 1 hour after.',
            $json['sentence'],
        );
        $this->assertSame([], $json['warnings']);
    }

    public function test_the_same_task_in_summer_is_an_hour_later_in_new_york(): void
    {
        $first = $this->preview($this->friday(), '2027-07-12')->assertOk()->json('occurrences.0');

        // Saturday 03:00 Damascus = Friday 20:00 New York in summer (UTC-4).
        $this->assertSame(['2027-07-16', '2027-07-17 03:00', '2027-07-16 20:00'], [$first['business_date'], $first['due']['damascus'], $first['due']['store']]);
    }

    public function test_due_the_same_day_in_damascus_is_born_late_and_says_what_to_change(): void
    {
        $json = $this->preview($this->friday(['due_day_offset' => 0]), '2026-12-14')->assertOk()->json();

        // Friday 03:00 Damascus is Thursday 7 PM New York, before the task even shows on Friday.
        $this->assertSame('2026-12-17 19:00', $json['occurrences'][0]['due']['store']);
        $this->assertSame(['born_late'], array_column($json['warnings'], 'code'));
        $this->assertStringContainsString('"due after" to 1 day', $json['warnings'][0]['message']);
    }

    public function test_a_due_time_in_store_time_is_said_in_store_time_first(): void
    {
        $json = $this->preview(['type' => 'calendar', 'frequency_type' => 'daily', 'due_time' => '12:00', 'late_after_minutes' => 120], '2026-12-14')->assertOk()->json();

        $this->assertSame(['2026-12-14 12:00', '2026-12-14 20:00'], [$json['occurrences'][0]['due']['store'], $json['occurrences'][0]['due']['damascus']]);
        $this->assertSame('Every day at each store. Shows Monday 12:00 AM store time. Due Monday 12:00 PM New York (Monday 8:00 PM Damascus). Late 2 hours after.', $json['sentence']);
    }

    public function test_store_open_keeps_the_local_opening_time_across_the_clock_change(): void
    {
        $winter = $this->preview(['type' => 'store_open', 'offset_minutes' => 90, 'late_after_minutes' => 60], '2027-03-12', extra: ['count' => 3])->assertOk()->json('occurrences');

        // US clocks move forward on 2027-03-14: the store still opens at 10:00 New York, 11:30 is due every day.
        $this->assertSame(['11:30', '11:30', '11:30'], array_map(fn ($o) => substr($o['due']['store'], 11), $winter));
        $this->assertSame(['2027-03-12T16:30:00Z', '2027-03-13T16:30:00Z', '2027-03-14T15:30:00Z'], array_column(array_column($winter, 'due'), 'utc'));
    }

    public function test_warnings_for_missing_store_data(): void
    {
        Store::create(['id' => 32, 'store_number' => '03795-00032', 'name' => 'Bare', 'timezone' => null, 'is_active' => true]);

        $codes = fn ($json) => array_column($json['warnings'], 'code');

        $this->assertSame(['no_timezone', 'no_hours'], $codes($this->preview(['type' => 'interval', 'repeat_minutes' => 30], '2026-12-14', '03795-00032')->assertOk()->json()));
        $this->assertSame(['America/New_York', false], array_values(array_intersect_key($this->preview(['type' => 'birthday'], '2026-12-14', '03795-00032')->json('store'), ['timezone' => 1, 'timezone_set' => 1])));
        $this->assertSame([], $codes($this->preview(['type' => 'calendar', 'frequency_type' => 'monthly', 'month_day' => 31, 'due_time' => '12:00'], '2026-12-14')->json()));
        $this->assertSame(['no_deposit_weekday'], $codes($this->preview(['type' => 'deposit_day', 'due_time' => '17:00'], '2026-12-14')->json()));
        $this->assertSame(['no_supplier_schedule'], $codes($this->preview(['type' => 'supplier_cutoff', 'supplier' => 'pepsi', 'offset_minutes' => -4320], '2026-12-14')->json()));
        $this->assertSame(['store_not_in_trigger'], $codes($this->preview($this->friday(['store_ids' => [self::STORE]]), '2026-12-14')->json()));

        StoreCashSetting::query()->create(['store_id' => self::NY, 'deposit_weekday' => 3]);
        $deposit = $this->preview(['type' => 'deposit_day', 'due_time' => '17:00', 'late_after_minutes' => 120], '2026-12-14')->json();
        $this->assertSame([], $deposit['warnings']);
        $this->assertSame('2026-12-16', $deposit['occurrences'][0]['business_date']);
        $this->assertStringStartsWith("Every week on the store's bank deposit day (Wednesday, from its cash settings).", $deposit['sentence']);
    }

    public function test_shift_tasks_show_real_upcoming_shifts_from_the_schedule(): void
    {
        config(['services.operations.base_url' => 'https://ops.test', 'services.operations.secret_key' => 'secret']);
        Http::fake(['https://ops.test/*' => Http::response(['data' => [
            ['assignment_id' => 7, 'assignment_status' => 'assigned', 'store_number' => self::NY, 'employee_id' => 3, 'employee_name' => 'Priya Shah', 'starts_at_utc' => '2026-12-15T15:10:00Z', 'ends_at_utc' => '2026-12-15T21:00:00Z', 'absence_reason' => null],
            ['assignment_id' => 8, 'assignment_status' => 'released', 'store_number' => self::NY, 'employee_id' => 4, 'employee_name' => 'Gone', 'starts_at_utc' => '2026-12-15T16:00:00Z', 'ends_at_utc' => '2026-12-15T21:00:00Z', 'absence_reason' => 'Sick'],
        ]])]);

        $json = $this->preview(['type' => 'shift_start', 'offset_minutes' => -120, 'late_after_minutes' => 30], '2026-12-14')->assertOk()->json();

        $this->assertSame('For every published shift in Scheduling (OperationsPizza), due 2 hours before the shift starts. Shows Tuesday 8:10 AM store time. Due Tuesday 8:10 AM New York (Tuesday 4:10 PM Damascus). Late 30 minutes after.', $json['sentence']);
        $this->assertSame(['Priya Shah'], array_column($json['occurrences'], 'subject'));
        $this->assertSame(['Priya Shah Tue 10:10 AM → task due Tue 8:10 AM'], $json['depends_on']['examples']);
        $this->assertStringContainsString('published shift', $json['depends_on']['source']);
    }

    public function test_the_preview_writes_nothing_and_needs_a_known_store(): void
    {
        $this->preview($this->friday(), '2026-12-14')->assertOk();
        $this->assertSame(0, \App\Models\PerfectDay\TaskInstance::query()->count());

        $this->preview($this->friday(), '2026-12-14', '03795-99999')->assertStatus(422)->assertJsonValidationErrors('store_id');
    }

    // ─── refused on save ───────────────────────────────────────────────

    private function save(array $trigger)
    {
        $template = $this->template();

        return $this->sendApi('PUT', "task-templates/{$template->id}/triggers", ['triggers' => [$trigger + ['starts_at' => '2026-12-01', 'store_ids' => [self::NY]]]]);
    }

    public function test_a_task_due_before_it_appears_is_refused_with_the_fix(): void
    {
        $message = $this->save($this->friday(['due_day_offset' => 0]))->assertStatus(422)->json('errors')['triggers.0'][0];

        $this->assertStringContainsString('before it even appears', $message);
        $this->assertStringContainsString('"due after" to 1 day', $message);
        $this->save($this->friday())->assertOk();
    }

    public function test_settings_that_would_never_make_a_task_are_refused(): void
    {
        $this->save(['type' => 'calendar', 'frequency_type' => 'monthly'])->assertStatus(422)->assertJsonValidationErrors('triggers.0.month_day');
        $this->save(['type' => 'calendar', 'frequency_type' => 'yearly', 'month_day' => 5])->assertStatus(422)->assertJsonValidationErrors('triggers.0.year_month');
        // Open 13 hours: a check every 12 hours is fine; open 6 hours, a check every 7 hours never happens.
        $this->save(['type' => 'interval', 'repeat_minutes' => 720])->assertOk();
        Store::query()->where('store_number', self::NY)->update(['open_utc' => '14:00:00', 'close_utc' => '20:00:00']);
        $this->save(['type' => 'interval', 'repeat_minutes' => 420])->assertStatus(422)->assertJsonValidationErrors('triggers.0');
        $this->save(['type' => 'calendar', 'frequency_type' => 'monthly', 'week_of_month' => 2, 'week_day' => 2])->assertOk();
    }

    public function test_a_birthday_is_a_day_event_in_the_generator_the_preview_and_the_save_check(): void
    {
        \App\Models\Employee::query()->create(['id' => 501, 'first_name' => 'Priya', 'last_name' => 'Shah', 'store_id' => self::NY, 'active' => true, 'birth_date' => '1999-12-18']);
        $birthday = ['type' => 'birthday', 'due_time' => '17:00', 'appear_before_minutes' => 60, 'late_after_minutes' => 120];

        // The preview (the generator's own code): shows an hour before the store's day starts, due 5 PM store time.
        $first = $this->preview($birthday, '2026-12-14')->assertOk()->json('occurrences.0');
        $this->assertSame(['2026-12-18', 'Priya Shah', '2026-12-17 23:00', '2026-12-18 17:00', '2026-12-18 19:00'], [
            $first['business_date'], $first['subject'], $first['appears']['store'], $first['due']['store'], $first['late']['store'],
        ]);

        // A run makes the same task.
        $this->travelTo('2026-12-18 15:00:00');
        $template = $this->template();
        \App\Models\PerfectDay\TaskTrigger::query()->create(['template_id' => $template->id, 'store_id' => self::NY, 'type' => 'birthday', 'offset_minutes' => 0,
            'appear_before_minutes' => 60, 'late_after_minutes' => 120, 'interval' => 1, 'due_time' => '17:00:00', 'due_day_offset' => 0, 'due_zone' => 'store',
            'busy_days' => 'any', 'starts_at' => '2026-12-01', 'is_active' => true]);
        $this->artisan('tasks:generate')->assertSuccessful();
        $task = \App\Models\PerfectDay\TaskInstance::query()->where('template_id', $template->id)->sole();
        $this->assertSame(['2026-12-18 04:00:00', '2026-12-18 22:00:00'], [$task->appears_at->toDateTimeString(), $task->due_at->toDateTimeString()]);

        // Same day 03:00 Damascus is the evening before in New York: before the birthday shows. Refused on save, flagged in the preview.
        $early = ['type' => 'birthday', 'due_time' => '03:00', 'due_zone' => 'Asia/Damascus'];
        $this->save($early)->assertStatus(422)->assertJsonValidationErrors('triggers.0');
        $this->assertSame(['born_late'], array_column($this->preview($early, '2026-12-14')->json('warnings'), 'code'));
        $this->save($early + ['due_day_offset' => 1])->assertOk();
    }
}
