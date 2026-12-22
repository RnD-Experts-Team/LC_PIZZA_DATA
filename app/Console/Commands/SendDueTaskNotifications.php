<?php

namespace App\Console\Commands;

use App\Jobs\PublishOutboxEventJob;
use App\Models\PerfectDay\TaskInstance;
use App\Services\DataEvents\DataEventFactory;
use App\Services\DataEvents\DataOutboxService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Notifies open Perfect Day tasks once when due and once when late, skipping
 * snoozed ones. See docs/PERFECT-DAY.md section 3.
 */
class SendDueTaskNotifications extends Command
{
    protected $signature = 'tasks:send-due-notifications';

    protected $description = 'Send the due and late notifications of open Perfect Day tasks';

    public function handle(): int
    {
        $now = Carbon::now('UTC');

        $this->notify($now, 'due_at', 'notified_due_at', 'task_due', 'is due');
        $this->notify($now, 'late_at', 'notified_late_at', 'task_late', 'is late');

        return self::SUCCESS;
    }

    private function notify(Carbon $now, string $timeColumn, string $notifiedColumn, string $type, string $phrase): void
    {
        TaskInstance::query()
            ->with('template.roles')
            ->where('status', 'open')
            ->where($timeColumn, '<=', $now)
            ->whereNull($notifiedColumn)
            ->where(fn ($query) => $query->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', $now))
            ->chunkById(200, function ($instances) use ($now, $notifiedColumn, $type, $phrase) {
                foreach ($instances as $instance) {
                    $row = DB::transaction(function () use ($instance, $now, $notifiedColumn, $type, $phrase) {
                        // Claim it first: a second run (or a snooze racing us) finds nothing to update.
                        $claimed = TaskInstance::query()
                            ->whereKey($instance->id)
                            ->where('status', 'open')
                            ->whereNull($notifiedColumn)
                            ->update([$notifiedColumn => $now]);

                        if ($claimed === 0) {
                            return null;
                        }

                        return $this->recordEvent(...$this->message($instance, $type, $phrase));
                    });

                    if ($row !== null) {
                        PublishOutboxEventJob::dispatch($row->id);
                    }
                }
            });
    }

    /** @return array{0: string, 1: array} subject and data */
    private function message(TaskInstance $instance, string $type, string $phrase): array
    {
        $template = $instance->template;

        // A task left by a manager goes by its own title.
        $name = $instance->title ?? $template->name;
        $payload = [
            'type' => $type,
            'title' => $instance->subject_name ? "{$name} - {$instance->subject_name}" : $name,
            'body' => "{$name} {$phrase} at store {$instance->store_id}.",
            'action_url' => "/dashboard/perfect-day?store={$instance->store_id}&task={$instance->id}",
        ];

        // One manager's own task (each_manager, or a task left for them): to that user only.
        if ($instance->assigned_user_id !== null) {
            return ['notifications.v1.notification.send', [
                'channels' => ['web', 'mobile'],
                'users' => [['id' => (int) $instance->assigned_user_id, 'data' => $payload]],
            ]];
        }

        return ['notifications.v1.notification.role.send', [
            'channels' => ['web', 'mobile'],
            'roles' => $template->roles->pluck('role_name')->values()->all(),
            'stores' => [$instance->store_id],
            'payload' => $payload,
        ]];
    }

    private function recordEvent(string $subject, array $data)
    {
        $factory = app(DataEventFactory::class);
        $outbox = app(DataOutboxService::class);

        $envelope = $factory->make($subject, $data);

        return $outbox->record($subject, $envelope);
    }
}
