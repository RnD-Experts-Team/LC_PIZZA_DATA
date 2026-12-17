<?php

namespace App\Services\EventConsume\Handlers;

use App\Models\Incentives\IncCoverage;
use App\Services\EventConsume\EventHandlerInterface;
use App\Services\Incentives\AuditLogger;

/** toolbox.v1.incentive.coverage.deleted → mark the copy deleted, keep the row. */
class IncentiveCoverageDeletedHandler implements EventHandlerInterface
{
    public function handle(array $event): void
    {
        $d = (array) (data_get($event, 'data') ?? $event);
        $coverage = IncCoverage::query()->where('toolbox_coverage_id', (int) ($d['coverage_id'] ?? 0))->first();
        if (!$coverage || $coverage->deleted_at) {
            return;
        }

        $coverage->update(['deleted_at' => $d['deleted_at'] ?? now(), 'deleted_reason' => $d['reason'] ?? null]);
        app(AuditLogger::class)->log('coverage', $coverage->toolbox_coverage_id, 'deleted_at', null, 'deleted', $d['reason'] ?? null,
            isset($d['deleted_by_user_id']) ? (int) $d['deleted_by_user_id'] : null);
    }
}
