<?php

namespace App\Observers;

use App\Models\Goal;
use App\Services\Incentives\AuditLogger;

/**
 * Every goal change goes to inc_audit_log, also from the old
 * /stores/{store_id}/goals endpoints. GoalWeekService sets $reason.
 */
class GoalObserver
{
    public static ?string $reason = null;

    public function created(Goal $goal): void
    {
        $this->log($goal, null, $goal->goal);
    }

    public function updated(Goal $goal): void
    {
        if ($goal->wasChanged('goal')) {
            $this->log($goal, $goal->getOriginal('goal'), $goal->goal);
        }
    }

    public function deleted(Goal $goal): void
    {
        $this->log($goal, $goal->goal, null);
    }

    private function log(Goal $goal, mixed $before, mixed $after): void
    {
        app(AuditLogger::class)->log(
            'goal',
            $goal->store_id . '|' . $goal->week_start_date?->toDateString(),
            (string) $goal->goal_metric_id,
            $before === null ? null : (float) $before,
            $after === null ? null : (float) $after,
            self::$reason,
        );
    }
}
