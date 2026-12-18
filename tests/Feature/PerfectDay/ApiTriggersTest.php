<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\TaskTrigger;
use App\Models\PerfectDay\TaskTriggerWeekDay;

class ApiTriggersTest extends ApiTestCase
{
    private function weeklyTrigger(array $overrides = []): array
    {
        return $overrides + [
            'type' => 'calendar',
            'frequency_type' => 'weekly',
            'interval' => 1,
            'week_days' => [5, 2, 2],
            'due_time' => '09:30',
            'due_day_offset' => 1,
            'due_zone' => 'Asia/Damascus',
            'late_after_minutes' => 60,
            'busy_days' => 'skip',
            'starts_at' => '2026-01-05',
            'store_ids' => [self::STORE, self::OTHER_STORE],
        ];
    }

    public function test_replace_all_expands_store_ids_into_one_row_per_store_with_week_days(): void
    {
        $template = $this->template();

        $response = $this->sendApi('PUT', 'task-templates/'.$template->id.'/triggers', [
            'triggers' => [
                $this->weeklyTrigger(),
                ['type' => 'report_it', 'starts_at' => '2026-01-01', 'store_ids' => [self::STORE]],
            ],
        ])->assertOk();

        $rows = $response->json();
        $this->assertCount(3, $rows);
        $this->assertSame([self::STORE, self::OTHER_STORE, self::STORE], array_column($rows, 'store_id'));
        $this->assertSame(['calendar', 'calendar', 'report_it'], array_column($rows, 'type'));

        $this->assertSame([2, 5], $rows[0]['week_days']);
        $this->assertSame('09:30', $rows[0]['due_time']);
        $this->assertSame('Asia/Damascus', $rows[0]['due_zone']);
        $this->assertSame('skip', $rows[0]['busy_days']);
        $this->assertSame(60, $rows[0]['late_after_minutes']);
        $this->assertSame('2026-01-05', $rows[0]['starts_at']);
        $this->assertNull($rows[0]['ends_at']);
        $this->assertSame([], $rows[2]['week_days']);
        $this->assertSame('store', $rows[2]['due_zone']);
        $this->assertSame(0, $rows[2]['offset_minutes']);
        $this->assertTrue($rows[2]['is_active']);

        $this->assertSame(4, TaskTriggerWeekDay::count());
        $this->assertSame($rows, $this->getApi('task-templates/'.$template->id.'/triggers')->assertOk()->json());
    }

    public function test_replace_all_removes_the_triggers_that_are_not_sent_and_leaves_other_templates_alone(): void
    {
        $template = $this->template();
        $other = $this->template();
        TaskTrigger::factory()->weekly([1, 3])->create(['template_id' => $other->id]);
        $this->sendApi('PUT', 'task-templates/'.$template->id.'/triggers', ['triggers' => [$this->weeklyTrigger()]])->assertOk();
        $this->assertSame(2, TaskTrigger::where('template_id', $template->id)->count());
        $this->assertSame(6, TaskTriggerWeekDay::count());

        $this->sendApi('PUT', 'task-templates/'.$template->id.'/triggers', [
            'triggers' => [$this->weeklyTrigger(['store_ids' => [self::STORE], 'week_days' => [7]])],
        ])->assertOk()->assertJsonCount(1);

        $this->assertSame(1, TaskTrigger::where('template_id', $template->id)->count());
        $this->assertSame(1, TaskTrigger::where('template_id', $other->id)->count());
        $this->assertSame([1, 3], TaskTrigger::where('template_id', $other->id)->first()->week_days);
        // the replaced rows' week days went with them: 2 of the other template, 1 of the new row
        $this->assertSame(3, TaskTriggerWeekDay::count());

        $this->sendApi('PUT', 'task-templates/'.$template->id.'/triggers', ['triggers' => []])->assertOk()->assertExactJson([]);
        $this->assertSame(0, TaskTrigger::where('template_id', $template->id)->count());
    }

    public function test_the_triggers_body_is_validated(): void
    {
        $template = $this->template();
        $uri = 'task-templates/'.$template->id.'/triggers';

        $this->sendApi('PUT', $uri, [])->assertStatus(422)->assertJsonValidationErrors('triggers');

        $this->sendApi('PUT', $uri, ['triggers' => [
            $this->weeklyTrigger(['type' => 'sunrise', 'busy_days' => 'maybe', 'due_zone' => 'Mars', 'store_ids' => []]),
        ]])->assertStatus(422)->assertJsonValidationErrors(['triggers.0.type', 'triggers.0.busy_days', 'triggers.0.due_zone', 'triggers.0.store_ids']);

        $this->sendApi('PUT', $uri, ['triggers' => [$this->weeklyTrigger(['week_days' => []])]])
            ->assertStatus(422)->assertJsonValidationErrors('triggers.0.week_days');
        $this->sendApi('PUT', $uri, ['triggers' => [$this->weeklyTrigger(['frequency_type' => null])]])
            ->assertStatus(422)->assertJsonValidationErrors('triggers.0.frequency_type');
        $this->sendApi('PUT', $uri, ['triggers' => [$this->weeklyTrigger(['week_days' => [8]])]])
            ->assertStatus(422)->assertJsonValidationErrors('triggers.0.week_days.0');
        $this->sendApi('PUT', $uri, ['triggers' => [$this->weeklyTrigger(['ends_at' => '2025-01-01'])]])
            ->assertStatus(422)->assertJsonValidationErrors('triggers.0.ends_at');
        $this->sendApi('PUT', $uri, ['triggers' => [$this->weeklyTrigger(['starts_at' => null])]])
            ->assertStatus(422)->assertJsonValidationErrors('triggers.0.starts_at');

        $this->assertSame(0, TaskTrigger::count());
        $this->sendApi('PUT', 'task-templates/9999/triggers', ['triggers' => []])->assertNotFound();
    }

    public function test_an_event_trigger_needs_no_frequency(): void
    {
        $template = $this->template();

        $rows = $this->sendApi('PUT', 'task-templates/'.$template->id.'/triggers', ['triggers' => [[
            'type' => 'store_open', 'offset_minutes' => -30, 'appear_before_minutes' => 120, 'starts_at' => '2026-01-01', 'store_ids' => [self::STORE],
        ]]])->assertOk()->json();

        $this->assertSame(-30, $rows[0]['offset_minutes']);
        $this->assertSame(120, $rows[0]['appear_before_minutes']);
        $this->assertNull($rows[0]['frequency_type']);
    }
}
