<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\PerfectDay\TaskApproval;
use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskStep;
use App\Models\PerfectDay\TaskStepResult;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\PerfectDay\TaskTrigger;
use App\Models\Store;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * One-time move of the old "money owed" forms (the hooks system) into Perfect Day. Idempotent.
 *
 * Every record becomes a "Money owed" report task (occurrence_key `hooks-money-owed:{id}`, source_ref
 * the old form id), one request per store, from --from to today. A record that is already there is
 * left alone, so a decision made here later is never overwritten. The old two approval stages (group
 * manager, then BI) become the one Upper MGMT approval: either "No" rejects, otherwise the last stage
 * that answered approves (BI, else the group manager), and nothing answered waits. Names are matched,
 * never guessed: a name that is not matched exactly once is kept as written (employee) or left empty
 * (users), and printed at the end. A failed call throws, so a later run finishes the job.
 *
 * Needs PerfectDayCatalogSeeder to have run (the "Money owed" template).
 */
class ImportMoneyOwed extends Command
{
    protected $signature = 'tasks:import-money-owed {--from=2020-01-01 : first day to read from the old system}';

    protected $description = 'One-time: copy the old money owed forms into "Money owed" tasks (safe to re-run)';

    public const TEMPLATE = 'report-money-owed';

    public const APPROVAL_ROLE = 'Upper MGMT';

    private const TIMEOUT = 300;

    private TaskTemplate $template;

    /** @var array<string, TaskStep> step slug => step */
    private array $steps;

    /** @var Collection<string, Collection<int, int>> normalised name => user ids */
    private Collection $users;

    /** @var array<string, array<string, array<int, int>>> store number => normalised name => employee ids */
    private array $employees = [];

    /** @var array<string, ?int> store number => its report_it trigger id */
    private array $triggers = [];

    /** @var array<int, string> */
    private array $unmatched = [];

    private int $imported = 0;

    private int $already = 0;

    public function handle(): int
    {
        $this->unmatched = $this->employees = $this->triggers = [];
        $this->imported = $this->already = 0;

        $this->template = TaskTemplate::withTrashed()->where('slug', self::TEMPLATE)->first()
            ?? throw new \RuntimeException('The "Money owed" template does not exist: run PerfectDayCatalogSeeder first.');

        $this->steps = TaskStep::query()->where('template_id', $this->template->id)->get()->keyBy('slug')->all();

        foreach (['employee', 'amount', 'why', 'happened_on'] as $slug) {
            isset($this->steps[$slug]) || throw new \RuntimeException("The \"Money owed\" template has no {$slug} step.");
        }

        $base = rtrim((string) config('services.hooks.base_url'), '/');
        $secret = (string) config('services.hooks.secret_key');
        ($base !== '' && $secret !== '') || throw new \RuntimeException('HOOKS_API_URL and HOOKS_API_URL_HEADER_KEY are not set.');

        $from = Carbon::parse((string) $this->option('from'))->toDateString();
        $to = now()->toDateString();

        $this->users = User::query()->get(['id', 'name'])->groupBy(fn ($user) => $this->normalise($user->name))
            ->map(fn (Collection $group) => $group->pluck('id')->unique()->values());

        foreach (Store::query()->orderBy('store_number')->pluck('store_number') as $store) {
            // One store per request: the answer only carries the store's number suffix, so the store
            // asked for is the store of every record in it.
            $response = Http::withHeaders(['X-Secret-Key' => $secret])->acceptJson()->timeout(self::TIMEOUT)
                ->get("{$base}/reports/wbr/bulk?".http_build_query(['start_date' => $from, 'end_date' => $to]).'&stores[]='.rawurlencode((string) $store))
                ->throw();

            foreach (collect($response->json('stores', []))->flatMap(fn ($entry) => $entry['money_owed'] ?? []) as $record) {
                DB::transaction(fn () => $this->importRecord((string) $store, $record));
            }
        }

        foreach ($this->unmatched as $line) {
            $this->line($line);
            Log::info($line);
        }

        $summary = "money owed: {$this->imported} imported, {$this->already} already there";
        $this->line($summary);
        Log::info($summary);

        return self::SUCCESS;
    }

    /** @param array<string, mixed> $r one money_owed record */
    private function importRecord(string $store, array $r): void
    {
        $key = [
            'template_id' => $this->template->id,
            'store_id' => $store,
            'occurrence_key' => 'hooks-money-owed:'.$r['id'],
            'assignee_key' => 0,
        ];

        if (TaskInstance::query()->where($key)->exists()) {
            $this->already++;

            return;
        }

        $form = (string) ($r['form_id'] ?? $r['id']);
        $at = Carbon::parse($r['created_at'])->utc();
        $updatedAt = filled($r['updated_at'] ?? null) ? Carbon::parse($r['updated_at'])->utc() : $at;
        $expenseDate = filled($r['expense_date'] ?? null) ? Carbon::parse($r['expense_date'])->toDateString() : null;

        $manager = $this->userId($this->text($r, 'store_manager_full_name'));
        if ($manager === null && $this->text($r, 'store_manager_full_name') !== null) {
            $this->unmatched[] = "unmatched store manager \"{$this->text($r, 'store_manager_full_name')}\" at {$store} (form {$form})";
        }

        [$employeeId, $employeeName] = $this->employee($store, $this->text($r, 'employee_full_name'), $form);

        // The two old stages become one decision.
        $group = $this->answer($r['approve'] ?? null);
        $bi = $this->answer($r['bi_approve'] ?? null);

        $decider = null;
        $reason = null;
        if ($group === 'no') {
            $status = 'rejected';
            $decider = ['Group manager', $this->text($r, 'group_manager_full_name'), $this->text($r, 'rejection_reason') ?? $this->text($r, 'notes')];
        } elseif ($bi === 'no') {
            $status = 'rejected';
            $decider = ['BI', $this->text($r, 'bi_full_name'), $this->text($r, 'bi_rejection_reason') ?? $this->text($r, 'bi_notes')];
        } elseif ($bi === 'yes' || $group === 'yes') {
            // Nobody said no: the last stage that acted decided.
            $status = 'done';
            $decider = $bi === 'yes'
                ? ['BI', $this->text($r, 'bi_full_name'), null]
                : ['Group manager', $this->text($r, 'group_manager_full_name'), null];
        } else {
            $status = 'waiting_approval';
        }

        $deciderId = null;
        if ($decider !== null) {
            $deciderId = $this->userId($decider[1]);
            if ($deciderId === null && $decider[1] !== null) {
                $this->unmatched[] = "unmatched approver \"{$decider[1]}\" at {$store} (form {$form})";
            }
            if ($status === 'rejected') {
                $reason = trim("{$decider[0]} {$decider[1]}").': '.($decider[2] ?? '(no reason given)');
            }
        }

        TaskInstance::unguarded(function () use ($key, $r, $store, $form, $at, $updatedAt, $expenseDate, $manager, $employeeId, $employeeName, $status, $decider, $deciderId, $reason) {
            $instance = TaskInstance::query()->create($key + [
                'business_date' => $expenseDate ?? $at->toDateString(),
                'trigger_id' => $this->triggers[$store] ??= TaskTrigger::query()
                    ->where('template_id', $this->template->id)->where('store_id', $store)->where('type', 'report_it')
                    ->orderBy('id')->value('id'),
                'report_type_id' => null,
                'source_type' => 'report_it',
                'source_ref' => $form,
                'note' => $this->summary($r, $form, $manager === null),
                'subject_employee_id' => $employeeId,
                'subject_name' => $employeeName,
                'appears_at' => $at,
                'due_at' => $at,
                'status' => $status,
                'completed_by_user_id' => $manager,
                'completed_at' => $at,
                'created_by_user_id' => $manager,
                'created_at' => $at,
                'updated_at' => $updatedAt,
            ]);

            $values = [
                'employee' => $employeeId !== null ? ['employee_id' => $employeeId] : ($employeeName !== null ? ['value_text' => $employeeName] : null),
                'amount' => ['value_number' => is_numeric($r['expenses_amount'] ?? null) ? $r['expenses_amount'] : null],
                'why' => ['value_text' => $this->text($r, 'expense_description') ?? '(no description)'],
                'happened_on' => $expenseDate !== null ? ['value_date' => $expenseDate] : null,
            ];

            foreach ($values as $slug => $value) {
                if ($value === null) {
                    continue;
                }

                TaskStepResult::query()->create($value + [
                    'instance_id' => $instance->id,
                    'step_id' => $this->steps[$slug]->id,
                    'user_id' => (int) $manager,
                    'is_mistaken' => false,
                    'created_at' => $at,
                    'updated_at' => $at,
                ]);
            }

            $approval = TaskApproval::query()->create([
                'instance_id' => $instance->id,
                'status' => ['done' => TaskApproval::APPROVED, 'rejected' => TaskApproval::REJECTED][$status] ?? TaskApproval::PENDING,
                'requested_at' => $at,
                'decided_by_user_id' => $deciderId,
                'decided_at' => $decider !== null ? $updatedAt : null,
                'reason' => $reason,
                'created_at' => $at,
                'updated_at' => $decider !== null ? $updatedAt : $at,
            ]);
            $approval->roles()->create(['role_name' => self::APPROVAL_ROLE]);
        });

        $this->imported++;
    }

    /**
     * The employee of the store with exactly this name (first + last, or first + middle + last);
     * otherwise the name as written, which the employee step accepts typed.
     *
     * @return array{0: ?int, 1: ?string} employee id, name for the report's subject
     */
    private function employee(string $store, ?string $name, string $form): array
    {
        if ($name === null) {
            return [null, null];
        }

        $this->employees[$store] ??= (function () use ($store) {
            $byName = [];
            foreach (Employee::query()->where('store_id', $store)->get(['id', 'first_name', 'middle_name', 'last_name']) as $employee) {
                foreach ([[$employee->first_name, $employee->last_name], [$employee->first_name, $employee->middle_name, $employee->last_name]] as $parts) {
                    $byName[$this->normalise(implode(' ', array_filter($parts, 'filled')))][$employee->id] = $employee->id;
                }
            }

            return $byName;
        })();

        $ids = array_values($this->employees[$store][$this->normalise($name)] ?? []);

        if (count($ids) === 1) {
            $employee = Employee::query()->find($ids[0]);

            return [$employee->id, trim("{$employee->first_name} {$employee->last_name}")];
        }

        $this->unmatched[] = ($ids === [] ? 'unmatched' : 'ambiguous')." employee \"{$name}\" at {$store} (form {$form})";

        return [null, $name];
    }

    /** The one user with this name, else null. */
    private function userId(?string $name): ?int
    {
        $ids = $name === null ? null : $this->users->get($this->normalise($name));

        return $ids?->count() === 1 ? $ids->first() : null;
    }

    /** Everything the old form held that nothing else here does. */
    private function summary(array $r, string $form, bool $withManager): string
    {
        $parts = ["Old money owed form {$form}."];

        if ($withManager && ($manager = $this->text($r, 'store_manager_full_name')) !== null) {
            $parts[] = "Reported by: {$manager}.";
        }

        if (($consulted = $this->text($r, 'manager_consulted_full_name')) !== null) {
            $parts[] = "Manager consulted: {$consulted}.";
        }

        foreach ([
            ['Group manager', 'group_manager_full_name', 'approve', 'notes', 'rejection_reason'],
            ['BI', 'bi_full_name', 'bi_approve', 'bi_notes', 'bi_rejection_reason'],
        ] as [$label, $name, $approve, $notes, $reason]) {
            $answer = $this->answer($r[$approve] ?? null);
            $name = $this->text($r, $name);
            $notes = $this->text($r, $notes);
            $reason = $this->text($r, $reason);

            if ($name === null && $answer === null && $notes === null && $reason === null) {
                continue;
            }

            $text = ($name !== null ? "{$name}: " : '').($answer === null ? 'not answered' : ucfirst($answer));
            $text .= $notes !== null ? ", notes {$notes}" : '';
            $text .= $reason !== null ? ", reason {$reason}" : '';
            $parts[] = "{$label}: {$text}.";
        }

        return implode(' ', $parts);
    }

    /** "yes" / "no" for the old Yes / No, null for anything else. */
    private function answer(mixed $value): ?string
    {
        $value = strtolower(trim((string) $value));

        return in_array($value, ['yes', 'no'], true) ? $value : null;
    }

    /** @param array<string, mixed> $r */
    private function text(array $r, string $field): ?string
    {
        $value = trim((string) ($r[$field] ?? ''));

        return $value === '' ? null : $value;
    }

    /** Lower case, one space between the words. */
    private function normalise(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name)));
    }
}
