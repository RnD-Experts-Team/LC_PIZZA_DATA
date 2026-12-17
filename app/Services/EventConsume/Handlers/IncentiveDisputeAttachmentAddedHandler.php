<?php

namespace App\Services\EventConsume\Handlers;

use App\Models\Incentives\Dispute;
use App\Services\EventConsume\EventHandlerInterface;
use App\Services\Incentives\AuditLogger;
use Illuminate\Support\Facades\Log;

/**
 * toolbox.v1.incentive.dispute.attachment_added → add the link to the
 * dispute's attachments (the file itself stays in the Toolbox).
 * Payload: {dispute_id (Toolbox id), attachment: {name, url}}
 */
class IncentiveDisputeAttachmentAddedHandler implements EventHandlerInterface
{
    public function handle(array $event): void
    {
        $d = (array) (data_get($event, 'data') ?? $event);
        $file = (array) ($d['attachment'] ?? []);
        $dispute = Dispute::query()->where('toolbox_dispute_id', (int) ($d['dispute_id'] ?? 0))->first();

        if (!$dispute || empty($file['url'])) {
            Log::warning('Incentive attachment for an unknown dispute (or without url)', ['payload' => $d]);

            return;
        }

        $files = $dispute->attachments ?? [];
        if (collect($files)->contains(fn ($f) => ($f['url'] ?? null) === $file['url'])) {
            return; // redelivered
        }
        $files[] = ['name' => $file['name'] ?? basename((string) $file['url']), 'url' => $file['url']];
        $dispute->update(['attachments' => $files]);

        app(AuditLogger::class)->log('dispute', $dispute->toolbox_dispute_id, 'attachments', null, $file['name'] ?? $file['url'], 'added in the Toolbox', $dispute->submitted_by);
    }
}
