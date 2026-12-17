<?php

namespace App\Services\Incentives;

use App\Models\Incentives\IncAssignment;
use App\Models\Incentives\IncPendingPerson;
use App\Models\Incentives\IncPerson;
use App\Models\User;
use App\Models\UserStoreRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * People without an account (from the "who worked where" file) and the
 * ready-made weekly file the specialist edits instead of typing ids.
 */
class PendingPeopleService
{
    public function __construct(
        private readonly MonthService $months,
        private readonly AuditLogger $audit,
        private readonly AssignmentImportService $import,
    ) {
    }

    /** Pending people, each with the accounts that look like them (same email or same name). */
    public function list(): array
    {
        return IncPendingPerson::query()->orderBy('name')->get()->map(fn (IncPendingPerson $p) => $p->toArray() + [
            'suggestions' => User::query()
                ->where(fn ($q) => $q->whereRaw('LOWER(name) = ?', [mb_strtolower($p->name)])
                    ->when($p->email, fn ($q) => $q->orWhereRaw('LOWER(email) = ?', [mb_strtolower((string) $p->email)])))
                ->limit(5)->get(['id', 'name', 'email'])->toArray(),
        ])->all();
    }

    /**
     * Link a pending person to an account: their weeks move to inc_assignments
     * and they join inc_people. Weeks in a locked/finalized month stay pending.
     *
     * @return array{person: IncPerson, moved: array, skipped: array}
     */
    public function link(IncPendingPerson $pending, int $userId, string $reason): array
    {
        $user = User::query()->find($userId) ?? throw ValidationException::withMessages(['user_id' => "No dashboard account with id {$userId}."]);

        return DB::transaction(function () use ($pending, $user, $reason) {
            $moved = $skipped = [];
            foreach ($pending->assignments ?? [] as $a) {
                $month = $this->months->forWeek(Week::parse($a['week_start']));
                if ($month && $month->status !== 'open') {
                    $skipped[] = $a + ['message' => "The month {$month->month} is {$month->status}."];
                    continue;
                }
                $exists = IncAssignment::query()->where(['user_id' => $user->id, 'week_start' => $a['week_start'], 'store_id' => $a['store_id']])->exists();
                if ($exists) {
                    $skipped[] = $a + ['message' => 'Already assigned there that week.'];
                    continue;
                }
                IncAssignment::create(['user_id' => $user->id, 'week_start' => $a['week_start'], 'store_id' => $a['store_id'], 'days' => $a['days']]);
                $moved[] = $a;
            }

            $person = IncPerson::query()->firstOrNew(['user_id' => $user->id]);
            $person->fill([
                'name' => $user->name,
                'position' => $pending->position,
                'shift' => $pending->shift ?? $person->shift,
                'start_date' => $pending->start_date ?? $person->start_date,
                'active' => true,
            ])->save();
            $this->import->publishPerson($person);

            $this->audit->log('pending_person', $pending->id, 'user_id', null, $user->id, $reason);
            $closed = array_values(array_filter($skipped, fn ($s) => str_starts_with($s['message'], 'The month')));
            $closed === []
                ? $pending->delete()
                : $pending->update(['assignments' => array_map(fn ($s) => array_diff_key($s, ['message' => 1]), $closed)]);

            return ['person' => $person->fresh(), 'moved' => $moved, 'skipped' => $skipped];
        });
    }

    private static function date(mixed $d): string
    {
        return $d ? substr((string) $d, 0, 10) : '';
    }

    public function remove(IncPendingPerson $pending, string $reason): void
    {
        $this->audit->log('pending_person', $pending->id, null, $pending->name, null, $reason);
        $pending->delete();
    }

    /** Pending people with weeks in these weeks (they block finalizing the month). */
    public function inWeeks(array $weeks): array
    {
        return IncPendingPerson::query()->get()
            ->filter(fn (IncPendingPerson $p) => collect($p->assignments)->contains(fn ($a) => in_array($a['week_start'], $weeks, true)))
            ->pluck('name')->values()->all();
    }

    /**
     * The week's file, ready to edit: the week's own rows if it already has
     * any, else last week's rows moved to this week; plus store managers (by
     * dashboard role) not in it yet, and pending people. Header matches the import.
     * Position (Doubler/Senior), shift and start date live nowhere else, so the
     * file carries them: filled from what we have, edited here when they change.
     */
    public function template(Week $week): string
    {
        $source = IncAssignment::query()->where('week_start', $week->key())->exists()
            ? $week->key()
            : $week->start->subDays(7)->toDateString();
        $people = IncPerson::query()->get()->keyBy('user_id');
        $users = User::query()->get(['id', 'name', 'email'])->keyBy('id');

        $lines = [];
        foreach (IncAssignment::query()->where('week_start', $source)->orderBy('store_id')->orderBy('user_id')->get() as $a) {
            $p = $people[$a->user_id] ?? null;
            $lines[] = [$week->key(), $a->user_id, $users[$a->user_id]->email ?? '', $p->name ?? ($users[$a->user_id]->name ?? ''),
                $p->position ?? 'Store Manager', $p->shift ?? '', $a->store_id, $a->days, self::date($p?->start_date)];
        }
        $listed = collect($lines)->pluck(1)->map(fn ($v) => (int) $v)->all();

        $roles = UserStoreRole::query()->where(['role_name' => config('incentives.store_manager_role'), 'active' => true])
            ->whereNotNull('store_id')->orderBy('store_id')->get();
        foreach ($roles as $r) {
            if (in_array((int) $r->user_id, $listed, true) || !isset($users[$r->user_id])) {
                continue;
            }
            $p = $people[$r->user_id] ?? null;
            $lines[] = [$week->key(), $r->user_id, $users[$r->user_id]->email ?? '', $users[$r->user_id]->name,
                $p->position ?? 'Store Manager', $p->shift ?? '', (string) $r->store_id, 7, self::date($p?->start_date)];
            $listed[] = (int) $r->user_id;
        }

        foreach (IncPendingPerson::query()->orderBy('name')->get() as $p) {
            $last = collect($p->assignments)->where('week_start', $source)->values();
            foreach ($last->isEmpty() ? [null] : $last as $a) {
                $lines[] = [$week->key(), '', $p->email ?? '', $p->name, $p->position, $p->shift ?? '', $a['store_id'] ?? '', $a['days'] ?? 7, self::date($p->start_date)];
            }
        }

        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['week_start', 'user_id', 'email', 'name', 'position', 'shift', 'store_id', 'days', 'start_date']);
        foreach ($lines as $line) {
            fputcsv($out, $line);
        }
        rewind($out);

        return stream_get_contents($out);
    }
}
