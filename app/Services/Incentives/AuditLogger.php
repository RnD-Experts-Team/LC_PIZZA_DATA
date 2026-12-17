<?php

namespace App\Services\Incentives;

use App\Models\Incentives\IncAuditLog;
use Illuminate\Support\Facades\Auth;

/** One log for every incentives action (inc_audit_log). */
class AuditLogger
{
    public function log(
        string $subject,
        string|int|null $subjectId,
        ?string $field,
        mixed $before,
        mixed $after,
        ?string $reason = null,
        ?int $userId = null,
    ): IncAuditLog {
        return IncAuditLog::create([
            'subject' => $subject,
            'subject_id' => $subjectId === null ? null : (string) $subjectId,
            'field' => $field,
            'before' => $this->text($before),
            'after' => $this->text($after),
            'reason' => $reason,
            'user_id' => $userId ?? Auth::id(),
            'created_at' => now(),
        ]);
    }

    private function text(mixed $value): ?string
    {
        if ($value === null || is_string($value)) {
            return $value;
        }

        return is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE);
    }
}
