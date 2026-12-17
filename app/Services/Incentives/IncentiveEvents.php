<?php

namespace App\Services\Incentives;

use App\Jobs\PublishOutboxEventJob;
use App\Services\DataEvents\DataEventFactory;
use App\Services\DataEvents\DataOutboxService;

/**
 * Events to the Toolbox and notifications, through the existing outbox:
 * written in the same transaction as the change, published after commit.
 */
class IncentiveEvents
{
    public function __construct(
        private readonly DataEventFactory $factory,
        private readonly DataOutboxService $outbox,
    ) {
    }

    public function publish(string $subject, array $data): void
    {
        $row = $this->outbox->record($subject, $this->factory->make($subject, $data));

        PublishOutboxEventJob::dispatch($row->id)->afterCommit();
    }

    /** @param int[] $userIds */
    public function notify(array $userIds, string $type, string $title, string $body, string $actionUrl): void
    {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if ($userIds === []) {
            return;
        }

        $this->publish('notifications.v1.notification.send', [
            'channels' => ['web'],
            'users' => array_map(fn (int $id) => [
                'id' => $id,
                'data' => ['type' => $type, 'title' => $title, 'body' => $body, 'action_url' => $actionUrl],
            ], $userIds),
        ]);
    }
}
