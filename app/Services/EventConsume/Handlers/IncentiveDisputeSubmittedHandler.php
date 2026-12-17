<?php

namespace App\Services\EventConsume\Handlers;

use App\Services\EventConsume\EventHandlerInterface;
use App\Services\Incentives\DisputeService;
use App\Services\Incentives\IncentiveEvents;

/**
 * toolbox.v1.incentive.dispute.submitted → disputes + dispute_items.
 * Payload: {dispute_id, store_id, week_start, metrics[], explanation,
 * attachments[{name,url}], submitted_by_user_id, submitted_at}
 */
class IncentiveDisputeSubmittedHandler implements EventHandlerInterface
{
    public function handle(array $event): void
    {
        $d = (array) (data_get($event, 'data') ?? $event);
        $dispute = app(DisputeService::class)->ingest($d);

        if ($dispute->wasRecentlyCreated) {
            app(IncentiveEvents::class)->notify(config('incentives.specialist_user_ids', []), 'incentive_dispute_submitted', 'New dispute',
                "Store {$dispute->store_id} disputed the week of {$dispute->week_start}" . ($dispute->is_late ? ' (late)' : '') . '.',
                "/incentives/disputes?week={$dispute->week_start}");
        }
    }
}
