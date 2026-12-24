<?php

namespace App\Http\Controllers\API\PerfectDay;

use App\Http\Controllers\Controller;
use App\Http\Requests\PerfectDay\SaveTaskTemplateRequest;
use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskReportType;
use App\Models\PerfectDay\TaskStep;
use App\Models\PerfectDay\TaskStepChoice;
use App\Models\PerfectDay\TaskStepResult;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\PerfectDay\TaskTrigger;
use App\Services\PerfectDay\TaskInstanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Head side: the template catalogue (docs/PERFECT-DAY.md §4).
 */
class TaskTemplateController extends Controller
{
    private const TEMPLATE_FIELDS = ['name', 'category', 'icon', 'description', 'tip', 'fill_mode', 'is_active', 'stays_open', 'sort_order'];

    private const STEP_FIELDS = [
        'tip', 'answer_type', 'answer_required', 'proof_type', 'proof_required', 'proof_multiple',
        'camera_tile', 'check_type', 'check_setting', 'check_percent',
        'item_source', 'item_value_label', 'item_second_label', 'item_flag_rule', 'exception_template_id',
    ];

    public function __construct(private readonly TaskInstanceService $tasks)
    {
    }

    /** GET /engine/task-templates[?with_trashed=1] */
    public function index(Request $request): JsonResponse
    {
        $query = TaskTemplate::query()->with(['roles' => fn ($q) => $q->orderBy('id')])->withCount('steps');

        if ($request->boolean('with_trashed')) {
            $query->withTrashed();
        }

        $templates = $query->orderBy('sort_order')->orderBy('name')->get();

        $stores = TaskTrigger::query()
            ->where('is_active', true)
            ->whereIn('template_id', $templates->pluck('id'))
            ->select('template_id', 'store_id')
            ->distinct()
            ->get()
            ->groupBy('template_id');

        return response()->json(['data' => $templates->map(fn (TaskTemplate $t) => $this->fields($t) + [
            'roles' => $t->roles->pluck('role_name')->all(),
            'steps_count' => $t->steps_count,
            'stores_count' => $stores->get($t->id)?->count() ?? 0,
        ])->values()]);
    }

    /** GET /engine/task-templates/{id} */
    public function show(int $id): JsonResponse
    {
        return response()->json($this->detail(TaskTemplate::withTrashed()->findOrFail($id)));
    }

    /** POST /engine/task-templates */
    public function store(SaveTaskTemplateRequest $request): JsonResponse
    {
        $v = $request->validated();

        $template = DB::transaction(function () use ($v) {
            $template = TaskTemplate::create(Arr::only($v, self::TEMPLATE_FIELDS) + [
                'slug' => $v['slug'] ?? $this->uniqueSlug($v['name'], fn ($slug) => TaskTemplate::withTrashed()->where('slug', $slug)->exists()),
            ]);

            return $this->syncChildren($template, $v);
        });

        return response()->json($this->detail($template), 201);
    }

    /** PUT /engine/task-templates/{id} */
    public function update(SaveTaskTemplateRequest $request, int $id): JsonResponse
    {
        $v = $request->validated();

        $template = DB::transaction(function () use ($v, $id) {
            $template = TaskTemplate::query()->findOrFail($id);
            $template->fill(Arr::only($v, [...self::TEMPLATE_FIELDS, 'slug']))->save();

            return $this->syncChildren($template, $v);
        });

        return response()->json($this->detail($template));
    }

    /** DELETE /engine/task-templates/{id}: archives it; the instances stay. */
    public function destroy(int $id): JsonResponse
    {
        TaskTemplate::query()->findOrFail($id)->delete();

        return response()->json(['message' => 'Template archived.']);
    }

    /** PATCH /engine/task-templates/{id}/restore */
    public function restore(int $id): JsonResponse
    {
        $template = TaskTemplate::onlyTrashed()->findOrFail($id);
        $template->restore();

        return response()->json($this->detail($template));
    }

    // ─── helpers ──────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function fields(TaskTemplate $t): array
    {
        return [
            'id' => $t->id,
            'name' => $t->name,
            'slug' => $t->slug,
            'category' => $t->category,
            'icon' => $t->icon,
            'description' => $t->description,
            'tip' => $t->tip,
            'fill_mode' => $t->fill_mode,
            'is_active' => $t->is_active,
            'stays_open' => $t->stays_open,
            'sort_order' => $t->sort_order,
            'deleted_at' => $t->deleted_at?->utc()->toIso8601ZuluString(),
        ];
    }

    /** @return array<string, mixed> */
    private function detail(TaskTemplate $template): array
    {
        $template->refresh()->load([
            'roles' => fn ($q) => $q->orderBy('id'),
            'overseerRoles' => fn ($q) => $q->orderBy('id'),
            'reportTypes' => fn ($q) => $q->withCount('instances')->with('approvalRoles'),
            'helpItems',
            'steps.choices',
            'steps.helpItems',
            'steps.items',
        ]);

        return $this->fields($template) + [
            'roles' => $template->roles->pluck('role_name')->all(),
            'overseer_roles' => $template->overseerRoles->pluck('role_name')->all(),
            'report_types' => $template->reportTypes->map(fn (TaskReportType $t) => [
                'id' => $t->id,
                'label' => $t->label,
                'approval_roles' => $t->approvalRoles->pluck('role_name')->all(),
                'is_active' => $t->is_active,
                'position' => $t->position,
                'used_count' => $t->instances_count,
            ])->all(),
            'help' => $template->helpItems->map(fn ($h) => $this->tasks->help($h))->all(),
            'steps' => $template->steps->map(fn (TaskStep $s) => [
                'id' => $s->id,
                'position' => $s->position,
                'slug' => $s->slug,
                'title' => $s->title,
                ...$s->only(self::STEP_FIELDS),
                'only_if_yes_step_id' => $s->only_if_yes_step_id,
                'choices' => $s->choices->map(fn (TaskStepChoice $c) => $c->only([
                    'id', 'position', 'label', 'follow_up_template_id', 'follow_up_due_minutes', 'action',
                ]))->all(),
                'items' => $s->items->map(fn ($item) => $item->only(['id', 'position', 'label', 'unit']))->all(),
                'help' => $s->helpItems->map(fn ($h) => $this->tasks->help($h))->all(),
            ])->all(),
        ];
    }

    /** Roles, steps and choices from the body. A key that is not sent leaves that part as it is. */
    private function syncChildren(TaskTemplate $template, array $v): TaskTemplate
    {
        if (array_key_exists('roles', $v)) {
            $template->roles()->delete();
            $template->roles()->createMany(
                collect($v['roles'])->unique()->map(fn ($role) => ['role_name' => $role])->values()->all()
            );
        }

        if (array_key_exists('overseer_roles', $v)) {
            $template->overseerRoles()->delete();
            $template->overseerRoles()->createMany(
                collect($v['overseer_roles'])->unique()->map(fn ($role) => ['role_name' => $role])->values()->all()
            );
        }

        if (array_key_exists('report_types', $v)) {
            $this->syncReportTypes($template, $v['report_types']);
        }

        if (array_key_exists('steps', $v)) {
            $this->syncSteps($template, $v['steps']);
        }

        return $template;
    }

    /**
     * The array order is the position. A type that reports already used cannot be removed (turn it off instead).
     *
     * @param  array<int, array<string, mixed>>  $sent
     */
    private function syncReportTypes(TaskTemplate $template, array $sent): void
    {
        ksort($sent);

        $existing = $template->reportTypes()->get()->keyBy('id');
        $sentIds = collect($sent)->pluck('id')->filter()->map(fn ($id) => (int) $id);

        foreach ($sent as $i => $data) {
            if (! empty($data['id']) && ! $existing->has((int) $data['id'])) {
                throw ValidationException::withMessages(["report_types.$i.id" => ['This type does not belong to the template.']]);
            }
        }

        $removed = $existing->except($sentIds->all());
        $used = $removed->isEmpty() ? 0 : TaskInstance::query()->whereIn('report_type_id', $removed->pluck('id'))->count();

        if ($used > 0) {
            throw ValidationException::withMessages(['report_types' => ["Used by {$used} reports. Turn it off instead."]]);
        }

        TaskReportType::query()->whereIn('id', $removed->pluck('id'))->delete();

        foreach ($sent as $i => $data) {
            $attributes = [
                'label' => $data['label'],
                'is_active' => $data['is_active'] ?? true,
                'position' => $i + 1,
            ];

            $type = ! empty($data['id']) ? tap($existing->get((int) $data['id']))->update($attributes) : $template->reportTypes()->create($attributes);

            $type->approvalRoles()->delete();
            $type->approvalRoles()->createMany(
                collect($data['approval_roles'] ?? [])->filter()->unique()->map(fn ($role) => ['role_name' => $role])->values()->all()
            );
        }
    }

    /** @param array<int, array<string, mixed>> $sent */
    private function syncSteps(TaskTemplate $template, array $sent): void
    {
        // validated() can hand the items back in a different key order than they were sent.
        ksort($sent);

        $existing = $template->steps()->get()->keyBy('id');
        $sentIds = collect($sent)->pluck('id')->filter()->map(fn ($id) => (int) $id);

        foreach ($sent as $i => $data) {
            if (! empty($data['id']) && ! $existing->has((int) $data['id'])) {
                throw ValidationException::withMessages(["steps.$i.id" => ['This step does not belong to the template.']]);
            }
        }

        $removed = $existing->except($sentIds->all());

        if ($removed->isNotEmpty() && TaskStepResult::query()->whereIn('step_id', $removed->pluck('id'))->exists()) {
            $titles = $removed->filter(fn ($s) => $s->results()->exists())->pluck('title')->join(', ');

            throw ValidationException::withMessages([
                'steps' => ["Steps with results cannot be removed ($titles). Deactivate the template instead."],
            ]);
        }

        TaskStep::query()->whereIn('id', $removed->pluck('id'))->delete();

        // (template_id, slug) is unique, so swapping two slugs in one save would collide on the
        // first write. Park every step whose slug changes on a temporary one; the loop below
        // writes the final slugs.
        foreach ($sent as $data) {
            $step = ! empty($data['id']) ? $existing->get((int) $data['id']) : null;

            if ($step && isset($data['slug']) && $data['slug'] !== $step->slug) {
                $step->update(['slug' => '~tmp-'.$step->id]);
            }
        }

        $used = collect($sent)->pluck('slug')->filter()->merge($existing->except($removed->pluck('id')->all())->pluck('slug'))->all();

        foreach ($sent as $i => $data) {
            $step = ! empty($data['id']) ? $existing->get((int) $data['id']) : null;
            $slug = $data['slug'] ?? $step?->slug ?? $this->uniqueSlug($data['title'], fn ($candidate) => in_array($candidate, $used, true));
            $used[] = $slug;

            $attributes = Arr::only($data, self::STEP_FIELDS) + ['title' => $data['title'], 'slug' => $slug, 'position' => $i + 1];

            if ($step) {
                $step->update($attributes);
            } else {
                $step = $template->steps()->create($attributes);
            }

            if (array_key_exists('choices', $data)) {
                $this->syncChoices($step, "steps.$i.choices", $data['choices']);
            }

            if (array_key_exists('items', $data)) {
                $this->syncItems($step, "steps.$i.items", $data['items']);
            }
        }
    }

    /**
     * The fixed rows of an item_list step, in the array order. Rows sent without an id are new; rows not
     * sent are removed (answers keep their own copy of the label, so history is not lost).
     *
     * @param array<int, array<string, mixed>> $sent
     */
    private function syncItems(TaskStep $step, string $path, array $sent): void
    {
        ksort($sent);

        $existing = $step->items()->get()->keyBy('id');

        foreach ($sent as $i => $data) {
            if (! empty($data['id']) && ! $existing->has((int) $data['id'])) {
                throw ValidationException::withMessages(["$path.$i.id" => ['This row does not belong to the step.']]);
            }
        }

        $step->items()->whereNotIn('id', collect($sent)->pluck('id')->filter()->map(fn ($id) => (int) $id)->all())->delete();

        foreach (array_values($sent) as $i => $data) {
            $attributes = ['label' => $data['label'], 'unit' => $data['unit'] ?? null, 'position' => $i + 1];

            ! empty($data['id']) ? $existing->get((int) $data['id'])->update($attributes) : $step->items()->create($attributes);
        }
    }

    /** @param array<int, array<string, mixed>> $sent */
    private function syncChoices(TaskStep $step, string $path, array $sent): void
    {
        ksort($sent);

        $existing = $step->choices()->get()->keyBy('id');
        $sentIds = collect($sent)->pluck('id')->filter()->map(fn ($id) => (int) $id);

        foreach ($sent as $i => $data) {
            if (! empty($data['id']) && ! $existing->has((int) $data['id'])) {
                throw ValidationException::withMessages(["$path.$i.id" => ['This choice does not belong to the step.']]);
            }
        }

        $removed = $existing->except($sentIds->all());

        if ($removed->isNotEmpty() && TaskStepResult::query()->whereIn('choice_id', $removed->pluck('id'))->exists()) {
            throw ValidationException::withMessages([
                $path => ['Choices that were answered cannot be removed.'],
            ]);
        }

        TaskStepChoice::query()->whereIn('id', $removed->pluck('id'))->delete();

        foreach ($sent as $i => $data) {
            $attributes = Arr::only($data, ['label', 'follow_up_template_id', 'follow_up_due_minutes', 'action']) + ['position' => $i + 1];

            ! empty($data['id']) ? $existing->get((int) $data['id'])->update($attributes) : $step->choices()->create($attributes);
        }
    }

    private function uniqueSlug(string $text, callable $taken): string
    {
        $base = Str::slug($text) ?: 'item';
        $slug = $base;

        for ($n = 2; $taken($slug); $n++) {
            $slug = $base.'-'.$n;
        }

        return $slug;
    }
}
