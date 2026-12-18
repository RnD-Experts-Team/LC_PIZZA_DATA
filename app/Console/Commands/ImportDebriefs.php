<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\EmployeeDebrief;
use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskProof;
use App\Models\PerfectDay\TaskReportType;
use App\Models\PerfectDay\TaskStep;
use App\Models\PerfectDay\TaskStepResult;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\PerfectDay\TaskTrigger;
use App\Services\PerfectDay\OperationsExportClient;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One-time move of the old employee debriefs into Perfect Day. Idempotent, prints nothing.
 *
 * Every debrief becomes a done "Employee note" report task (occurrence_key `debrief:{id}`): the
 * employee on its employee step, the note on its text step, the files as note attachments, the
 * debrief type as the report type. A call off or no call no show is also sent to OperationsPizza
 * (absences/import, shared secret, 200 rows at a time), which turns it into an absence of the shift
 * it matches. The task is made either way, and a failed call throws. --notes-only skips the
 * OperationsPizza part (a later run without it sends the absences; Operations dedupes them).
 *
 * Needs PerfectDayCatalogSeeder to have run (the "Employee note" template and its types).
 */
class ImportDebriefs extends Command
{
    protected $signature = 'tasks:import-debriefs {--notes-only : make the Employee notes only; send nothing to OperationsPizza (re-run without it once its absences import is live)}';

    protected $description = 'One-time: copy the old employee debriefs into "Employee note" tasks, and call-offs into OperationsPizza (safe to re-run)';

    public const TEMPLATE = 'report-employee-note';

    /** Debrief types Operations records as absences. */
    private const ABSENCE_TYPES = ['call_off', 'no_call_no_show'];

    private const BATCH = 200;

    private TaskTemplate $template;

    /** @var array<string, TaskStep> step slug => step */
    private array $steps;

    /** @var Collection<string, TaskReportType> normalised label => type */
    private Collection $types;

    /** @var array<int, array<string, mixed>> absences waiting to be sent */
    private array $absences = [];

    public function handle(OperationsExportClient $operations): int
    {
        $this->loadCatalog();

        EmployeeDebrief::query()
            ->with(['attachments', 'type'])
            ->chunkById(200, function ($debriefs) use ($operations) {
                $employees = Employee::query()->whereIn('id', $debriefs->pluck('employee_id')->filter()->unique())->get()->keyBy('id');

                foreach ($debriefs as $debrief) {
                    DB::transaction(fn () => $this->importDebrief($debrief, $employees->get($debrief->employee_id)));

                    $this->queueAbsence($debrief);

                    if (count($this->absences) >= self::BATCH) {
                        $this->send($operations);
                    }
                }
            });

        $this->send($operations);

        return self::SUCCESS;
    }

    private function loadCatalog(): void
    {
        $this->template = TaskTemplate::withTrashed()->where('slug', self::TEMPLATE)->first()
            ?? throw new \RuntimeException('The "Employee note" template does not exist: run PerfectDayCatalogSeeder first.');

        $this->steps = TaskStep::query()->where('template_id', $this->template->id)->get()->keyBy('slug')->all();

        foreach (['employee', 'note'] as $slug) {
            isset($this->steps[$slug]) || throw new \RuntimeException("The \"Employee note\" template has no {$slug} step.");
        }

        $this->types = TaskReportType::query()->where('template_id', $this->template->id)->get()->keyBy(fn ($type) => $this->key($type->label));
    }

    private function importDebrief(EmployeeDebrief $debrief, ?Employee $employee): void
    {
        $at = ($debrief->created_at ?? Carbon::parse($debrief->date))->copy()->utc();

        // Unguarded: the old created_at / updated_at are kept.
        $instance = TaskInstance::unguarded(fn () => TaskInstance::query()->firstOrCreate(
            [
                'template_id' => $this->template->id,
                'store_id' => $debrief->store_id,
                'occurrence_key' => 'debrief:'.$debrief->id,
                'assignee_key' => 0,
            ],
            [
                'business_date' => $debrief->date->toDateString(),
                'trigger_id' => TaskTrigger::query()
                    ->where('template_id', $this->template->id)->where('store_id', $debrief->store_id)->where('type', 'report_it')
                    ->orderBy('id')->value('id'),
                'report_type_id' => $this->reportType($debrief)?->id,
                'source_type' => 'report_it',
                'subject_employee_id' => $debrief->employee_id,
                'subject_name' => $employee ? trim("{$employee->first_name} {$employee->last_name}") : null,
                'appears_at' => $at,
                'due_at' => $at,
                'status' => 'done',
                'completed_by_user_id' => $debrief->user_id,
                'completed_at' => $at,
                'created_by_user_id' => $debrief->user_id,
                'created_at' => $at,
                'updated_at' => $at,
            ],
        ));

        if ($debrief->employee_id !== null) {
            $this->result($instance, $debrief, $at, 'employee', ['employee_id' => $debrief->employee_id]);
        }

        $note = $this->result($instance, $debrief, $at, 'note', ['value_text' => $debrief->note]);

        foreach ($debrief->attachments as $file) {
            // Files on a note, not proof: they never count towards a required proof.
            TaskProof::query()->firstOrCreate(
                ['result_id' => $note->id, 'disk' => $file->disk ?: 'public', 'file_path' => $file->file_path],
                [
                    'kind' => TaskProof::KIND_ATTACHMENT,
                    'original_name' => $file->original_name ?: basename($file->file_path),
                    'mime_type' => $file->mime_type ?: 'application/octet-stream',
                    'size' => (int) $file->size,
                ],
            );
        }
    }

    /** @param array<string, mixed> $values */
    private function result(TaskInstance $instance, EmployeeDebrief $debrief, Carbon $at, string $stepSlug, array $values): TaskStepResult
    {
        return TaskStepResult::unguarded(fn () => TaskStepResult::query()->firstOrCreate(
            ['instance_id' => $instance->id, 'step_id' => $this->steps[$stepSlug]->id, 'is_mistaken' => false],
            $values + ['user_id' => (int) $debrief->user_id, 'created_at' => $at, 'updated_at' => $at],
        ));
    }

    /** The type with the debrief type's label or slug ("call_off" is "Call off"); anything else is "Other". */
    private function reportType(EmployeeDebrief $debrief): ?TaskReportType
    {
        $type = $debrief->type;

        return ($type ? ($this->types->get($this->key($type->label)) ?? $this->types->get($this->key($type->slug))) : null)
            ?? $this->types->get('other');
    }

    private function key(string $text): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($text));
    }

    private function queueAbsence(EmployeeDebrief $debrief): void
    {
        $slug = $debrief->type?->slug;

        if (! in_array($slug, self::ABSENCE_TYPES, true) || $debrief->employee_id === null) {
            return;
        }

        $this->absences[] = [
            'debrief_id' => $debrief->id,
            'store_number' => $debrief->store_id,
            'employee_id' => $debrief->employee_id,
            'date' => $debrief->date->toDateString(),
            'type' => $slug,
            'note' => (string) $debrief->note,
            'created_at' => ($debrief->created_at ?? Carbon::parse($debrief->date))->copy()->utc()->toIso8601ZuluString(),
        ];
    }

    private function send(OperationsExportClient $operations): void
    {
        if ($this->option('notes-only')) {
            $this->absences = [];

            return;
        }

        if ($this->absences === []) {
            return;
        }

        $operations->importAbsences($this->absences);
        $this->absences = [];
    }
}
