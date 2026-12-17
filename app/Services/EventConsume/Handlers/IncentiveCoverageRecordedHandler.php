<?php

namespace App\Services\EventConsume\Handlers;

use App\Models\Incentives\IncCoverage;
use App\Services\EventConsume\EventHandlerInterface;
use App\Services\Incentives\AuditLogger;

/** toolbox.v1.incentive.coverage.recorded → a copy in inc_coverages (idempotent). */
class IncentiveCoverageRecordedHandler implements EventHandlerInterface
{
    public function handle(array $event): void
    {
        $d = (array) (data_get($event, 'data') ?? $event);
        $id = (int) ($d['coverage_id'] ?? 0);
        if ($id <= 0) {
            throw new \Exception('IncentiveCoverageRecordedHandler: missing coverage_id');
        }

        $coverage = IncCoverage::query()->updateOrCreate(['toolbox_coverage_id' => $id], [
            'date' => substr((string) $d['date'], 0, 10),
            'absent_user_id' => (int) $d['absent_user_id'],
            'covered_by_user_id' => (int) $d['covered_by_user_id'],
            'note' => $d['note'] ?? null,
        ]);

        if ($coverage->wasRecentlyCreated) {
            app(AuditLogger::class)->log('coverage', $id, null, null,
                "{$coverage->covered_by_user_id} covered {$coverage->absent_user_id} on {$coverage->date}", null, (int) $d['covered_by_user_id']);
        }
    }
}
