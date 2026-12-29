<?php

namespace App\Services\PerfectDay;

use App\Jobs\PublishOutboxEventJob;
use App\Models\PerfectDay\StoreCashSetting;
use App\Models\PerfectDay\TaskApproval;
use App\Models\PerfectDay\TaskHelpItem;
use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskProof;
use App\Models\PerfectDay\TaskResultItem;
use App\Models\PerfectDay\TaskStep;
use App\Models\PerfectDay\TaskStepChoice;
use App\Models\PerfectDay\TaskStepResult;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\PerfectDay\TaskTrigger;
use App\Models\Dough_SauceIngredient;
use App\Models\Employee;
use App\Models\HnrPlusItem;
use App\Models\Store;
use App\Models\User;
use App\Services\DataEvents\DataEventFactory;
use App\Services\DataEvents\DataOutboxService;
use App\Services\DoughSauce\DoughSaucePlanService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * The one helper of the Perfect Day API: the TaskInstance response shape, saving
 * a step result (supersede, proofs, checks), follow-ups and completion checks.
 * Everything else lives in the controllers.
 */
class TaskInstanceService
{
    /** The ingredient that is pressed ahead, and how much of the day's need should be pressed at the checklist. */
    private const PRESSED_DOUGH = 'dough_18oz';

    private const PRESSED_NOW_PERCENT = 80;

    public const DEFAULT_TIMEZONE = 'America/New_York';

    /** What a proof or a help file may be. No SVG (it runs script when opened). */
    public const UPLOAD_MIME_TYPES = [
        'image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif',
        'video/mp4', 'video/webm', 'video/quicktime', 'application/pdf',
    ];

    /** "store|date" => ingredient key => projected usage (memo for one request). @var array<string, array<string, ?float>> */
    private array $projections = [];

    /** store => the HNR+ items rows (memo for one request). @var array<string, array<int, array<string, mixed>>> */
    private array $hnrItems = [];

    /** store => the shifts a shift step can pick (memo for one request). @var array<string, array<int, array<string, mixed>>> */
    private array $shiftOptions = [];

    public function storeTimezone(string $storeNumber): string
    {
        return Store::query()->where('store_number', $storeNumber)->value('timezone') ?: self::DEFAULT_TIMEZONE;
    }

    // ─── Response shapes ──────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function cashSettings(string $storeId): array
    {
        return $this->cashSettingsFrom($storeId, StoreCashSetting::query()->where('store_id', $storeId)->first());
    }

    /** The row's values, or the defaults when the store has none yet. @return array<string, mixed> */
    public function cashSettingsFrom(string $storeId, ?StoreCashSetting $row): array
    {
        return [
            'store_id' => $storeId,
            'safe_fund_amount' => $row?->safe_fund_amount !== null ? (float) $row->safe_fund_amount : null,
            'register_float' => $row ? (float) $row->register_float : 50.0,
            'over_short_tolerance' => $row ? (float) $row->over_short_tolerance : 5.0,
            'deposit_weekday' => $row?->deposit_weekday,
            'bank_name' => $row?->bank_name,
            'bank_account_ending' => $row?->bank_account_ending,
        ];
    }

    /** @return array{id: int, kind: string, label: string, url: ?string, step_id: ?int} */
    public function help(TaskHelpItem $help): array
    {
        return [
            'id' => $help->id,
            'kind' => $help->kind,
            'label' => $help->label,
            'url' => $help->file_path ? $this->fileUrl($help->disk ?: 'public', $help->file_path) : $help->url,
            'step_id' => $help->step_id,
        ];
    }

    /** @return array<string, mixed> */
    public function present(TaskInstance $instance, bool $withSteps = true): array
    {
        return $this->presentMany(new EloquentCollection([$instance]), $withSteps)[0];
    }

    /** @return array<int, array<string, mixed>> */
    public function presentMany(EloquentCollection $instances, bool $withSteps = true): array
    {
        $instances->load([
            'template.helpItems',
            'template.roles' => fn ($q) => $q->orderBy('id'),
            'completedBy', 'createdBy', 'skippedBy', 'cancelledBy', 'leftBy', 'assignedUser', 'files', 'reportType', 'approval.decidedBy', 'approval.roles',
        ]);

        if ($withSteps) {
            $instances->load([
                'steps.choices',
                'steps.helpItems',
                'steps.items',
                'results' => fn ($q) => $q->current()->with(['proofs', 'attachments', 'user', 'items']),
            ]);
        }

        $contexts = $this->cashContexts($instances);
        $changes = $withSteps ? $this->changeCounts($instances) : [];
        $exceptions = $this->exceptionLinks($instances);

        return $instances
            ->map(fn (TaskInstance $i) => $this->instancePayload($i, $withSteps, $contexts[$i->id] ?? null, $changes) + $exceptions($i))
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private function instancePayload(TaskInstance $i, bool $withSteps, ?array $context, array $changes): array
    {
        $t = $i->template;

        $payload = [
            'id' => $i->id,
            'template' => [
                'id' => $t->id,
                'name' => $t->name,
                'slug' => $t->slug,
                'category' => $t->category,
                'icon' => $t->icon,
                'description' => $t->description,
                'tip' => $t->tip,
                'fill_mode' => $t->fill_mode,
                'roles' => $t->roles->pluck('role_name')->all(),
                'help' => $t->helpItems->map(fn ($h) => $this->help($h))->all(),
            ],
            'store_id' => $i->store_id,
            'business_date' => $i->business_date->toDateString(),
            'source_type' => $i->source_type,
            'source_ref' => $i->source_ref,
            'note' => $i->note,
            // "Leave a task": what to do, and who left it for whom (left_for null = the whole store).
            'title' => $i->title,
            'details' => $i->details,
            'left_by' => $i->leftBy ? ['id' => $i->leftBy->id, 'name' => $i->leftBy->name] : null,
            'left_for' => $i->left_by_user_id !== null && $i->assignedUser ? ['id' => $i->assignedUser->id, 'name' => $i->assignedUser->name] : null,
            'files' => $i->files->map(fn ($f) => $this->help($f))->all(),
            // "Yesterday's number missed its limit": the number, the limit and the day it is about.
            'limit_check' => $i->limit_metric === null ? null : [
                'metric' => $i->limit_metric,
                'label' => TriggerMetrics::label($i->limit_metric),
                'unit' => TriggerMetrics::unit($i->limit_metric),
                'business_date' => $i->source_ref,
                'value' => $i->limit_actual,
                'comparison' => $i->limit_comparison,
                'limit' => $i->limit_value,
            ],
            'subject_employee_id' => $i->subject_employee_id,
            'subject_name' => $i->subject_name,
            'parent_instance_id' => $i->parent_instance_id,
            'appears_at' => $this->iso($i->appears_at),
            'due_at' => $this->iso($i->due_at),
            'late_at' => $this->iso($i->late_at),
            'status' => $i->status,
            'skip_reason' => $i->skip_reason,
            'snoozed_until' => $this->iso($i->snoozed_until),
            'completed_at' => $this->iso($i->completed_at),
            'completed_by' => $i->completedBy ? ['id' => $i->completedBy->id, 'name' => $i->completedBy->name] : null,
            'was_late' => $i->late_at !== null && $i->completed_at !== null && $i->completed_at->gt($i->late_at),
            'created_by' => $i->createdBy ? ['id' => $i->createdBy->id, 'name' => $i->createdBy->name] : null,
            'skipped_by' => $i->skippedBy ? ['id' => $i->skippedBy->id, 'name' => $i->skippedBy->name] : null,
            'cancelled_at' => $this->iso($i->cancelled_at),
            'cancelled_by' => $i->cancelledBy ? ['id' => $i->cancelledBy->id, 'name' => $i->cancelledBy->name] : null,
            // Why the system cancelled it (a call-off, a no-show, a removed shift); null when a person did.
            'cancel_reason' => $i->cancel_reason,
            'report_type' => $i->reportType ? ['id' => $i->reportType->id, 'label' => $i->reportType->label] : null,
            'approval' => $i->approval ? [
                'status' => $i->approval->status,
                'role_names' => $i->approval->roles->pluck('role_name')->all(),
                'requested_at' => $this->iso($i->approval->requested_at),
                'decided_by' => $i->approval->decidedBy ? ['id' => $i->approval->decidedBy->id, 'name' => $i->approval->decidedBy->name] : null,
                'decided_at' => $this->iso($i->approval->decided_at),
                'reason' => $i->approval->reason,
            ] : null,
            'assigned_user_id' => $i->assigned_user_id,
            'context' => $context,
        ];

        if ($withSteps) {
            // Oldest first, so keyBy keeps the newest current result of a step.
            $results = $i->results->sortBy('id')->keyBy('step_id');

            $payload['steps'] = $i->steps->map(fn (TaskStep $s) => [
                'id' => $s->id,
                'position' => $s->position,
                'slug' => $s->slug,
                'title' => $s->title,
                'tip' => $s->tip,
                'answer_type' => $s->answer_type,
                'answer_required' => $s->answer_required,
                'proof_type' => $s->proof_type,
                'proof_required' => $s->proof_required,
                'proof_multiple' => $s->proof_multiple,
                'camera_tile' => $s->camera_tile,
                // camera_tile all: the screens that each need a screenshot (a closed task: the ones it has).
                'screens' => $s->camera_tile === 'all' ? $this->stepScreens($i, $results->get($s->id)) : [],
                'check_type' => $s->check_type,
                'check_percent' => $s->check_percent,
                'item_source' => $s->item_source,
                'item_value_label' => $s->item_value_label,
                'item_second_label' => $s->item_second_label,
                'item_flag_rule' => $s->item_flag_rule,
                // Asked only when this yes/no step is answered Yes (null: always asked).
                'only_if_yes_step_id' => $s->only_if_yes_step_id,
                // The rows to fill (none for a free list, where the person adds them), with the expected value.
                'items' => $s->answer_type === 'item_list' ? $this->itemRows($i, $s) : [],
                // A shift step: the shifts that can be picked (open tasks only; a closed one shows its answer).
                'shift_options' => $s->answer_type === 'shift' && $i->status === 'open' ? $this->shiftOptions($i) : [],
                'choices' => $s->choices->map(fn (TaskStepChoice $c) => [
                    'id' => $c->id,
                    'label' => $c->label,
                    'action' => $c->action,
                    'opens_follow_up' => $c->follow_up_template_id !== null,
                ])->all(),
                'help' => $s->helpItems->map(fn ($h) => $this->help($h))->all(),
                'result' => ($r = $results->get($s->id)) ? $this->resultPayload($r, $s) : null,
                // How many times the answer was replaced after it was first saved.
                'changes' => $changes[$i->id.'|'.$s->id] ?? 0,
            ])->all();
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    private function resultPayload(TaskStepResult $r, ?TaskStep $step = null): array
    {
        $items = $r->relationLoaded('items') ? $r->items : collect();

        return [
            'id' => $r->id,
            'value_text' => $r->value_text,
            'value_number' => $r->value_number !== null ? (float) $r->value_number : null,
            'value_boolean' => $r->value_boolean,
            'value_date' => $r->value_date?->toDateString(),
            'items' => $items->map(fn (TaskResultItem $item) => [
                'id' => $item->id,
                'step_item_id' => $item->step_item_id,
                'ref_key' => $item->ref_key,
                'label' => $item->label,
                'unit' => $item->unit,
                'expected' => $item->expected !== null ? (float) $item->expected : null,
                'value' => $item->value !== null ? (float) $item->value : null,
                'second_value' => $item->second_value !== null ? (float) $item->second_value : null,
                'second_expected' => $item->second_expected !== null ? (float) $item->second_expected : null,
                'resolved' => $item->resolved,
                'note' => $item->note,
                'flagged' => $item->flagged,
                // Why the row is flagged: the step's item_flag_rule, null when it is not.
                'flag_reason' => $item->flagged ? $step?->item_flag_rule : null,
                // second − first (a recount pair): computed, never stored.
                'difference' => $item->value !== null && $item->second_value !== null ? round((float) $item->second_value - (float) $item->value, 4) : null,
            ])->values()->all(),
            ...$this->targetPayload($step, $items, $r),
            'choice_id' => $r->choice_id,
            'employee_id' => $r->employee_id,
            'note' => $r->note,
            'check_passed' => $r->check_passed,
            'user' => $r->user ? ['id' => $r->user->id, 'name' => $r->user->name] : null,
            'updated_at' => $this->iso($r->updated_at),
            'proofs' => $r->proofs->map(fn ($p) => [
                'id' => $p->id,
                'kind' => $p->kind,
                'camera_tile' => $p->camera_tile,
                'url' => $this->fileUrl($p->disk, $p->file_path),
                'mime_type' => $p->mime_type,
                'captured_at' => $this->iso($p->captured_at),
            ])->all(),
            // Files attached to the note. Not proof: they never satisfy or block a required proof.
            'attachments' => $r->attachments->map(fn ($a) => [
                'id' => $a->id,
                'url' => $this->fileUrl($a->disk, $a->file_path),
                'mime_type' => $a->mime_type,
                'original_name' => $a->original_name,
            ])->all(),
        ];
    }

    /** "instance|step" => how many superseded (mistaken) results the step has. @return array<string, int> */
    private function changeCounts(EloquentCollection $instances): array
    {
        // A "change" is a correction of the answer itself: a replaced version whose answer differs from
        // the version that replaced it. Save-as-you-go also supersedes when a proof, attachment or note is
        // added, and those must not read as "Changed 2×" to an overseer.
        $results = TaskStepResult::query()
            ->whereIn('instance_id', $instances->pluck('id'))
            ->get(['id', 'instance_id', 'step_id', 'corrected_from_id', 'value_text', 'value_number', 'value_boolean', 'value_date', 'choice_id', 'employee_id']);
        $byId = $results->keyBy('id');
        // An item list's answer is its rows' numbers and resolved marks (not their notes).
        $rows = TaskResultItem::query()->whereIn('result_id', $results->pluck('id'))->orderBy('id')->get()->groupBy('result_id')
            ->map(fn ($items) => $items->map(fn (TaskResultItem $i) => [$i->label, (float) $i->value, (float) $i->second_value, $i->resolved])->values()->all());
        $answer = fn (TaskStepResult $r): array => [
            $r->value_text, $r->value_number === null ? null : (float) $r->value_number,
            $r->value_boolean, $r->value_date?->toDateString(), $r->choice_id, $r->employee_id, $rows->get($r->id, []),
        ];

        return $results
            ->filter(fn (TaskStepResult $r) => $r->corrected_from_id !== null
                && $byId->has($r->corrected_from_id)
                && $answer($byId->get($r->corrected_from_id)) !== $answer($r))
            ->countBy(fn (TaskStepResult $r) => $r->instance_id.'|'.$r->step_id)
            ->all();
    }

    /**
     * Every saved version of one step's answer, newest first: the current one and the replaced ones.
     *
     * @return array<int, array<string, mixed>>
     */
    public function stepVersions(TaskInstance $instance, TaskStep $step): array
    {
        return TaskStepResult::query()
            ->where('instance_id', $instance->id)
            ->where('step_id', $step->id)
            ->with(['proofs', 'attachments', 'user', 'items'])
            ->orderByDesc('id')
            ->get()
            ->map(fn (TaskStepResult $r) => $this->resultPayload($r, $step) + [
                'superseded_at' => $this->iso($r->superseded_at),
                'is_mistaken' => $r->is_mistaken,
                'corrected_from_id' => $r->corrected_from_id,
            ])
            ->all();
    }

    /**
     * Yesterday's POS cash and over/short plus the store's cash settings, for
     * templates in the cash category. @return array<int, array<string, mixed>>
     */
    private function cashContexts(EloquentCollection $instances): array
    {
        $cash = $instances->filter(fn (TaskInstance $i) => $i->template?->category === 'cash');

        if ($cash->isEmpty()) {
            return [];
        }

        $summaries = $this->summaries(
            $cash->pluck('store_id')->unique()->all(),
            $cash->map(fn (TaskInstance $i) => $this->previousDay($i))->unique()->all(),
        );

        $settings = [];
        $out = [];

        foreach ($cash as $i) {
            $summary = $summaries->get($i->store_id.'|'.$this->previousDay($i));
            $s = $settings[$i->store_id] ??= $this->cashSettings($i->store_id);

            $out[$i->id] = [
                'cash_sales' => $summary?->cash_sales !== null ? (float) $summary->cash_sales : null,
                'over_short' => $summary?->over_short !== null ? (float) $summary->over_short : null,
                'register_float' => $s['register_float'],
                'safe_fund_amount' => $s['safe_fund_amount'],
                'bank_name' => $s['bank_name'],
                'bank_account_ending' => $s['bank_account_ending'],
            ];
        }

        return $out;
    }

    /** "store|date" => the daily_store_summary row. @param array<int, string> $stores @param array<int, string> $dates */
    private function summaries(array $stores, array $dates): Collection
    {
        return DB::connection('aggregation')->table('daily_store_summary')
            ->whereIn('franchise_store', $stores)
            ->whereIn('business_date', $dates)
            ->get(['franchise_store', 'business_date', 'cash_sales', 'over_short'])
            ->keyBy(fn ($r) => $r->franchise_store.'|'.Carbon::parse($r->business_date)->toDateString());
    }

    private function previousDay(TaskInstance $i): string
    {
        return $i->business_date->copy()->subDay()->toDateString();
    }

    /** Always absolute, even when the disk is configured with a relative /storage url. */
    private function fileUrl(string $disk, string $path): string
    {
        $url = Storage::disk($disk)->url($path);

        return preg_match('#^https?://#', $url) ? $url : url($url);
    }

    private function iso(?Carbon $date): ?string
    {
        return $date?->copy()->utc()->toIso8601ZuluString();
    }

    // ─── Saving a step result ─────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data  validated SaveStepResultRequest
     * @param  array<int, UploadedFile>  $files  new proofs
     * @param  array<int, UploadedFile>  $attachments  new files attached to the note (not proof)
     * @return array{action: ?string, follow_up_id: ?int}
     */
    public function saveStepResult(TaskInstance $instance, TaskStep $step, int $userId, array $data, array $files, array $attachments = []): array
    {
        $choice = null;

        if ($step->answer_type === 'choice' && ! empty($data['choice_id'])) {
            $choice = $step->choices()->find($data['choice_id']);

            if (! $choice) {
                throw ValidationException::withMessages(['choice_id' => ['This choice does not belong to the step.']]);
            }
        }

        $values = $this->valueColumns($step, $data, $choice);
        $note = $data['note'] ?? null;
        // null: the list was not sent (an existing answer keeps its rows); an array: the whole new list.
        $items = $step->answer_type === 'item_list' && array_key_exists('items', $data) ? $this->buildItems($instance, $step, (array) $data['items']) : null;
        $checkPassed = $step->check_type === 'percent_of_target'
            ? $this->percentCheck($step, $instance, $items ?? $this->currentItems($instance, $step))
            : $this->runCheck($step, $instance, $values['value_number']);

        if ($checkPassed === false && blank($note)) {
            throw ValidationException::withMessages(['note' => ['note_required']]);
        }

        if ($files !== [] && $step->proof_type === 'none') {
            throw ValidationException::withMessages(['proofs' => ['This step takes no proof.']]);
        }

        $this->assertProofFilesFit($step, $files);

        return DB::transaction(function () use ($instance, $step, $userId, $data, $files, $attachments, $choice, $values, $note, $checkPassed, $items) {
            $current = TaskStepResult::query()
                ->where('instance_id', $instance->id)
                ->where('step_id', $step->id)
                ->current()
                ->with(['proofs', 'attachments', 'items'])
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            $items ??= $current ? $this->itemArrays($current->items) : [];

            $attributes = $values + ['user_id' => $userId, 'note' => $note, 'check_passed' => $checkPassed];

            // Explicit proof input (new files, keep_proof_ids or proofs_replace) is authoritative, so
            // proofs_replace with nothing else removes them all; without any of them the old proofs stay.
            $hasProofInput = $files !== []
                || array_key_exists('keep_proof_ids', $data)
                || filter_var($data['proofs_replace'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $oldProofs = $current ? $current->proofs : collect();
            $kept = $hasProofInput
                ? $oldProofs->whereIn('id', array_map('intval', $data['keep_proof_ids'] ?? []))
                : $oldProofs;

            if (! $step->proof_multiple && $step->camera_tile !== 'all' && $kept->count() + count($files) > 1) {
                throw ValidationException::withMessages(['proofs' => ['This step takes a single proof.']]);
            }

            // Note attachments follow the same rules as proofs (keep list, replace marker, supersede) but are not proof.
            $hasAttachmentInput = $attachments !== []
                || array_key_exists('keep_attachment_ids', $data)
                || filter_var($data['attachments_replace'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $oldAttachments = $current ? $current->attachments : collect();
            $keptAttachments = $hasAttachmentInput
                ? $oldAttachments->whereIn('id', array_map('intval', $data['keep_attachment_ids'] ?? []))
                : $oldAttachments;

            if (! $current) {
                $result = TaskStepResult::create($attributes + ['instance_id' => $instance->id, 'step_id' => $step->id, 'is_mistaken' => false]);
            } elseif ($this->unchanged($current, $values, $attributes, $kept, $files, $keptAttachments, $attachments)
                && $this->itemArrays($current->items) === $items) {
                // Nothing changed: only updated_at moves, so no history is lost.
                $current->touch();
                $result = $current;
            } else {
                // Any change to the answer, the note or the proofs supersedes the old result; its proofs stay on it.
                $current->update(['is_mistaken' => true, 'superseded_at' => now()]);
                $result = TaskStepResult::create($attributes + [
                    'instance_id' => $instance->id,
                    'step_id' => $step->id,
                    'is_mistaken' => false,
                    'corrected_from_id' => $current->id,
                ]);
                // Same stored files, no re-upload.
                $result->files()->createMany($kept->concat($keptAttachments)->map(fn ($p) => $p->only([
                    'kind', 'camera_tile', 'disk', 'file_path', 'original_name', 'mime_type', 'size', 'captured_at',
                ]))->all());
            }

            if ($result->id !== $current?->id) {
                $this->storeProofs($result, $instance, $step, $files, $data);
                $this->storeAttachments($result, $instance, $attachments);
                $result->items()->createMany($items);
            }

            $exception = $this->syncException($instance, $step, $userId, $items, $checkPassed);

            $previousChoiceId = $current?->choice_id;

            if ($previousChoiceId !== null && $previousChoiceId !== $values['choice_id']) {
                $this->cancelFollowUp($instance, $previousChoiceId);
            }

            $followUp = $choice?->follow_up_template_id ? $this->openFollowUp($instance, $choice, $userId) : null;

            $this->syncReportSubject($instance, $step, $values);
            $this->syncReportShift($instance, $step, $values);

            return [
                // Only when the choice is new, so re-saving a note never repeats the action.
                'action' => $choice && $choice->id !== $previousChoiceId ? $choice->action : null,
                'follow_up_id' => $followUp?->id,
                // The exception this step has after the save: opened, still open, or cancelled because nothing is wrong now.
                'exception' => $exception ? ['id' => $exception->id, 'status' => $exception->status] : null,
            ];
        });
    }

    /**
     * A report is about the employee its first `employee` step names: the typed name of someone
     * not in the list counts too. Saving that step again (or clearing it) moves the subject.
     *
     * @param  array{employee_id: ?int, value_text: ?string}  $values
     */
    private function syncReportSubject(TaskInstance $instance, TaskStep $step, array $values): void
    {
        if ($instance->source_type !== 'report_it' || ! in_array($step->answer_type, ['employee', 'text'], true)) {
            return;
        }

        $steps = TaskStep::query()->where('template_id', $step->template_id)->orderBy('position')->get(['id', 'answer_type']);
        $firstEmployee = $steps->firstWhere('answer_type', 'employee');

        if ($step->answer_type === 'employee') {
            if ($firstEmployee?->id !== $step->id) {
                return;
            }

            $employee = $values['employee_id'] !== null ? Employee::query()->find($values['employee_id']) : null;

            $instance->update([
                'subject_employee_id' => $values['employee_id'],
                'subject_name' => $employee ? trim("{$employee->first_name} {$employee->last_name}") : $values['value_text'],
            ]);

            return;
        }

        // A report about no employee is about what its first step names (the item, the equipment, the vendor),
        // which its follow-ups carry along (an item to turn back on).
        if ($firstEmployee === null && $steps->first()?->id === $step->id) {
            $instance->update(['subject_name' => $values['value_text'] !== null ? mb_substr(trim($values['value_text']), 0, 255) : null]);
        }
    }

    /**
     * A report about a shift (an employee called off or did not show) acts on that shift: its shift
     * step sets the report's source_ref to the assignment id, which is what a call-off or no-show
     * choice hands to OperationsPizza, the same as on the shift tasks.
     *
     * @param  array{value_text: ?string}  $values
     */
    private function syncReportShift(TaskInstance $instance, TaskStep $step, array $values): void
    {
        if ($instance->source_type === 'report_it' && $step->answer_type === 'shift') {
            $instance->update(['source_ref' => $values['value_text']]);
        }
    }

    /**
     * The shifts a shift step can pick at this store: the published shifts of the store-local today and
     * tomorrow that are still assigned, from OperationsPizza. Empty when the feed cannot be read.
     *
     * @return array<int, array{assignment_id: string, employee_id: ?int, employee_name: ?string, position: ?string, starts_at: ?string, ends_at: ?string}>
     */
    public function shiftOptions(TaskInstance $instance): array
    {
        return $this->shiftOptions[$instance->store_id] ??= (function () use ($instance) {
            $zone = $this->storeTimezone($instance->store_id);
            $from = now($zone)->startOfDay();

            try {
                $rows = app(OperationsExportClient::class)->shifts($from->copy()->utc(), $from->copy()->addDays(2)->utc());
            } catch (\Throwable $e) {
                report($e);

                return [];
            }

            return collect($rows)
                ->filter(fn ($row) => ($row['store_number'] ?? null) === $instance->store_id && ($row['assignment_status'] ?? null) === 'assigned')
                ->sortBy('starts_at_utc')
                ->map(fn ($row) => [
                    'assignment_id' => (string) $row['assignment_id'],
                    'employee_id' => isset($row['employee_id']) ? (int) $row['employee_id'] : null,
                    'employee_name' => $row['employee_name'] ?? null,
                    'position' => $row['position'] ?? null,
                    'starts_at' => $row['starts_at_utc'] ?? null,
                    'ends_at' => $row['ends_at_utc'] ?? null,
                ])->values()->all();
        })();
    }

    /** @return array{value_text: ?string, value_number: ?float, value_boolean: ?bool, value_date: ?string, choice_id: ?int, employee_id: ?int} */
    private function valueColumns(TaskStep $step, array $data, ?TaskStepChoice $choice): array
    {
        $columns = ['value_text' => null, 'value_number' => null, 'value_boolean' => null, 'value_date' => null, 'choice_id' => null, 'employee_id' => null];
        $value = $data['value'] ?? null;

        switch ($step->answer_type) {
            case 'boolean':
                if ($value !== null) {
                    $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                    $bool !== null || throw ValidationException::withMessages(['value' => ['value must be 1 or 0.']]);
                    $columns['value_boolean'] = $bool;
                }
                break;
            case 'number':
            case 'money':
            case 'decimal':
                if ($value !== null) {
                    is_numeric($value) || throw ValidationException::withMessages(['value' => ['value must be numeric.']]);
                    $columns['value_number'] = (float) $value;
                }
                break;
            case 'rating':
                // A whole number from 1 to 5 (the dashboard draws stars).
                if ($value !== null && $value !== '') {
                    filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]) !== false
                        || throw ValidationException::withMessages(['value' => ['The rating must be a whole number from 1 to 5.']]);
                    $columns['value_number'] = (int) $value;
                }
                break;
            case 'text':
                $columns['value_text'] = $value !== null ? (string) $value : null;
                break;
            case 'store':
                // Another store, by store number.
                if ($value !== null && $value !== '') {
                    Store::query()->where('store_number', (string) $value)->exists()
                        || throw ValidationException::withMessages(['value' => ['This store does not exist.']]);
                    $columns['value_text'] = (string) $value;
                }
                break;
            case 'shift':
                // An OperationsPizza shift assignment of the store, by its id.
                if ($value !== null && $value !== '') {
                    ctype_digit((string) $value) || throw ValidationException::withMessages(['value' => ['value must be a shift assignment id.']]);
                    $columns['value_text'] = (string) $value;
                }
                break;
            case 'date':
                if ($value !== null && $value !== '') {
                    $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value);
                    $date && $date->format('Y-m-d') === (string) $value || throw ValidationException::withMessages(['value' => ['value must be a date (YYYY-MM-DD).']]);
                    $columns['value_date'] = (string) $value;
                }
                break;
            case 'choice':
                $columns['choice_id'] = $choice?->id;
                break;
            case 'employee':
                if (isset($data['employee_id'])) {
                    $columns['employee_id'] = (int) $data['employee_id'];
                } elseif ($value !== null && trim((string) $value) !== '') {
                    // A name typed by hand, for someone who is not in the employee list.
                    $columns['value_text'] = trim((string) $value);
                }
                break;
        }

        return $columns;
    }

    /**
     * True only when saving again would change nothing but updated_at: same answer,
     * same note, same user, no new file and the same proofs and attachments kept.
     *
     * @param  array<string, mixed>  $attributes  the values plus user_id, note, check_passed
     * @param  Collection<int, \App\Models\PerfectDay\TaskProof>  $kept  the proofs that stay
     * @param  Collection<int, \App\Models\PerfectDay\TaskProof>  $keptAttachments  the note attachments that stay
     * @param  array<int, UploadedFile>  $files
     * @param  array<int, UploadedFile>  $attachments
     */
    private function unchanged(TaskStepResult $current, array $values, array $attributes, Collection $kept, array $files, Collection $keptAttachments, array $attachments): bool
    {
        return $files === []
            && $attachments === []
            && $keptAttachments->pluck('id')->sort()->values()->all() === $current->attachments->pluck('id')->sort()->values()->all()
            && $this->sameValue($current, $values)
            && ($current->note ?? '') === ($attributes['note'] ?? '')
            && (int) $current->user_id === (int) $attributes['user_id']
            && $current->check_passed === $attributes['check_passed']
            && $kept->pluck('id')->sort()->values()->all() === $current->proofs->pluck('id')->sort()->values()->all();
    }

    private function sameValue(TaskStepResult $current, array $values): bool
    {
        $number = $current->value_number === null || $values['value_number'] === null
            ? $current->value_number === null && $values['value_number'] === null
            : abs((float) $current->value_number - $values['value_number']) < 0.00005;

        return $number
            && $current->value_text === $values['value_text']
            && $current->value_boolean === $values['value_boolean']
            && $current->value_date?->toDateString() === $values['value_date']
            && $current->choice_id === $values['choice_id']
            && $current->employee_id === $values['employee_id'];
    }

    /** @param array<int, UploadedFile> $files */
    private function storeProofs(TaskStepResult $result, TaskInstance $instance, TaskStep $step, array $files, array $data): void
    {
        $folder = 'perfect-day/'.$instance->store_id.'/'.$instance->business_date->toDateString();

        foreach (array_values($files) as $i => $file) {
            // What the server sees in the file, not what the client says it is.
            $mime = (string) ($file->getMimeType() ?: $file->getClientMimeType());

            $result->proofs()->create([
                'kind' => $this->proofKind($step, $mime, $data['proof_kinds'][$i] ?? null),
                'camera_tile' => $data['proof_tiles'][$i] ?? $step->camera_tile,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $mime,
                'size' => $file->getSize(),
                'captured_at' => ! empty($data['proof_captured_at'][$i]) ? Carbon::parse($data['proof_captured_at'][$i])->utc() : null,
                'disk' => 'public',
                'file_path' => $file->store($folder, 'public'),
            ]);
        }
    }

    /**
     * Any image step (camera, photo, camera_or_photo) takes both a camera screenshot and an attached
     * photo, so its kind is `camera` or `photo` (the client's pick, else by the file); video and file
     * steps keep the client's kind or the file's.
     */
    private function proofKind(TaskStep $step, string $mime, ?string $sent): string
    {
        if ($this->isImageStep($step)) {
            return in_array($sent, ['camera', 'photo'], true) ? $sent : ($step->proof_type === 'camera' ? 'camera' : 'photo');
        }

        return $sent ?? match (true) {
            str_starts_with($mime, 'image/') => 'photo',
            str_starts_with($mime, 'video/') => 'video',
            default => 'file',
        };
    }

    private function isImageStep(TaskStep $step): bool
    {
        return in_array($step->proof_type, ['camera', 'photo', 'camera_or_photo'], true);
    }

    /** An image step takes images only, judged by the file's real type. @param array<int, UploadedFile> $files */
    private function assertProofFilesFit(TaskStep $step, array $files): void
    {
        if (! $this->isImageStep($step)) {
            return;
        }

        foreach (array_values($files) as $i => $file) {
            $mime = (string) ($file->getMimeType() ?: $file->getClientMimeType());

            if (! str_starts_with($mime, 'image/')) {
                throw ValidationException::withMessages(['proofs.'.$i => ['This step takes an image.']]);
            }
        }
    }

    /** Files attached to the note: any allowed file, stored as kind `attachment`. @param array<int, UploadedFile> $files */
    private function storeAttachments(TaskStepResult $result, TaskInstance $instance, array $files): void
    {
        $folder = 'perfect-day/'.$instance->store_id.'/'.$instance->business_date->toDateString();

        foreach (array_values($files) as $file) {
            $result->attachments()->create([
                'kind' => TaskProof::KIND_ATTACHMENT,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => (string) ($file->getMimeType() ?: $file->getClientMimeType()),
                'size' => $file->getSize(),
                'disk' => 'public',
                'file_path' => $file->store($folder, 'public'),
            ]);
        }
    }

    // ─── Checks ───────────────────────────────────────────────────────

    /** true / false, or null when there is nothing to check against (no check, no value, no setting, no POS row). */
    private function runCheck(TaskStep $step, TaskInstance $instance, ?float $value): ?bool
    {
        if ($step->check_type === null || $value === null) {
            return null;
        }

        $settings = $this->cashSettings($instance->store_id);

        if ($step->check_type === 'equals_setting') {
            $expected = match ($step->check_setting) {
                'register_float' => $settings['register_float'],
                'safe_fund' => $settings['safe_fund_amount'],
                default => null,
            };

            return $expected === null ? null : abs($value - $expected) < 0.005;
        }

        // within_pos_tolerance
        $pos = $this->summaries([$instance->store_id], [$this->previousDay($instance)])
            ->get($instance->store_id.'|'.$this->previousDay($instance))?->cash_sales;

        return $pos === null ? null : round(abs($value - (float) $pos), 2) <= $settings['over_short_tolerance'];
    }

    // ─── Screens ──────────────────────────────────────────────────────

    /** @return list<array{room: string, name: string}> */
    private function stepScreens(TaskInstance $instance, ?TaskStepResult $result): array
    {
        $screens = app(StoreScreensClient::class)->screens($instance->store_id);

        // A screen added or removed later does not change what a closed task shows.
        return $instance->status === 'open'
            ? $screens
            : array_values(array_filter($screens, fn (array $screen) => $result?->proofs->contains('camera_tile', $screen['room']) ?? false));
    }

    /** The store's screens this answer has no screenshot of. @return list<array{room: string, name: string}> */
    private function screensWithoutProof(TaskInstance $instance, TaskStepResult $result): array
    {
        return array_values(array_filter(
            app(StoreScreensClient::class)->screens($instance->store_id),
            fn (array $screen) => ! $result->proofs->contains('camera_tile', $screen['room']),
        ));
    }

    // ─── Item lists ───────────────────────────────────────────────────

    /**
     * The rows an item_list step asks for at this instance, in order: the fixed rows, or the rows of
     * its source with today's expected value. A free list has none (the person adds them).
     *
     * Dough & sauce rows also say whether the second number is asked, and its target.
     *
     * @return array<int, array{step_item_id: ?int, ref_key: ?string, label: string, unit: ?string, expected: ?float, asks_second?: bool, second_expected?: ?float}>
     */
    public function itemRows(TaskInstance $instance, TaskStep $step): array
    {
        return match ($step->item_source) {
            'fixed' => $step->items->map(fn ($item) => [
                'step_item_id' => $item->id, 'ref_key' => null, 'label' => $item->label, 'unit' => $item->unit, 'expected' => null,
            ])->values()->all(),
            'dough_sauce', 'pressed_dough' => $this->ingredientRows($instance, $step->item_source === 'pressed_dough'),
            'hnr_items' => $this->hnrRows($instance->store_id),
            default => [],
        };
    }

    /**
     * The active Dough & Sauce ingredients (the 18 oz only for pressed dough), expected = the projected
     * usage. The second number, how much is pressed now, is asked for the 18 oz only, against 80% of it.
     */
    private function ingredientRows(TaskInstance $instance, bool $pressedOnly): array
    {
        $date = $instance->business_date->toDateString();
        // A projection that cannot be read (sales not reachable) is a missing target, flagged on the task;
        // it must never take the store's task list down with it.
        $projected = $this->projections[$instance->store_id.'|'.$date] ??= (function () use ($instance, $date) {
            try {
                return app(DoughSaucePlanService::class)->projectedUsage($instance->store_id, Carbon::parse($date));
            } catch (\Throwable $e) {
                report($e);

                return [];
            }
        })();

        return Dough_SauceIngredient::query()
            ->where('active', true)
            ->when($pressedOnly, fn ($q) => $q->where('key', self::PRESSED_DOUGH))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['key', 'name', 'unit'])
            ->map(fn ($ingredient) => [
                'step_item_id' => null,
                'ref_key' => $ingredient->key,
                'label' => $ingredient->name,
                'unit' => $ingredient->unit,
                'expected' => $expected = $projected[$ingredient->key] ?? null,
                'asks_second' => $pressed = ! $pressedOnly && $ingredient->key === self::PRESSED_DOUGH,
                'second_expected' => $pressed && $expected !== null ? round($expected * self::PRESSED_NOW_PERCENT / 100) : null,
            ])->values()->all();
    }

    /** The store's HNR+ items, from its latest HNR+ week. */
    private function hnrRows(string $store): array
    {
        return $this->hnrItems[$store] ??= (function () use ($store) {
            $week = HnrPlusItem::query()->where('store_number', $store)->max('week_start');

            return $week === null ? [] : HnrPlusItem::query()
                ->where('store_number', $store)
                ->where('week_start', $week)
                ->orderBy('item_name')
                ->get(['item_id', 'item_name'])
                ->unique('item_id')
                ->map(fn ($row) => ['step_item_id' => null, 'ref_key' => (string) $row->item_id, 'label' => $row->item_name, 'unit' => null, 'expected' => null])
                ->values()->all();
        })();
    }

    /**
     * The sent rows, checked against what the step asks for, with label, unit and expected copied and the
     * flag worked out. Rows of a fixed or source list are matched by step_item_id / ref_key; a free list
     * takes any labelled row.
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildItems(TaskInstance $instance, TaskStep $step, array $sent): array
    {
        $asked = collect($this->itemRows($instance, $step));
        $seen = [];
        $rows = [];

        foreach ($sent as $i => $row) {
            $row = (array) $row;

            if ($step->item_source === 'employees') {
                $base = $this->employeeRow($row, $i);
                $id = $base['ref_key'] ?? $base['label'];
                isset($seen[$id]) && throw ValidationException::withMessages(["items.$i" => ['This employee is listed twice.']]);
                $seen[$id] = true;
            } elseif ($step->item_source === 'free') {
                $label = trim((string) ($row['label'] ?? ''));
                $label !== '' || throw ValidationException::withMessages(["items.$i.label" => ['Each row needs a name.']]);
                $base = ['step_item_id' => null, 'ref_key' => null, 'label' => mb_substr($label, 0, 120), 'unit' => isset($row['unit']) ? mb_substr((string) $row['unit'], 0, 30) : null, 'expected' => null];
            } else {
                $match = isset($row['step_item_id'])
                    ? $asked->firstWhere('step_item_id', (int) $row['step_item_id'])
                    : $asked->firstWhere('ref_key', (string) ($row['ref_key'] ?? ''));
                $match || throw ValidationException::withMessages(["items.$i" => ['This row is not one the step asks for.']]);

                $id = $match['step_item_id'] ?? $match['ref_key'];
                isset($seen[$id]) && throw ValidationException::withMessages(["items.$i" => ['This row is listed twice.']]);
                $seen[$id] = true;
                $base = $match;
            }

            $number = function (string $key) use ($row, $i) {
                $value = $row[$key] ?? null;

                if ($value === null || $value === '') {
                    return null;
                }

                is_numeric($value) || throw ValidationException::withMessages(["items.$i.$key" => ["$key must be numeric."]]);

                return round((float) $value, 4);
            };

            $asksSecond = $step->item_second_label !== null && ($base['asks_second'] ?? true);
            $secondExpected = $asksSecond ? $base['second_expected'] ?? null : null;
            unset($base['asks_second'], $base['second_expected']);

            $item = $base + [
                'value' => $number('value'),
                'second_value' => $asksSecond ? $number('second_value') : null,
                'second_expected' => $secondExpected === null ? null : round((float) $secondExpected, 4),
                'resolved' => array_key_exists('resolved', $row) && $row['resolved'] !== null ? filter_var($row['resolved'], FILTER_VALIDATE_BOOLEAN) : null,
                'note' => isset($row['note']) && trim((string) $row['note']) !== '' ? mb_substr(trim((string) $row['note']), 0, 500) : null,
            ];
            $item['expected'] = $item['expected'] === null ? null : round((float) $item['expected'], 4);
            $item['flagged'] = $this->flagged($step->item_flag_rule, $item);
            $rows[] = $item;
        }

        return $rows;
    }

    /**
     * An employee of a list of employees: picked (ref_key is the employee id), or the typed name of
     * someone not in the list.
     *
     * @return array{step_item_id: null, ref_key: ?string, label: string, unit: null, expected: null}
     */
    private function employeeRow(array $row, int $i): array
    {
        $employee = isset($row['ref_key']) ? Employee::query()->find((int) $row['ref_key']) : null;
        $label = $employee ? trim("{$employee->first_name} {$employee->last_name}") : trim((string) ($row['label'] ?? ''));
        $label !== '' || throw ValidationException::withMessages(["items.$i" => ['This employee was not found.']]);

        return ['step_item_id' => null, 'ref_key' => $employee ? (string) $employee->id : null, 'label' => mb_substr($label, 0, 120), 'unit' => null, 'expected' => null];
    }

    /** @param array<string, mixed> $item */
    private function flagged(?string $rule, array $item): bool
    {
        return match ($rule) {
            'below_expected' => ($item['expected'] !== null && $item['value'] !== null && $item['value'] < $item['expected'])
                || ($item['second_expected'] !== null && $item['second_value'] !== null && $item['second_value'] < $item['second_expected']),
            'second_differs' => $item['value'] !== null && $item['second_value'] !== null
                && abs($item['value'] - $item['second_value']) >= 0.00005 && $item['resolved'] !== true,
            'value_positive' => $item['value'] !== null && $item['value'] > 0,
            'unresolved' => $item['resolved'] !== true,
            default => false,
        };
    }

    /** The current answer's rows, as plain arrays. */
    private function currentItems(TaskInstance $instance, TaskStep $step): array
    {
        $current = TaskStepResult::query()->where('instance_id', $instance->id)->where('step_id', $step->id)->current()->with('items')->orderByDesc('id')->first();

        return $current ? $this->itemArrays($current->items) : [];
    }

    /** Stored rows in the shape buildItems() makes, so the two compare. */
    private function itemArrays(Collection $items): array
    {
        return $items->map(fn (TaskResultItem $item) => [
            'step_item_id' => $item->step_item_id,
            'ref_key' => $item->ref_key,
            'label' => $item->label,
            'unit' => $item->unit,
            'expected' => $item->expected !== null ? round((float) $item->expected, 4) : null,
            'value' => $item->value !== null ? round((float) $item->value, 4) : null,
            'second_value' => $item->second_value !== null ? round((float) $item->second_value, 4) : null,
            'second_expected' => $item->second_expected !== null ? round((float) $item->second_expected, 4) : null,
            'resolved' => $item->resolved,
            'note' => $item->note,
            'flagged' => (bool) $item->flagged,
        ])->values()->all();
    }

    /**
     * Actual ÷ target over the rows, in %. Missing when there is no row, a row has no target, or the
     * target adds up to 0: a missing target is flagged, never a pass and never 0.
     *
     * @return array{percent: ?float, missing: bool}
     */
    private function percentOf(array $items): array
    {
        $rows = collect($items);

        if ($rows->isEmpty() || $rows->contains(fn ($row) => $row['expected'] === null) || $rows->sum('expected') <= 0) {
            return ['percent' => null, 'missing' => true];
        }

        return ['percent' => round($rows->sum(fn ($row) => (float) ($row['value'] ?? 0)) / $rows->sum('expected') * 100, 2), 'missing' => false];
    }

    /** percent_of_target: at least check_percent of the target, saved by the task's due time. null when the target is missing. */
    private function percentCheck(TaskStep $step, TaskInstance $instance, array $items): ?bool
    {
        if ($items === [] || collect($items)->every(fn ($row) => $row['value'] === null)) {
            return null;
        }

        $percent = $this->percentOf($items);

        if ($percent['missing']) {
            return null;
        }

        return $percent['percent'] >= (float) ($step->check_percent ?? 100) && now()->lte($instance->due_at);
    }

    /** A free list and a list of employees need at least one row; any other list needs a value on every row it asks for. */
    private function listAnswered(TaskStep $step, TaskStepResult $result, TaskInstance $instance): bool
    {
        if (in_array($step->item_source, ['free', 'employees'], true)) {
            return $result->items->isNotEmpty();
        }

        $rows = collect($this->itemRows($instance, $step));
        // "Pressed now" is needed too, on the row that asks for it.
        $needSecond = $step->item_second_label === null ? [] : $rows->filter(fn ($row) => $row['asks_second'] ?? false)->pluck('ref_key')->all();
        $filled = $result->items
            ->filter(fn (TaskResultItem $item) => $item->value !== null
                && ($item->second_value !== null || ! in_array($item->ref_key, $needSecond, true)))
            ->map(fn (TaskResultItem $item) => $item->step_item_id ?? $item->ref_key)
            ->all();
        $asked = $rows->map(fn ($row) => $row['step_item_id'] ?? $row['ref_key']);

        return $asked->isNotEmpty() && $asked->every(fn ($id) => in_array($id, $filled, false));
    }

    // ─── Exceptions ───────────────────────────────────────────────────

    /**
     * A step with an exception template opens one task of it while its answer has a flagged row, a failed
     * check or a missing target, and cancels that task (if still open) once nothing is wrong any more. A
     * done exception stays done. The exception template's stays_open keeps it from ever turning missed.
     */
    private function syncException(TaskInstance $parent, TaskStep $step, int $userId, array $items, ?bool $checkPassed): ?TaskInstance
    {
        if ($step->exception_template_id === null) {
            return null;
        }

        $flagged = collect($items)->where('flagged', true);
        $targetMissing = $step->check_type === 'percent_of_target' && $items !== [] && $this->percentOf($items)['missing'];
        $wrong = $flagged->isNotEmpty() || $checkPassed === false || $targetMissing;
        $key = 'ex:'.$parent->id.':'.$step->id;

        $existing = TaskInstance::query()
            ->where('template_id', $step->exception_template_id)
            ->where('store_id', $parent->store_id)
            ->where('occurrence_key', $key)
            ->first();

        if (! $wrong) {
            if ($existing?->status === 'open') {
                $existing->update(['status' => 'cancelled', 'cancelled_at' => now()]);
            }

            return $existing;
        }

        $what = $flagged->pluck('label')->all();
        $note = $step->title.': '.($what !== [] ? implode(', ', $what) : ($targetMissing ? 'no target to compare with' : 'the check did not pass'));
        $due = now()->max($parent->due_at);

        $values = [
            'business_date' => $parent->business_date->toDateString(),
            'source_type' => 'follow_up',
            'source_ref' => $parent->source_ref,
            'note' => mb_substr($note, 0, 2000),
            'subject_employee_id' => $parent->subject_employee_id,
            'subject_name' => $parent->subject_name,
            'parent_instance_id' => $parent->id,
            'appears_at' => now(),
            'due_at' => $due,
            // Overdue from its due time on, until someone resolves it.
            'late_at' => $due,
            'created_by_user_id' => $userId,
            // The owner: whoever raised it. It stays a store task (assignee_key 0), so anyone at the store can follow up.
            'assigned_user_id' => $userId,
        ];

        if (! $existing) {
            return TaskInstance::create($values + [
                'template_id' => $step->exception_template_id,
                'store_id' => $parent->store_id,
                'occurrence_key' => $key,
                'assignee_key' => 0,
                'status' => 'open',
            ]);
        }

        if ($existing->status === 'open') {
            $existing->update(['note' => $values['note']]);
        } elseif ($existing->status === 'cancelled') {
            $existing->update($values + ['status' => 'open', 'cancelled_at' => null, 'notified_due_at' => null, 'notified_late_at' => null]);
        }

        return $existing;
    }

    /**
     * The links between a task and its exceptions, for the payload, in two queries for the whole list:
     * `open_exceptions` (how many of its exceptions are still open) and, on an exception task, `exception`:
     * where it came from (task, step, the rows flagged now), who owns it and how far it is.
     *
     * @return \Closure(TaskInstance): array<string, mixed>
     */
    private function exceptionLinks(EloquentCollection $instances): \Closure
    {
        $ids = $instances->pluck('id')->all();

        $openCounts = TaskInstance::query()
            ->whereIn('parent_instance_id', $ids)
            ->where('occurrence_key', 'like', 'ex:%')
            ->where('status', 'open')
            ->selectRaw('parent_instance_id, COUNT(*) as n')
            ->groupBy('parent_instance_id')
            ->pluck('n', 'parent_instance_id');

        $exceptionTasks = $instances->filter(fn (TaskInstance $i) => str_starts_with((string) $i->occurrence_key, 'ex:'));
        $origins = [];

        if ($exceptionTasks->isNotEmpty()) {
            $stepIds = $exceptionTasks->map(fn (TaskInstance $i) => (int) explode(':', $i->occurrence_key)[2])->unique()->all();
            $steps = TaskStep::query()->whereIn('id', $stepIds)->get(['id', 'title'])->keyBy('id');
            $flagged = TaskResultItem::query()
                ->join('task_step_results as r', 'r.id', '=', 'task_result_items.result_id')
                ->whereIn('r.instance_id', $exceptionTasks->pluck('parent_instance_id')->filter()->all())
                ->whereIn('r.step_id', $stepIds)
                ->where('r.is_mistaken', false)
                ->where('task_result_items.flagged', true)
                ->orderBy('task_result_items.id')
                ->get(['r.instance_id', 'r.step_id', 'task_result_items.id', 'task_result_items.label', 'task_result_items.value', 'task_result_items.second_value', 'task_result_items.note'])
                ->groupBy(fn ($row) => $row->instance_id.'|'.$row->step_id);
            // Following up: someone answered "Is it resolved?" with No and the task is still open.
            $answeredNo = TaskStepResult::query()
                ->whereIn('instance_id', $exceptionTasks->pluck('id'))
                ->current()
                ->where('value_boolean', false)
                ->pluck('instance_id')
                ->flip();
            $owners = User::query()->whereIn('id', $exceptionTasks->pluck('assigned_user_id')->filter()->unique())->get(['id', 'name'])->keyBy('id');

            foreach ($exceptionTasks as $task) {
                [, $parentId, $stepId] = explode(':', $task->occurrence_key);
                $owner = $owners->get($task->assigned_user_id);

                $origins[$task->id] = [
                    'instance_id' => (int) $parentId,
                    'step_id' => (int) $stepId,
                    'step_title' => $steps->get((int) $stepId)?->title,
                    'rows' => $flagged->get($parentId.'|'.$stepId, collect())->map(fn ($row) => [
                        'id' => $row->id,
                        'label' => $row->label,
                        'value' => $row->value !== null ? (float) $row->value : null,
                        'second_value' => $row->second_value !== null ? (float) $row->second_value : null,
                        'note' => $row->note,
                    ])->values()->all(),
                    'owner' => $owner ? ['id' => $owner->id, 'name' => $owner->name] : null,
                    'state' => match (true) {
                        $task->status === 'done' => 'resolved',
                        $task->status === 'open' && $answeredNo->has($task->id) => 'following_up',
                        default => $task->status,
                    },
                    'opened_at' => $this->iso($task->created_at),
                ];
            }
        }

        return fn (TaskInstance $i) => [
            'open_exceptions' => (int) ($openCounts[$i->id] ?? 0),
            'exception' => $origins[$i->id] ?? null,
        ];
    }

    /**
     * percent_of_target: the target (Σ expected), what it takes to pass, what was ready, the % and when
     * it was checked, all computed here; `target_missing` when a row has no target (flagged, never a pass).
     *
     * @return array<string, mixed>
     */
    private function targetPayload(?TaskStep $step, Collection $items, TaskStepResult $r): array
    {
        if ($step?->check_type !== 'percent_of_target') {
            return ['percent' => null, 'target_missing' => false, 'target' => null];
        }

        $rows = $this->itemArrays($items);
        $percent = $this->percentOf($rows);
        $target = $percent['missing'] ? null : round(collect($rows)->sum('expected'), 4);

        return [
            'percent' => $percent['percent'],
            'target_missing' => $percent['missing'],
            'target' => [
                'total' => $target,
                'required' => $target === null ? null : round($target * (int) $step->check_percent / 100, 4),
                'actual' => round(collect($rows)->sum(fn ($row) => (float) ($row['value'] ?? 0)), 4),
                'percent_needed' => $step->check_percent,
                'checked_at' => $this->iso($r->created_at),
            ],
        ];
    }

    // ─── Follow-ups ───────────────────────────────────────────────────

    private function openFollowUp(TaskInstance $parent, TaskStepChoice $choice, int $userId): ?TaskInstance
    {
        $template = TaskTemplate::query()->find($choice->follow_up_template_id);

        if (! $template) {
            return null;
        }

        $now = now()->utc();
        $due = $now;

        if ($choice->follow_up_due_minutes !== null) {
            $candidate = $parent->due_at->copy()->addMinutes($choice->follow_up_due_minutes);
            $due = $candidate->gt($now) ? $candidate : $now;
        }

        $trigger = TaskTrigger::query()
            ->where('template_id', $template->id)
            ->where('store_id', $parent->store_id)
            ->where('type', 'follow_up')
            ->where('is_active', true)
            ->orderBy('id')
            ->first();

        $eachManager = $template->fill_mode === 'each_manager';

        $identity = [
            'template_id' => $template->id,
            'store_id' => $parent->store_id,
            'occurrence_key' => 'fu:'.$parent->id.':'.$choice->id,
            'assignee_key' => $eachManager ? $userId : 0,
        ];

        $values = [
            'business_date' => $parent->business_date->toDateString(),
            'trigger_id' => $trigger?->id,
            'source_type' => 'follow_up',
            'source_ref' => $parent->source_ref,
            'note' => $parent->note,
            'assigned_user_id' => $eachManager ? $userId : null,
            'subject_employee_id' => $parent->subject_employee_id,
            'subject_name' => $parent->subject_name,
            'parent_instance_id' => $parent->id,
            'appears_at' => $now,
            'due_at' => $due,
            'late_at' => $trigger?->late_after_minutes !== null ? $due->copy()->addMinutes($trigger->late_after_minutes) : null,
            'status' => 'open',
            'created_by_user_id' => $userId,
        ];

        $existing = TaskInstance::query()->where($identity)->first();

        if (! $existing) {
            return TaskInstance::create($identity + $values);
        }

        // The choice was switched back: bring the cancelled follow-up back; leave open or done ones alone.
        if ($existing->status === 'cancelled') {
            $existing->update($values + ['snoozed_until' => null, 'cancelled_at' => null, 'notified_due_at' => null, 'notified_late_at' => null]);
        }

        return $existing;
    }

    private function cancelFollowUp(TaskInstance $parent, int $choiceId): void
    {
        TaskInstance::query()
            ->where('parent_instance_id', $parent->id)
            ->where('occurrence_key', 'fu:'.$parent->id.':'.$choiceId)
            ->where('status', 'open')
            ->update(['status' => 'cancelled', 'cancelled_at' => now()]);
    }

    // ─── Completion ───────────────────────────────────────────────────

    /**
     * Finishes an open task. A report whose type needs an OK goes to `waiting_approval` with a pending
     * approval and asks the approval roles at the store; anything else is `done`.
     */
    public function complete(TaskInstance $task, int $userId): void
    {
        $task->loadMissing(['reportType.approvalRoles', 'template']);
        $roles = $task->reportType?->approvalRoles->pluck('role_name')->unique()->values()->all() ?? [];

        $row = DB::transaction(function () use ($task, $userId, $roles) {
            $task->update([
                'status' => $roles !== [] ? 'waiting_approval' : 'done',
                'completed_by_user_id' => $userId,
                'completed_at' => now(),
                'snoozed_until' => null,
            ]);

            if ($roles === []) {
                return null;
            }

            $approval = TaskApproval::query()->updateOrCreate(['instance_id' => $task->id], [
                'status' => TaskApproval::PENDING,
                'requested_at' => now(),
                'decided_by_user_id' => null,
                'decided_at' => null,
                'reason' => null,
            ]);

            // The roles as they are now: the head may edit the type later.
            $approval->roles()->delete();
            $approval->roles()->createMany(array_map(fn (string $role) => ['role_name' => $role], $roles));

            return $this->recordEvent(...$this->approvalRequest($task, $roles));
        });

        $row && PublishOutboxEventJob::dispatch($row->id);
    }

    /**
     * Approves or rejects a pending approval and tells whoever sent it. The caller has already been
     * checked (holds one of the approval roles at the store, or may review everything).
     *
     * @return bool false when it was decided already (409 for the caller)
     */
    public function decide(TaskInstance $task, bool $approve, ?string $reason, int $userId): bool
    {
        $row = DB::transaction(function () use ($task, $approve, $reason, $userId) {
            $approval = TaskApproval::query()->where('instance_id', $task->id)->lockForUpdate()->first();

            if (! $approval || $approval->status !== TaskApproval::PENDING) {
                return false;
            }

            $approval->update([
                'status' => $approve ? TaskApproval::APPROVED : TaskApproval::REJECTED,
                'decided_by_user_id' => $userId,
                'decided_at' => now(),
                'reason' => $approve ? null : $reason,
            ]);
            $task->update(['status' => $approve ? 'done' : 'rejected']);

            if ($task->completed_by_user_id === null) {
                return true;
            }

            return $this->recordEvent(...$this->approvalDecision($task, $approve, (string) User::query()->whereKey($userId)->value('name'), $reason));
        });

        if ($row === false) {
            return false;
        }

        $row !== true && PublishOutboxEventJob::dispatch($row->id);

        return true;
    }

    /** To everyone holding one of the approval roles at the store (the reporter included: they may approve their own). @param array<int, string> $roles @return array{0: string, 1: array} */
    private function approvalRequest(TaskInstance $task, array $roles): array
    {
        $type = $task->reportType?->label;
        $reporter = User::query()->whereKey($task->completed_by_user_id)->value('name');

        return ['notifications.v1.notification.role.send', [
            'channels' => ['web', 'mobile'],
            'roles' => $roles,
            'stores' => [$task->store_id],
            'payload' => [
                'type' => 'task_approval',
                'title' => 'Approve: '.$task->template->name.($type ? " · {$type}" : ''),
                'body' => $this->storeLabel($task->store_id).($reporter ? " · {$reporter}" : ''),
                'action_url' => "/dashboard/perfect-day?tab=approve&task={$task->id}",
            ],
        ]];
    }

    /** To the one who sent it. @return array{0: string, 1: array} */
    private function approvalDecision(TaskInstance $task, bool $approve, string $deciderName, ?string $reason): array
    {
        $type = $task->reportType?->label;

        return ['notifications.v1.notification.send', [
            'channels' => ['web', 'mobile'],
            'users' => [[
                'id' => (int) $task->completed_by_user_id,
                'data' => [
                    'type' => $approve ? 'task_approved' : 'task_rejected',
                    'title' => $task->template->name.($approve ? ' approved by ' : ' rejected by ').$deciderName,
                    'body' => $approve ? $this->storeLabel($task->store_id).($type ? " · {$type}" : '') : (string) $reason,
                    'action_url' => "/dashboard/perfect-day?store={$task->store_id}&task={$task->id}",
                ],
            ]],
        ]];
    }

    /** "03795-00012 · Mezzeh", or just the number while the store is not in the replica. */
    private function storeLabel(string $storeNumber): string
    {
        $name = Store::query()->where('store_number', $storeNumber)->value('name');

        return $name ? "{$storeNumber} · {$name}" : $storeNumber;
    }

    private function recordEvent(string $subject, array $data)
    {
        return app(DataOutboxService::class)->record($subject, app(DataEventFactory::class)->make($subject, $data));
    }

    /** @return array<int, array{step_id: int, needs: array<int, string>}> */
    public function missing(TaskInstance $instance): array
    {
        $instance->load(['template', 'steps', 'results' => fn ($q) => $q->current()->with(['proofs', 'items'])]);

        $results = $instance->results->sortBy('id')->keyBy('step_id');
        $missing = [];

        foreach ($instance->steps as $step) {
            // Asked only after a Yes that was not given: nothing to fill.
            if ($step->only_if_yes_step_id !== null && $results->get($step->only_if_yes_step_id)?->value_boolean !== true) {
                continue;
            }

            $result = $results->get($step->id);
            $needs = [];

            if ($step->answer_required && $step->answer_type !== 'none' && ! $this->hasAnswer($step, $result, $instance)) {
                $needs[] = 'answer';
            }

            if ($step->proof_required && $step->proof_type !== 'none' && ($result === null || $result->proofs->isEmpty())) {
                // Every screen is off: the note says so in place of a screenshot.
                if ($step->camera_tile !== 'all' || blank($result?->note)) {
                    $needs[] = 'proof';
                }
            } elseif ($step->proof_required && $step->camera_tile === 'all' && blank($result->note) && $this->screensWithoutProof($instance, $result) !== []) {
                $needs[] = 'note';
            }

            if ($result?->check_passed === false && blank($result->note)) {
                $needs[] = 'note';
            }

            // An exception is not done while someone answered "resolved?" with No: it is being followed up.
            if ($instance->template?->stays_open && $step->answer_type === 'boolean' && $result?->value_boolean === false) {
                $needs[] = 'resolved';
            }

            if ($needs !== []) {
                $missing[] = ['step_id' => $step->id, 'needs' => $needs];
            }
        }

        return $missing;
    }

    private function hasAnswer(TaskStep $step, ?TaskStepResult $result, TaskInstance $instance): bool
    {
        if ($result === null) {
            return false;
        }

        return match ($step->answer_type) {
            'boolean' => $result->value_boolean !== null,
            'number', 'money', 'decimal', 'rating' => $result->value_number !== null,
            'text' => filled($result->value_text),
            'choice' => $result->choice_id !== null,
            'employee' => $result->employee_id !== null || filled($result->value_text),
            'date' => $result->value_date !== null,
            'store', 'shift' => filled($result->value_text),
            'item_list' => $this->listAnswered($step, $result, $instance),
            default => true,
        };
    }
}
