<?php

namespace App\Services\Incentives;

use App\Models\Incentives\IncAssignment;
use App\Models\Incentives\IncPendingPerson;
use App\Models\Incentives\IncPerson;
use App\Models\User;
use App\Models\UserStoreRole;
use Illuminate\Support\Facades\DB;

/**
 * "Who worked where": the specialist's file, one row per
 * (week, user id, email, name, position, shift, store, days). The account is
 * found by user id, else by email. Someone with no account is kept as a
 * pending person (inc_pending_people) with the weeks they worked, until the
 * specialist links them to an account. Nothing is written to pizzasys.
 * A file replaces every week it contains (assignments and pending weeks).
 */
class AssignmentImportService
{
    public function __construct(
        private readonly StoreDirectory $stores,
        private readonly MonthService $months,
        private readonly AuditLogger $audit,
        private readonly IncentiveEvents $events,
    ) {
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array{ok: bool, saved: bool, errors: array, pending: array, warnings: array, missing: array, changes: array, rows: int}
     */
    public function import(array $rows, bool $dryRun): array
    {
        $errors = $pendingRows = $warnings = $valid = $pending = [];
        $positions = config('incentives.positions');
        $knownStores = $this->stores->all();
        $seen = [];
        $daysPerPersonWeek = [];

        foreach ($rows as $i => $r) {
            $line = $i + 2; // row 1 is the header in the file
            $r = array_map(fn ($v) => is_string($v) ? trim($v) : $v, $r);

            foreach (['week_start', 'position', 'store_id'] as $col) {
                if (($r[$col] ?? '') === '' || ($r[$col] ?? null) === null) {
                    $errors[] = ['row' => $line, 'column' => $col, 'message' => "{$col} is empty."];
                    continue 2;
                }
            }
            $givenId = ($r['user_id'] ?? '') === '' || ($r['user_id'] ?? null) === null ? null : $r['user_id'];
            $email = trim((string) ($r['email'] ?? ''));
            $name = trim((string) ($r['name'] ?? ''));
            if ($givenId === null && $email === '' && $name === '') {
                $errors[] = ['row' => $line, 'column' => 'user_id', 'message' => 'Give a user_id, an email or at least a name.'];
                continue;
            }
            if ($givenId !== null && !ctype_digit((string) $givenId)) {
                $errors[] = ['row' => $line, 'column' => 'user_id', 'message' => 'user_id must be a whole number.'];
                continue;
            }
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors[] = ['row' => $line, 'column' => 'email', 'message' => "\"{$email}\" is not an email."];
                continue;
            }
            $who = $name !== '' ? $name : ($email !== '' ? $email : "User {$givenId}");

            if ($r['position'] === 'Group Manager') {
                $warnings[] = ['row' => $line, 'message' => "{$who} is a Group Manager; not part of this KPI, skipped."];
                continue;
            }

            try {
                $week = Week::parse((string) $r['week_start']);
            } catch (\Illuminate\Validation\ValidationException $e) {
                $errors[] = ['row' => $line, 'column' => 'week_start', 'message' => collect($e->errors())->flatten()->first()];
                continue;
            }

            $month = $this->months->forWeek($week);
            if ($month && $month->status !== 'open') {
                $errors[] = ['row' => $line, 'column' => 'week_start', 'message' => "Week {$week->key()} is in {$month->month}, which is {$month->status}."];
                continue;
            }

            if (!in_array($r['position'], $positions, true)) {
                $errors[] = ['row' => $line, 'column' => 'position', 'message' => 'Position must be one of: ' . implode(', ', $positions) . '.'];
                continue;
            }

            $storeId = strtoupper((string) $r['store_id']) === 'ALL' ? 'ALL' : (string) $r['store_id'];
            if ($storeId === 'ALL' && $r['position'] !== 'Senior') {
                $errors[] = ['row' => $line, 'column' => 'store_id', 'message' => 'Only a Senior can have store ALL.'];
                continue;
            }
            if ($storeId !== 'ALL' && !in_array($storeId, $knownStores, true)) {
                $errors[] = ['row' => $line, 'column' => 'store_id', 'message' => "Store {$storeId} does not exist."];
                continue;
            }

            $days = (int) ($r['days'] ?? 7);
            if ($days < 1 || $days > 7) {
                $errors[] = ['row' => $line, 'column' => 'days', 'message' => 'Days must be 1–7.'];
                continue;
            }

            // The account: by id, else by email. None → a pending person.
            $user = $givenId !== null ? User::query()->find((int) $givenId) : null;
            if (!$user && $email !== '') {
                $user = User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->first();
                if ($user && $givenId !== null) {
                    $warnings[] = ['row' => $line, 'message' => "No account with id {$givenId}; found {$user->name} (id {$user->id}) by email instead."];
                }
            }
            if ($user && $givenId !== null && $email !== '' && mb_strtolower((string) $user->email) !== mb_strtolower($email) && (int) $givenId === (int) $user->id) {
                $warnings[] = ['row' => $line, 'message' => "Email in file {$email} ≠ account email {$user->email} (id {$user->id}). Saved by id."];
            }
            $shift = ($r['shift'] ?? '') === '' ? null : (int) $r['shift'];
            if ($shift !== null && !in_array($shift, [2, 3], true)) {
                $errors[] = ['row' => $line, 'column' => 'shift', 'message' => 'Shift must be 2 or 3 (or empty).'];
                continue;
            }

            $personKey = $user ? "u:{$user->id}" : 'p:' . IncPendingPerson::matchKey($email, $name);
            if (!$user && $name === '') {
                $errors[] = ['row' => $line, 'column' => 'name', 'message' => 'No account found: a name is needed to keep this person as pending.'];
                continue;
            }

            $dupKey = "{$week->key()}|{$personKey}|{$storeId}";
            if (isset($seen[$dupKey])) {
                $errors[] = ['row' => $line, 'column' => 'store_id', 'message' => "Same person, week and store as row {$seen[$dupKey]}."];
                continue;
            }
            $seen[$dupKey] = $line;

            $pw = "{$week->key()}|{$personKey}";
            $daysPerPersonWeek[$pw] = ($daysPerPersonWeek[$pw] ?? 0) + $days;
            if ($daysPerPersonWeek[$pw] > 7) {
                $errors[] = ['row' => $line, 'column' => 'days', 'message' => "{$who} has more than 7 days in week {$week->key()}."];
                continue;
            }

            if (!$user) {
                $key = IncPendingPerson::matchKey($email, $name);
                $pending[$key] ??= [
                    'match_key' => $key, 'name' => $name, 'email' => $email === '' ? null : $email,
                    'given_user_id' => $givenId === null ? null : (int) $givenId, 'position' => $r['position'],
                    'shift' => $shift, 'start_date' => ($r['start_date'] ?? '') === '' ? null : (string) $r['start_date'],
                    'assignments' => [],
                ];
                $pending[$key]['assignments'][] = ['week_start' => $week->key(), 'store_id' => $storeId, 'days' => $days];
                $sameName = User::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
                $pendingRows[] = [
                    'row' => $line, 'name' => $name, 'email' => $email === '' ? null : $email,
                    'user_id' => $givenId === null ? null : (int) $givenId, 'week_start' => $week->key(), 'store_id' => $storeId,
                    'message' => ($givenId !== null ? "No account with id {$givenId}" : 'No account found') . '; kept as pending until linked to an account.'
                        . ($sameName ? " An account named {$sameName->name} exists (id {$sameName->id}): put that id in the file if it is the same person." : ''),
                ];
                continue;
            }
            $userId = (int) $user->id;

            if (($r['name'] ?? '') !== '' && mb_strtolower($r['name']) !== mb_strtolower((string) $user->name)) {
                $warnings[] = ['row' => $line, 'message' => "Name in file \"{$r['name']}\" ≠ account name \"{$user->name}\" (id {$userId}). Saved by id."];
            }
            if ($storeId !== 'ALL' && UserStoreRole::query()->where(['user_id' => $userId, 'store_id' => $storeId, 'active' => true])->doesntExist()) {
                $warnings[] = ['row' => $line, 'message' => "{$user->name} has no role on store {$storeId} in the dashboard."];
            }
            $existing = IncPerson::query()->where('user_id', $userId)->first();
            if ($existing && ($existing->position !== $r['position'] || ($shift !== null && $existing->shift !== $shift))) {
                $warnings[] = ['row' => $line, 'message' => "{$user->name}: position/shift changes from {$existing->position}/{$existing->shift} to {$r['position']}/{$shift}."];
            }

            $valid[] = [
                'week_start' => $week->key(),
                'user_id' => $userId,
                'name' => $user->name,
                'position' => $r['position'],
                'shift' => $shift,
                'start_date' => ($r['start_date'] ?? '') === '' ? null : (string) $r['start_date'],
                'store_id' => $storeId,
                'days' => $days,
            ];
        }

        $pendingAssignments = collect($pending)->flatMap(fn ($p) => $p['assignments']);
        $weeks = collect($valid)->pluck('week_start')->merge($pendingAssignments->pluck('week_start'))->unique()->sort()->values();
        $missing = [];
        foreach ($weeks as $w) {
            $covered = collect($valid)->where('week_start', $w)->pluck('store_id')
                ->merge($pendingAssignments->where('week_start', $w)->pluck('store_id'))->unique();
            foreach (array_diff($this->stores->forWeek(Week::parse($w)), $covered->all()) as $s) {
                $missing[] = ['week_start' => $w, 'store_id' => $s, 'message' => "Nobody in store {$s} in week {$w}."];
            }
        }

        $changes = $this->diff($weeks->all(), $valid);
        $ok = $errors === [];
        $saved = false;

        if ($ok && !$dryRun && ($valid !== [] || $pending !== [])) {
            DB::transaction(function () use ($weeks, $valid, $changes, $pending) {
                IncAssignment::query()->whereIn('week_start', $weeks)->delete();
                foreach ($valid as $v) {
                    IncAssignment::create(array_intersect_key($v, array_flip(['user_id', 'week_start', 'store_id', 'days'])));
                }
                foreach (collect($valid)->keyBy('user_id') as $v) {
                    $person = IncPerson::query()->firstOrNew(['user_id' => $v['user_id']]);
                    $person->fill([
                        'name' => $v['name'],
                        'position' => $v['position'],
                        'shift' => $v['shift'] ?? $person->shift,
                        'start_date' => $v['start_date'] ?? $person->start_date,
                        'active' => true,
                    ])->save();
                    $this->publishPerson($person);
                }
                foreach ($changes as $c) {
                    $this->audit->log('assignment', $c['week_start'] . '|' . $c['user_id'], 'store_id', $c['before'], $c['after'], 'file import');
                }
                $this->savePending($weeks->all(), $pending);
            });
            $saved = true;
        }

        return [
            'ok' => $ok,
            'saved' => $saved,
            'rows' => count($rows),
            'valid_rows' => count($valid),
            'errors' => $errors,
            'pending' => $pendingRows,
            'warnings' => $warnings,
            'missing' => $missing,
            'changes' => $changes,
        ];
    }

    /** The file replaces its weeks for pending people too: drop those weeks, then add the file's. */
    private function savePending(array $weeks, array $pending): void
    {
        foreach (IncPendingPerson::query()->get() as $p) {
            $left = array_values(array_filter($p->assignments ?? [], fn ($a) => !in_array($a['week_start'], $weeks, true)));
            if ($left !== $p->assignments) {
                $left === [] && !isset($pending[$p->match_key]) ? $p->delete() : $p->update(['assignments' => $left]);
            }
        }
        foreach ($pending as $key => $data) {
            $p = IncPendingPerson::query()->firstOrNew(['match_key' => $key]);
            $isNew = !$p->exists;
            $p->fill([
                'name' => $data['name'],
                'email' => $data['email'] ?? $p->email,
                'given_user_id' => $data['given_user_id'] ?? $p->given_user_id,
                'position' => $data['position'],
                'shift' => $data['shift'] ?? $p->shift,
                'start_date' => $data['start_date'] ?? $p->start_date,
                'assignments' => array_values(array_merge($p->exists ? ($p->assignments ?? []) : [], $data['assignments'])),
            ])->save();
            if ($isNew) {
                $this->audit->log('pending_person', $p->id, null, null, $p->name, 'file import: no account');
            }
        }
    }

    public function publishPerson(IncPerson $p): void
    {
        $this->events->publish('data.v1.incentive.person.upserted', [
            'user_id' => (int) $p->user_id,
            'name' => $p->name,
            'position' => $p->position,
            'shift' => $p->shift,
            'start_date' => $p->start_date,
            'active' => (bool) $p->active,
        ]);
    }

    /** What re-uploading these weeks changes, per person and week. */
    private function diff(array $weeks, array $valid): array
    {
        $old = IncAssignment::query()->whereIn('week_start', $weeks)->get()
            ->groupBy(fn ($a) => $a->week_start . '|' . $a->user_id)
            ->map(fn ($g) => $g->map(fn ($a) => "{$a->store_id}:{$a->days}")->sort()->implode(', '));
        $new = collect($valid)->groupBy(fn ($v) => $v['week_start'] . '|' . $v['user_id'])
            ->map(fn ($g) => $g->map(fn ($v) => "{$v['store_id']}:{$v['days']}")->sort()->implode(', '));

        $out = [];
        foreach ($old->keys()->merge($new->keys())->unique() as $k) {
            if (($old[$k] ?? null) !== ($new[$k] ?? null)) {
                [$w, $u] = explode('|', $k);
                $out[] = ['week_start' => $w, 'user_id' => (int) $u, 'before' => $old[$k] ?? null, 'after' => $new[$k] ?? null];
            }
        }

        return $out;
    }
}
