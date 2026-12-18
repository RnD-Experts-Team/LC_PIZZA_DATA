<?php

namespace Tests\Feature\PerfectDay;

use App\Jobs\PublishOutboxEventJob;
use App\Models\DataOutboxEvent;
use App\Models\PerfectDay\TaskInstance;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\SetsUpPerfectDayCommands;

class NotifyDueTasksTest extends TestCase
{
    use SetsUpPerfectDayCommands;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPerfectDayCommands();
        Queue::fake();
        Carbon::setTestNow('2026-12-03 15:00:00');
    }

    private function notify(): void
    {
        $this->artisan('tasks:send-due-notifications')->assertSuccessful();
    }

    private function events(): \Illuminate\Database\Eloquent\Collection
    {
        return DataOutboxEvent::query()->orderBy('id')->get();
    }

    private function makeTask(array $attributes = [], array $template = [], array $roles = ['Store Manager']): TaskInstance
    {
        return TaskInstance::factory()->create($attributes + [
            'template_id' => $this->template($template + ['name' => 'Count the safe'], $roles)->id,
            'due_at' => '2026-12-03 14:59:00',
            'appears_at' => '2026-12-03 06:00:00',
        ]);
    }

    public function test_a_due_store_task_goes_once_to_the_template_roles_of_its_store(): void
    {
        $task = $this->makeTask(['subject_name' => null], roles: ['Store Manager', 'Shift Lead']);

        $this->notify();

        $events = $this->events();
        $this->assertCount(1, $events);
        $this->assertSame('notifications.v1.notification.role.send', $events[0]->subject);
        $data = $events[0]->payload['data'];
        $this->assertSame(['web', 'mobile'], $data['channels']);
        $this->assertEqualsCanonicalizing(['Store Manager', 'Shift Lead'], $data['roles']);
        $this->assertSame(['03795-00001'], $data['stores']);
        $this->assertSame('task_due', $data['payload']['type']);
        $this->assertSame('Count the safe', $data['payload']['title']);
        $this->assertSame("/dashboard/perfect-day?store=03795-00001&task={$task->id}", $data['payload']['action_url']);
        $this->assertNotSame('', $data['payload']['body']);

        $this->assertSame('2026-12-03 15:00:00', $task->fresh()->notified_due_at->toDateTimeString());
        $this->assertNull($task->fresh()->notified_late_at);
        Queue::assertPushed(PublishOutboxEventJob::class, 1);
        Queue::assertPushed(PublishOutboxEventJob::class, fn ($job) => $job->outboxEventId === $events[0]->id);

        // Due is sent once.
        $this->notify();
        $this->assertCount(1, $this->events());
        Queue::assertPushed(PublishOutboxEventJob::class, 1);
    }

    public function test_each_manager_tasks_go_to_the_assignee_by_user_id(): void
    {
        $this->makeTask(['assignee_key' => 7, 'assigned_user_id' => 7], ['fill_mode' => 'each_manager']);

        $this->notify();

        $events = $this->events();
        $this->assertCount(1, $events);
        $this->assertSame('notifications.v1.notification.send', $events[0]->subject);
        $data = $events[0]->payload['data'];
        $this->assertSame(['web', 'mobile'], $data['channels']);
        $this->assertCount(1, $data['users']);
        $this->assertSame(7, $data['users'][0]['id']);
        $this->assertSame('task_due', $data['users'][0]['data']['type']);
        $this->assertSame('Count the safe', $data['users'][0]['data']['title']);
        $this->assertArrayNotHasKey('roles', $data);
    }

    public function test_the_title_carries_the_subject_name(): void
    {
        $this->makeTask(['subject_name' => 'Marco Rossi']);

        $this->notify();

        $this->assertSame('Count the safe - Marco Rossi', $this->events()[0]->payload['data']['payload']['title']);
    }

    public function test_late_is_sent_once_after_due_and_separately(): void
    {
        $task = $this->makeTask(['late_at' => '2026-12-03 15:10:00']);

        $this->notify();
        $this->assertSame(['task_due'], $this->types());

        // Not late yet at 15:05; late at 15:10 and not again after.
        Carbon::setTestNow('2026-12-03 15:05:00');
        $this->notify();
        $this->assertSame(['task_due'], $this->types());

        Carbon::setTestNow('2026-12-03 15:10:00');
        $this->notify();
        $this->assertSame(['task_due', 'task_late'], $this->types());
        $this->assertNotNull($task->fresh()->notified_late_at);

        Carbon::setTestNow('2026-12-03 15:30:00');
        $this->notify();
        $this->assertSame(['task_due', 'task_late'], $this->types());
    }

    public function test_a_task_that_is_already_late_when_first_seen_sends_due_then_late(): void
    {
        $this->makeTask(['late_at' => '2026-12-03 14:59:30']);

        $this->notify();

        $this->assertEqualsCanonicalizing(['task_due', 'task_late'], $this->types());
    }

    public function test_snoozed_tasks_are_skipped_until_the_snooze_ends(): void
    {
        $task = $this->makeTask(['snoozed_until' => '2026-12-03 15:20:00', 'late_at' => '2026-12-03 14:59:30']);

        $this->notify();
        $this->assertCount(0, $this->events());
        $this->assertNull($task->fresh()->notified_due_at);

        Carbon::setTestNow('2026-12-03 15:20:00');
        $this->notify();
        $this->assertEqualsCanonicalizing(['task_due', 'task_late'], $this->types());
    }

    public function test_only_open_tasks_that_have_reached_their_time_are_notified(): void
    {
        $this->makeTask(['due_at' => '2026-12-03 15:01:00']);
        $this->makeTask(['status' => 'done', 'completed_at' => '2026-12-03 14:30:00']);
        $this->makeTask(['status' => 'skipped']);
        $this->makeTask(['status' => 'missed']);
        $this->makeTask(['status' => 'cancelled']);

        $this->notify();

        $this->assertCount(0, $this->events());
        Queue::assertNothingPushed();
    }

    public function test_a_task_completed_before_the_late_time_never_sends_late(): void
    {
        $task = $this->makeTask(['late_at' => '2026-12-03 15:10:00']);
        $this->notify();

        $task->update(['status' => 'done']);
        Carbon::setTestNow('2026-12-03 15:15:00');
        $this->notify();

        $this->assertSame(['task_due'], $this->types());
    }

    public function test_the_command_prints_nothing(): void
    {
        $this->makeTask();

        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('tasks:send-due-notifications'));
        $this->assertSame('', \Illuminate\Support\Facades\Artisan::output());
    }

    /** @return array<int, string> */
    private function types(): array
    {
        return $this->events()->map(fn ($event) => $event->payload['data']['payload']['type']
            ?? $event->payload['data']['users'][0]['data']['type'])->all();
    }
}
