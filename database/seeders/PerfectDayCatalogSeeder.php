<?php

namespace Database\Seeders;

use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskReportType;
use App\Models\PerfectDay\TaskStep;
use App\Models\PerfectDay\TaskStepChoice;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\PerfectDay\TaskTemplateOverseerRole;
use App\Models\PerfectDay\TaskTemplateRole;
use App\Models\PerfectDay\TaskTrigger;
use App\Models\PerfectDay\TaskTriggerWeekDay;
use App\Models\Store;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Store Manager Perfect Day catalog (docs/PERFECT-DAY.md, plan section 2).
 *
 * Create-only: a template whose slug already exists (deleted ones included) is never
 * touched again, nor are its roles, overseers, steps, choices, report types or icon:
 * from the first run on the head owns them. A new template gets its default triggers
 * at every active store. A store that has no trigger at all (a store created since)
 * gets the catalog's default triggers through seedStore(), which StoreCreatedHandler
 * calls too. A template that `replaces` an old one takes over from its next one at each store that is not due
 * yet and nobody started: today's, or tomorrow's where today's is past (see swappable). Only schedules that are the
 * same for every store are defaults; the per-store
 * old key schedules of the folded-in key templates come from `tasks:import-keys`.
 */
class PerfectDayCatalogSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $catalog = $this->catalog();
            $today = Carbon::today()->toDateString();

            $stores = $this->storeNumbers();

            // Stores without any trigger yet, before this run adds some.
            $bare = array_values(array_filter(
                $stores,
                fn (string $store) => ! TaskTrigger::query()->where('store_id', $store)->exists(),
            ));

            $templates = TaskTemplate::withTrashed()->whereIn('slug', array_column($catalog, 'slug'))->get()->keyBy('slug');
            $created = [];
            $sort = 0;

            // Pass 1: new templates with roles, overseers, steps and report types.
            foreach ($catalog as $def) {
                $sort++;

                if ($templates->has($def['slug'])) {
                    continue;
                }

                $templates[$def['slug']] = $created[$def['slug']] = $this->createTemplate($def, $sort);
            }

            // Pass 2: choices of the new templates (a follow-up may point at any template) and their triggers.
            foreach ($catalog as $def) {
                $template = $created[$def['slug']] ?? null;

                if ($template === null) {
                    continue;
                }

                $this->createChoices($template, $def, $templates);

                $replaced = isset($def['replaces']) ? TaskTemplate::query()->where('slug', $def['replaces'])->first() : null;

                if ($replaced !== null) {
                    $this->takeOver($template, $replaced, $today);

                    continue;
                }

                foreach ($def['triggers'] ?? [] as $triggerDef) {
                    foreach ($stores as $store) {
                        $this->ensureTrigger($template, $store, $triggerDef, $today);
                    }
                }
            }

            $this->retireReplaced($created, $catalog);

            foreach ($bare as $store) {
                $this->seedStore($store, $catalog);
            }
        });
    }

    /**
     * A new template that replaces an old one keeps what the head set on it: its roles, its overseers and
     * each store's schedule. It starts with the store's next old task that can be swapped.
     */
    private function takeOver(TaskTemplate $template, TaskTemplate $replaced, string $today): void
    {
        $template->roles()->delete();
        $template->roles()->createMany($replaced->roles()->get(['role_name'])->toArray());
        $template->overseerRoles()->delete();
        $template->overseerRoles()->createMany($replaced->overseerRoles()->get(['role_name'])->toArray());

        $swappable = $this->swappable($replaced)->whereNotNull('trigger_id')->groupBy('trigger_id')->selectRaw('trigger_id, min(business_date) as first_date')->pluck('first_date', 'trigger_id');

        foreach (TaskTrigger::query()->with('weekDays')->where('template_id', $replaced->id)->get() as $old) {
            $trigger = $old->replicate();
            $trigger->template_id = $template->id;
            $from = isset($swappable[$old->id]) ? Carbon::parse($swappable[$old->id]) : Carbon::parse($today)->addDay();
            $trigger->starts_at = $old->starts_at !== null && $old->starts_at->gt($from) ? $old->starts_at : $from;
            $trigger->save();

            foreach ($old->weekDays as $day) {
                TaskTriggerWeekDay::query()->create(['trigger_id' => $trigger->id, 'iso_day' => $day->iso_day]);
            }
        }
    }

    /**
     * The old template's tasks that are not due yet and nobody started: the new ones take their place. Told by
     * the hour, not by the date: in the evening the server's date is already the store's tomorrow.
     */
    private function swappable(TaskTemplate $replaced): Builder
    {
        return TaskInstance::query()
            ->where('template_id', $replaced->id)
            ->where('status', 'open')
            ->where('due_at', '>', now())
            ->whereDoesntHave('results');
    }

    /**
     * The old template of the ones created in this run is switched off, never deleted: its answers stay in
     * the history. Its coming tasks that nobody started are cancelled, the new ones replace them.
     *
     * @param  array<string, TaskTemplate>  $created
     * @param  array<int, array<string, mixed>>  $catalog
     */
    private function retireReplaced(array $created, array $catalog): void
    {
        $slugs = collect($catalog)->whereIn('slug', array_keys($created))->pluck('replaces')->filter()->unique();

        foreach (TaskTemplate::query()->whereIn('slug', $slugs)->get() as $old) {
            $old->update(['is_active' => false]);

            $this->swappable($old)->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => 'This task was split into smaller tasks.']);
        }
    }

    /**
     * The catalog's default triggers for one store, on every catalog template that exists and is
     * not deleted. A trigger the store already has (same template, type, offset, busy days and
     * frequency) is left alone.
     *
     * @param  array<int, array<string, mixed>>|null  $catalog
     */
    public function seedStore(string $store, ?array $catalog = null): void
    {
        $catalog ??= $this->catalog();
        $today = Carbon::today()->toDateString();
        $templates = TaskTemplate::query()->whereIn('slug', array_column($catalog, 'slug'))->get()->keyBy('slug');

        foreach ($catalog as $def) {
            $template = $templates->get($def['slug']);

            if ($template === null) {
                continue;
            }

            foreach ($def['triggers'] ?? [] as $triggerDef) {
                $this->ensureTrigger($template, $store, $triggerDef, $today);
            }
        }
    }

    private function createTemplate(array $def, int $sort): TaskTemplate
    {
        $template = TaskTemplate::query()->create([
            'slug' => $def['slug'],
            'name' => $def['name'],
            'category' => $def['category'],
            'icon' => $def['icon'] ?? null,
            'description' => $def['description'] ?? null,
            'tip' => $def['tip'] ?? null,
            'fill_mode' => $def['fill_mode'],
            'is_active' => $def['active'] ?? true,
            'stays_open' => $def['stays_open'] ?? false,
            'sort_order' => $sort,
        ]);

        foreach ($def['roles'] ?? ['Store Manager'] as $role) {
            TaskTemplateRole::query()->create(['template_id' => $template->id, 'role_name' => $role]);
        }

        foreach ($def['overseers'] ?? [] as $role) {
            TaskTemplateOverseerRole::query()->create(['template_id' => $template->id, 'role_name' => $role]);
        }

        foreach ($def['steps'] as $i => $stepDef) {
            TaskStep::query()->create([
                'template_id' => $template->id,
                'slug' => $stepDef['slug'],
                'position' => $i + 1,
                'title' => $stepDef['title'],
                'tip' => $stepDef['tip'],
                'answer_type' => $stepDef['answer_type'],
                'answer_required' => $stepDef['answer_required'],
                'proof_type' => $stepDef['proof_type'],
                'proof_required' => $stepDef['proof_required'],
                'proof_multiple' => $stepDef['proof_multiple'],
                'camera_tile' => $stepDef['camera_tile'],
                'check_type' => $stepDef['check_type'],
                'check_setting' => $stepDef['check_setting'],
                'check_percent' => $stepDef['check_percent'],
                'item_source' => $stepDef['item_source'],
                'item_value_label' => $stepDef['item_value_label'],
                'item_second_label' => $stepDef['item_second_label'],
                'item_flag_rule' => $stepDef['item_flag_rule'],
            ]);
        }

        foreach ($def['report_types'] ?? [] as $position => $type) {
            $reportType = TaskReportType::query()->create([
                'template_id' => $template->id,
                'position' => $position + 1,
                'label' => is_array($type) ? $type['label'] : $type,
                'is_active' => is_array($type) ? ($type['active'] ?? true) : true,
            ]);

            foreach (is_array($type) ? ($type['approvals'] ?? []) : [] as $role) {
                $reportType->approvalRoles()->create(['role_name' => $role]);
            }
        }

        return $template;
    }

    /** @param  \Illuminate\Support\Collection<string, TaskTemplate>  $templates  slug => template */
    private function createChoices(TaskTemplate $template, array $def, $templates): void
    {
        foreach ($def['steps'] as $stepDef) {
            $step = TaskStep::query()->where('template_id', $template->id)->where('slug', $stepDef['slug'])->firstOrFail();

            foreach ($stepDef['items'] as $position => $item) {
                $step->items()->create(['position' => $position + 1, 'label' => $item['label'], 'unit' => $item['unit'] ?? null]);
            }

            if ($stepDef['exception'] !== null) {
                $step->update(['exception_template_id' => ($templates[$stepDef['exception']] ?? throw new \LogicException("Unknown exception template {$stepDef['exception']}"))->id]);
            }

            if ($stepDef['only_if_yes'] !== null) {
                $step->update(['only_if_yes_step_id' => TaskStep::query()->where('template_id', $template->id)->where('slug', $stepDef['only_if_yes'])->firstOrFail()->id]);
            }

            foreach ($stepDef['choices'] as $position => $choice) {
                $followUp = isset($choice['follow_up'])
                    ? ($templates[$choice['follow_up']] ?? throw new \LogicException("Unknown follow-up template {$choice['follow_up']}"))
                    : null;

                TaskStepChoice::query()->create([
                    'step_id' => $step->id,
                    'position' => $position + 1,
                    'label' => $choice['label'],
                    'follow_up_template_id' => $followUp?->id,
                    'follow_up_due_minutes' => $choice['minutes'] ?? null,
                    'action' => $choice['action'] ?? null,
                ]);
            }
        }
    }

    /**
     * Store numbers every-store triggers are created for: the stores replica when it has
     * rows, else the distinct stores of the old key schedules.
     *
     * @return array<int, string>
     */
    private function storeNumbers(): array
    {
        if (Schema::hasTable('stores')) {
            $numbers = Store::query()->where('is_active', true)->orderBy('store_number')->pluck('store_number')->all();

            if ($numbers !== []) {
                return $numbers;
            }
        }

        if (Schema::hasTable('key_store_rules')) {
            return DB::table('key_store_rules')->distinct()->orderBy('store_id')->pluck('store_id')->all();
        }

        return [];
    }

    /**
     * The types of the "Employee note" report: Late, the old employee debrief types the head added, and
     * Other last. Call off and No call no show are there for the old debriefs that are imported as notes,
     * but switched off: call-offs and no-shows are recorded on the shift in OperationsPizza ("Employee
     * called off or did not show", and the shift tasks).
     *
     * @return array<int, array{label: string, active: bool}>
     */
    private function debriefTypes(): array
    {
        $key = fn (string $text) => preg_replace('/[^a-z0-9]/', '', strtolower($text));
        $labels = ['Call off', 'No call no show', 'Late'];

        $old = Schema::hasTable('employee_debrief_types') ? DB::table('employee_debrief_types')->orderBy('id')->pluck('label')->all() : [];

        foreach ($old as $label) {
            $at = collect($labels)->search(fn ($known) => $key($known) === $key($label));

            $at === false ? $labels[] = $label : $labels[$at] = $label;
        }

        return collect($labels)
            ->reject(fn ($label) => $key($label) === 'other')
            ->push('Other')
            ->map(fn ($label) => ['label' => $label, 'active' => ! in_array($key($label), ['calloff', 'nocallnoshow'], true)])
            ->values()
            ->all();
    }

    private function ensureTrigger(TaskTemplate $template, string $store, array $def, string $today): void
    {
        $identity = [
            'template_id' => $template->id,
            'store_id' => $store,
            'type' => $def['type'],
            'offset_minutes' => $def['offset'] ?? 0,
            'busy_days' => $def['busy_days'] ?? 'any',
            'frequency_type' => $def['frequency'] ?? null,
        ];

        $trigger = TaskTrigger::query()->firstOrCreate($identity, [
            'appear_before_minutes' => $def['appear'] ?? 0,
            'late_after_minutes' => $def['late'] ?? null,
            'interval' => 1,
            'due_time' => $def['due_time'] ?? null,
            'due_day_offset' => $def['due_day_offset'] ?? 0,
            'due_zone' => $def['due_zone'] ?? 'store',
            'repeat_minutes' => $def['repeat_minutes'] ?? null,
            'supplier' => $def['supplier'] ?? null,
            'starts_at' => $today,
            'is_active' => true,
        ]);

        foreach ($def['week_days'] ?? [] as $isoDay) {
            TaskTriggerWeekDay::query()->firstOrCreate(['trigger_id' => $trigger->id, 'iso_day' => $isoDay]);
        }
    }

    // ───────────────────────── catalog ─────────────────────────

    /** One step, with defaults (no answer, no proof). */
    private function step(string $slug, string $title, array $o = []): array
    {
        return array_merge([
            'slug' => $slug,
            'title' => $title,
            'tip' => null,
            'answer_type' => 'none',
            'answer_required' => false,
            'proof_type' => 'none',
            'proof_required' => false,
            'proof_multiple' => false,
            'camera_tile' => null,
            'check_type' => null,
            'check_setting' => null,
            'check_percent' => null,
            'item_source' => null,
            'item_value_label' => null,
            'item_second_label' => null,
            'item_flag_rule' => null,
            // The fixed rows of an item list.
            'items' => [],
            // Slug of the template a flagged row or a failed check opens (it stays open until resolved).
            'exception' => null,
            // Slug of the yes/no step of the same template that must be Yes for this one to be asked.
            'only_if_yes' => null,
            'choices' => [],
        ], $o);
    }

    /** A yes/no step, required. */
    private function yesNo(string $slug, string $title, ?string $tip = null, bool $required = true): array
    {
        return $this->step($slug, $title, ['tip' => $tip, 'answer_type' => 'boolean', 'answer_required' => $required]);
    }

    /** The answer of a step that must be confirmed: one "Done" button. */
    private function doneAnswer(): array
    {
        return ['answer_type' => 'choice', 'answer_required' => true, 'choices' => [['label' => 'Done']]];
    }

    /** Something to do and confirm, required. */
    private function done(string $slug, string $title): array
    {
        return $this->step($slug, $title, $this->doneAnswer());
    }

    /** What the old "Urgent Action Record" form asked for every action. @return array<int, array<string, mixed>> */
    private function urgentActionSteps(): array
    {
        return [
            $this->step('why', 'Why?', ['answer_type' => 'text', 'answer_required' => true]),
            $this->step('manager_consulted', 'Which manager did you consult?', ['answer_type' => 'text', 'answer_required' => true, 'tip' => 'First and last name.']),
            $this->step('proof', 'Proof', ['tip' => 'A photo or a screenshot, if there is one.', 'proof_type' => 'camera_or_photo', 'proof_multiple' => true, 'camera_tile' => 'any']),
        ];
    }

    /** A step whose proof is a screenshot from a store camera tile. */
    private function shot(string $slug, string $title, string $tile, ?string $tip, array $o = []): array
    {
        return $this->step($slug, $title, array_merge([
            'tip' => $tip,
            'proof_type' => 'camera',
            'proof_required' => true,
            'camera_tile' => $tile,
        ], $o));
    }

    /** @return array<int, array<string, mixed>> */
    private function catalog(): array
    {
        $confirmChoices = fn (?int $callMinutes) => [
            ['label' => 'Confirmed'],
            ['label' => 'No reply', 'follow_up' => 'call-the-employee', 'minutes' => $callMinutes],
            ['label' => 'Calling off', 'action' => 'operations_call_off'],
        ];

        $confirmStep = fn (?int $callMinutes) => $this->shot(
            'chat_confirmation',
            'Message the employee and confirm they are coming',
            'any',
            'Send the message in the team chat, then take a screenshot that shows the chat with the employee. Pick the answer below: if they do not reply, a call task opens for you.',
            ['answer_type' => 'choice', 'answer_required' => true, 'choices' => $confirmChoices($callMinutes)],
        );

        $handoverSteps = fn () => [
            $this->yesNo('was_on_register', 'Was the employee on the register?', 'Answer yes only if they were assigned to a register. If no, the two steps below can stay empty.'),
            $this->shot('signed_out_of_register', 'Sign the employee out of the register', 'register', 'Screenshot of the register screen showing the employee signed out. Only if they were on the register.', ['proof_required' => false]),
            $this->step('next_employee_assigned', 'Assign the next employee to the register', [
                'tip' => 'Pick the employee taking over, then take a screenshot of the register screen showing them assigned. Only if the register needs someone.',
                'answer_type' => 'employee',
                'proof_type' => 'camera',
                'camera_tile' => 'register',
            ]),
        ];

        $scheduleRoles = ['Store Manager'];

        return [
            // ───────────── People and shifts ─────────────
            [
                'slug' => 'confirm-employee-coming',
                'name' => 'Confirm the employee is coming',
                'category' => 'people',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'Two hours before a shift, check that the employee is coming.',
                'tip' => 'Do this early enough to still find cover if they cannot make it.',
                'steps' => [$confirmStep(90)],
                'triggers' => [['type' => 'shift_start', 'offset' => -120, 'appear' => 15, 'late' => 30]],
            ],
            [
                'slug' => 'confirm-coming-busy-4h',
                'name' => 'Extra confirmation: 4 hours before (busy day)',
                'category' => 'people',
                'fill_mode' => 'store_once',
                'description' => 'On a busy day, confirm the employee is coming 4 hours before the shift as well.',
                'tip' => 'Busy days need the full team. Confirm early so there is time to find cover.',
                'steps' => [$confirmStep(90)],
                'triggers' => [['type' => 'shift_start', 'offset' => -240, 'busy_days' => 'only', 'appear' => 15, 'late' => 30]],
            ],
            [
                'slug' => 'confirm-coming-busy-1h',
                'name' => 'Extra confirmation: 1 hour before (busy day)',
                'category' => 'people',
                'fill_mode' => 'store_once',
                'description' => 'On a busy day, confirm the employee is coming 1 hour before the shift as well.',
                'tip' => 'Busy days need the full team. This is the last check before the shift starts.',
                'steps' => [$confirmStep(15)],
                'triggers' => [['type' => 'shift_start', 'offset' => -60, 'busy_days' => 'only', 'appear' => 15, 'late' => 15]],
            ],
            [
                'slug' => 'call-the-employee',
                'name' => 'Call the employee',
                'category' => 'people',
                'fill_mode' => 'store_once',
                'description' => 'The employee did not reply to the message. Call them before the shift starts.',
                'tip' => 'This task opens by itself when you answer "No reply" on a confirmation. It is due 90 minutes after a 2-hour or 4-hour confirmation was due (30 minutes before the shift for the usual 2-hour one), and 15 minutes after the 1-hour busy-day confirmation.',
                'steps' => [
                    $this->shot(
                        'call_screenshot',
                        'Call the employee',
                        'any',
                        'Screenshot that shows the call to the employee (the phone or the call screen with their name and the time).',
                        [
                            'answer_type' => 'choice',
                            'answer_required' => true,
                            'choices' => [
                                ['label' => 'Answered, coming'],
                                ['label' => 'Calling off', 'action' => 'operations_call_off'],
                                ['label' => 'No answer'],
                            ],
                        ],
                    ),
                ],
                'triggers' => [['type' => 'follow_up', 'late' => 15]],
            ],
            [
                'slug' => 'employee-arrived',
                'name' => 'Arrived on time and said hi',
                'category' => 'people',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'When the shift starts, check that the employee arrived and say hi. This replaces the old employee debriefs.',
                'tip' => 'If the employee did not come, choose "Didn\'t come" below: it records the absence in the schedule for you.',
                'steps' => [
                    $this->shot(
                        'arrival_status',
                        'Did the employee arrive?',
                        'any',
                        'Screenshot from the screens that shows yourself and the employee. If the employee did not come, you can leave the screenshot empty.',
                        [
                            'answer_type' => 'choice',
                            'answer_required' => true,
                            'proof_required' => false,
                            'choices' => [
                                ['label' => 'On time'],
                                ['label' => 'Late'],
                                ['label' => 'Didn\'t come, called off', 'action' => 'operations_call_off'],
                                ['label' => 'Didn\'t come, no call no show', 'action' => 'operations_no_show'],
                            ],
                        ],
                    ),
                    $this->step('late_minutes', 'How many minutes late?', [
                        'tip' => 'Only if the employee was late.',
                        'answer_type' => 'number',
                    ]),
                    $this->step('late_reason', 'Why were they late?', [
                        'tip' => 'Only if the employee was late. Write the reason they gave.',
                        'answer_type' => 'text',
                    ]),
                ],
                'triggers' => [['type' => 'shift_start', 'offset' => 0, 'appear' => 15, 'late' => 15]],
            ],
            [
                'slug' => 'register-handover-clock-out',
                'name' => 'Register handover on clock-out',
                'category' => 'people',
                'fill_mode' => 'store_once',
                'description' => 'An employee clocked out. If they were on the register, sign them out and give the register to the next employee.',
                'steps' => $handoverSteps(),
                'triggers' => [['type' => 'clock_out', 'late' => 30]],
            ],
            [
                'slug' => 'happy-birthday',
                'name' => 'Happy birthday',
                'category' => 'people',
                'fill_mode' => 'store_once',
                'description' => 'It is an employee\'s birthday. Say happy birthday in person.',
                'tip' => 'A small thing that people remember. Add a note if you want to remember what you said.',
                'steps' => [
                    $this->shot(
                        'say_happy_birthday',
                        'Say happy birthday',
                        'any',
                        'Screenshot from the screens that shows yourself and the employee.',
                    ),
                ],
                'triggers' => [['type' => 'birthday']],
            ],
            [
                'slug' => 'shift-rating',
                'name' => 'Rate the shift',
                'category' => 'people',
                'fill_mode' => 'store_once',
                'icon' => 'star',
                'overseers' => ['Store Manager'],
                'description' => 'An employee\'s shift ended. Rate it out of 5 and add a note: it stays on the employee\'s record.',
                'steps' => [
                    $this->step('rating', 'How was the employee\'s shift?', [
                        'answer_type' => 'rating',
                        'answer_required' => true,
                    ]),
                    $this->step('note', 'Notes about this shift', [
                        'tip' => 'What went well, what didn\'t. This stays on the employee\'s record.',
                        'answer_type' => 'text',
                    ]),
                ],
                // Appears at the shift end, due an hour later, late two hours after that.
                'triggers' => [['type' => 'shift_end', 'offset' => 60, 'appear' => 60, 'late' => 120]],
            ],

            // ───────────── Store ─────────────
            [
                'slug' => 'store-open-key-out',
                'name' => 'Store open: key out of the lockbox',
                'category' => 'store',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'When the store opens, take the key out of the lockbox.',
                'steps' => [
                    $this->step('key_out_of_lockbox', 'Take the key out of the lockbox', [
                        'tip' => 'Photo or camera screenshot that shows the lockbox open and the key in your hand.',
                        'proof_type' => 'camera_or_photo',
                        'proof_required' => true,
                        'camera_tile' => 'any',
                    ]),
                ],
                'triggers' => [['type' => 'store_open', 'appear' => 30, 'late' => 15]],
            ],
            [
                'slug' => 'store-close-key-in',
                'name' => 'Store close: key back in the lockbox',
                'category' => 'store',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'When the store closes, put the key back in the lockbox.',
                'steps' => [
                    $this->step('key_back_in_lockbox', 'Put the key back in the lockbox', [
                        'tip' => 'Photo or camera screenshot that shows the key inside the lockbox and the lockbox closed.',
                        'proof_type' => 'camera_or_photo',
                        'proof_required' => true,
                        'camera_tile' => 'any',
                    ]),
                ],
                'triggers' => [['type' => 'store_close', 'appear' => 30, 'late' => 30]],
            ],
            [
                'slug' => 'sensor-out-of-range',
                'name' => 'Sensor out of range',
                'category' => 'store',
                'fill_mode' => 'store_once',
                'description' => 'A unit\'s temperature went out of range. Check it and fix it.',
                'tip' => 'Check the unit first, then write what you did. Close the task only when the sensor is back in range.',
                'steps' => [
                    $this->shot('check_unit', 'Check the unit', 'boh', 'Screenshot from the BOH camera that shows the unit and its door.'),
                    $this->step('what_was_done', 'What did you do?', [
                        'tip' => 'Write what was wrong and what you did to fix it.',
                        'answer_type' => 'text',
                        'answer_required' => true,
                    ]),
                    $this->yesNo('back_in_range', 'Is the sensor back in range?'),
                ],
                // No trigger: the sensor source comes later (stage D).
            ],

            // Needed twice a day, by the afternoon and by closing, whoever writes it; report_it lets anyone
            // add one at any time. The dashboard asks for it before a holder of its roles logs out.
            [
                'slug' => 'debrief',
                'icon' => 'clipboard-list',
                'name' => 'Debrief',
                'category' => 'store',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'Tell the next manager and the office how your shift went.',
                'steps' => [
                    $this->step('debrief', 'How did your shift go?', [
                        'tip' => 'What happened, what is still open, and what the next manager needs to know.',
                        'answer_type' => 'text',
                        'answer_required' => true,
                    ]),
                ],
                'triggers' => [
                    ['type' => 'calendar', 'frequency' => 'daily', 'due_time' => '16:00:00', 'appear' => 0, 'late' => 60],
                    ['type' => 'store_close', 'appear' => 240, 'late' => 60],
                    ['type' => 'report_it'],
                ],
            ],

            // ───────────── Cash ─────────────
            // Opening cash, one task per part. All four are due when the store opens and show in this order.
            [
                'slug' => 'opening-register-setup',
                'replaces' => 'opening-cash',
                'name' => 'Register setup',
                'category' => 'cash',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'Prepare the drawer and verify the cash count.',
                'steps' => [
                    $this->done('register_screen_opened', 'Open the register screen'),
                    $this->step('drawer_employee', 'Assign the employee to the drawer', [
                        'answer_type' => 'employee',
                        'answer_required' => true,
                    ]),
                    $this->shot('drawer_count', 'Count all the cash in the drawer on the register', 'register', 'Enter the drawer amount and add a photo of the register screen showing the drawer cash count. If the amount is not this store\'s register float, add a note that explains why.', [
                        'answer_type' => 'money',
                        'answer_required' => true,
                        'check_type' => 'equals_setting',
                        'check_setting' => 'register_float',
                    ]),
                ],
                'triggers' => [['type' => 'store_open', 'appear' => 30, 'late' => 30]],
            ],
            [
                'slug' => 'opening-safe-verification',
                'replaces' => 'opening-cash',
                'name' => 'Safe verification',
                'category' => 'cash',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'Count, verify and secure the safe funds.',
                'steps' => [
                    $this->done('safe_opened', 'Open the safe'),
                    $this->step('safe_counted', 'Count all the money in the safe', [
                        'tip' => 'Enter the amount you counted.',
                        'answer_type' => 'money',
                        'answer_required' => true,
                    ]),
                    $this->done('change_fund_entered', 'Enter the change fund on the register'),
                    $this->shot('change_fund_verified', 'Check that the change fund amount is correct', 'register', 'Add a photo of the register screen showing the assigned change fund.', $this->doneAnswer()),
                    $this->done('money_back_in_safe', 'Return the money to the safe'),
                ],
                'triggers' => [['type' => 'store_open', 'appear' => 30, 'late' => 30]],
            ],
            [
                'slug' => 'opening-deposit',
                'replaces' => 'opening-cash',
                'name' => 'Deposit',
                'category' => 'cash',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'Prepare and confirm the previous night\'s deposit.',
                'steps' => [
                    $this->done('closing_envelopes_counted', 'Count the closing envelopes from last night'),
                    $this->shot('deposit_created', 'Create the deposit in the register', 'register', 'Add a photo of the register screen showing the deposit creation.', $this->doneAnswer()),
                    $this->yesNo('had_tips', 'Did you have any tips?'),
                    $this->step('tips_amount', 'How much were the tips?', [
                        'answer_type' => 'money',
                        'answer_required' => true,
                        'only_if_yes' => 'had_tips',
                    ]),
                    $this->shot('deposit_total', 'Check the deposit total in the register', 'register', 'Enter the total deposit amount and add a photo of the register screen showing the verified total.', [
                        'answer_type' => 'money',
                        'answer_required' => true,
                    ]),
                    $this->done('deposit_total_correct', 'Confirm the deposit total is correct'),
                    $this->done('all_cash_in_bag', 'Confirm all the cash is in the deposit bag'),
                ],
                'triggers' => [['type' => 'store_open', 'appear' => 30, 'late' => 30]],
            ],
            [
                'slug' => 'opening-security-check',
                'replaces' => 'opening-cash',
                'name' => 'Final security check',
                'category' => 'cash',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'Seal, inspect and secure the deposit bag.',
                'steps' => [
                    $this->done('bag_sealed', 'Seal the deposit bag'),
                    $this->shot('bag_information', 'Check the information on the bag', 'boh', 'Add a photo of the deposit bag showing the correct information. This store\'s bank info is shown at the top of the task.', $this->doneAnswer()),
                    $this->done('bag_in_safe', 'Put the deposit bag in the safe'),
                ],
                'triggers' => [['type' => 'store_open', 'appear' => 30, 'late' => 30]],
            ],
            [
                'slug' => 'opening-screens-check',
                'icon' => 'camera',
                'name' => 'Check that all screens are on',
                'category' => 'store',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'Every screen of the store is on and shows a live picture. The drive through is not part of this.',
                'steps' => [
                    $this->shot('all_screens', 'Take a screenshot of every screen', 'all', 'Do this from the Screens page. If a screen is off, turn it on and try again. If it stays off, write a note saying which one and why.', ['proof_type' => 'camera', 'proof_multiple' => true]),
                ],
                'triggers' => [['type' => 'store_open', 'appear' => 30, 'late' => 30]],
            ],
            [
                'slug' => 'cash-check-vs-pos',
                'name' => 'Cash check vs POS',
                'category' => 'cash',
                'fill_mode' => 'store_once',
                'description' => 'Compare yesterday\'s counted cash with what the POS says. The Gateway cash sales and the POS over/short are shown at the top of the task.',
                'tip' => 'If your count is further from the POS than the allowed difference, you must write a note and the task is flagged.',
                'steps' => [
                    $this->step('cash_counted', 'How much cash did you count for yesterday?', [
                        'tip' => 'Enter the total cash you counted. It is compared with yesterday\'s POS cash sales. Outside the allowed difference (±$5 unless the store has another) a note is required.',
                        'answer_type' => 'money',
                        'answer_required' => true,
                        'check_type' => 'within_pos_tolerance',
                    ]),
                ],
                'triggers' => [['type' => 'pos_ready', 'late' => 120]],
            ],
            [
                'slug' => 'report-cash-pull-drop',
                'icon' => 'arrow-down-up',
                'name' => 'Cash pull / drop during the day',
                'category' => 'cash',
                'fill_mode' => 'store_once',
                'description' => 'You took cash out of the register (pull) or put it in the safe (drop).',
                'tip' => 'Count the cash in front of the register and keep the receipt with the cash.',
                'steps' => [
                    $this->shot('pull_drop_amount', 'Count the cash', 'register', 'Screenshot of the register screen showing the pull or drop with the amount.', [
                        'answer_type' => 'money',
                        'answer_required' => true,
                    ]),
                    $this->step('why', 'Why?', [
                        'tip' => 'Needed for a pull.',
                        'answer_type' => 'choice',
                        'choices' => [['label' => 'Too much cash in the drawer'], ['label' => 'Change needed'], ['label' => 'Other']],
                    ]),
                    $this->step('witness', 'Who was with you?', ['answer_type' => 'employee']),
                ],
                'triggers' => [['type' => 'report_it']],
                'report_types' => [['label' => 'Drop'], ['label' => 'Pull', 'approvals' => ['Upper MGMT']]],
            ],
            // Closing cash, one task per part. All three are due when the store closes and show in this order.
            [
                'slug' => 'closing-register',
                'replaces' => 'closing-cash',
                'name' => 'Close register',
                'category' => 'cash',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'Drop the tips, unassign the drawer and do the end-of-day closing.',
                'steps' => [
                    $this->yesNo('had_tips', 'Did you have any tips?'),
                    $this->step('tips_amount', 'How much were the tips?', [
                        'answer_type' => 'money',
                        'answer_required' => true,
                        'only_if_yes' => 'had_tips',
                    ]),
                    $this->step('tip_drop', 'Complete a tip drop with this amount', $this->doneAnswer() + ['only_if_yes' => 'had_tips']),
                    $this->shot('drawer_unassigned', 'Unassign the drawer', 'register', 'Enter the drawer cash amount and add a photo of the register screen showing the drawer unassigned.', [
                        'answer_type' => 'money',
                        'answer_required' => true,
                    ]),
                    $this->shot('end_of_day_closed', 'Complete the end-of-day closing', 'register', 'Add a photo of the register screen showing the end-of-day closing.', $this->doneAnswer()),
                    $this->yesNo('cash_pull', 'Did you need a cash pull?'),
                    $this->step('cash_pull_amount', 'How much was the cash pull?', [
                        'answer_type' => 'money',
                        'answer_required' => true,
                        'only_if_yes' => 'cash_pull',
                    ]),
                ],
                'triggers' => [['type' => 'store_close', 'appear' => 60, 'late' => 30]],
            ],
            [
                'slug' => 'closing-safe',
                'replaces' => 'closing-cash',
                'name' => 'Close safe',
                'category' => 'cash',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'Unassign the safe and record its total.',
                'steps' => [
                    $this->shot('safe_unassigned', 'Unassign the safe', 'register', 'Enter the total safe amount and add a photo of the register screen showing the safe unassigned.', [
                        'answer_type' => 'money',
                        'answer_required' => true,
                    ]),
                ],
                'triggers' => [['type' => 'store_close', 'appear' => 60, 'late' => 30]],
            ],
            [
                'slug' => 'closing-security-check',
                'replaces' => 'closing-cash',
                'name' => 'Closing security check',
                'category' => 'cash',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'Lock the closing envelopes in the safe.',
                'steps' => [
                    $this->done('envelopes_in_safe', 'Put all the closing envelopes inside the safe'),
                    $this->done('safe_secured', 'Close the safe and make sure it is secure'),
                ],
                'triggers' => [['type' => 'store_close', 'appear' => 60, 'late' => 30]],
            ],
            [
                'slug' => 'bank-deposit-day',
                'name' => 'Bank deposit day',
                'category' => 'cash',
                'fill_mode' => 'store_once',
                'description' => 'Take the week\'s envelopes to the bank and keep the proof.',
                'tip' => 'The weekday of the deposit is set per store in the cash settings.',
                'steps' => [
                    $this->shot('week_envelopes', 'The week\'s envelopes', 'boh', 'Screenshot from the BOH camera that shows all the envelopes, with the amounts matching the week.', [
                        'answer_type' => 'money',
                        'answer_required' => true,
                        'proof_multiple' => true,
                    ]),
                    $this->step('bank_receipt', 'Photo of the bank receipt', [
                        'tip' => 'Take a photo of the receipt the bank gave you. The amount and the date must be readable.',
                        'proof_type' => 'photo',
                        'proof_required' => true,
                    ]),
                    $this->step('bank_drop_video', 'Video of the drop at the bank', [
                        'tip' => 'A short video of you putting the deposit in the bank.',
                        'proof_type' => 'video',
                        'proof_required' => true,
                    ]),
                ],
                // Fires on the store's deposit weekday from the cash settings (none set: never).
                'triggers' => [['type' => 'deposit_day', 'due_time' => '17:00:00', 'late' => 120]],
            ],

            // ───────────── Scheduling (weekly, Tue to Mon week) ─────────────
            [
                'slug' => 'daily-hours-validation',
                'name' => 'Validate yesterday\'s hours',
                'category' => 'scheduling',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'Check that yesterday\'s hours of every employee are correct.',
                'tip' => 'Verify the difference between the pre attendance and after attendance',
                'steps' => [
                    $this->step('hours_correct', 'Are all of yesterday\'s hours correct?', [
                        'tip' => 'Screenshot of the hours screen showing yesterday\'s hours of every employee.',
                        'answer_type' => 'boolean',
                        'answer_required' => true,
                        'proof_type' => 'photo',
                        'proof_required' => true,
                    ]),
                ],
                // Edited by the owner (2026-12-17): due 20:00 Damascus time.
                'triggers' => [['type' => 'calendar', 'frequency' => 'daily', 'due_time' => '20:00:00', 'due_zone' => 'Asia/Damascus', 'late' => 120]],
            ],
            [
                'slug' => 'schedule-wednesday-prepare',
                'name' => 'Wednesday: get ready for the schedule',
                'category' => 'scheduling',
                'fill_mode' => 'store_once',
                'roles' => $scheduleRoles,
                'description' => 'Collect what you need before you write next week\'s schedule.',
                'steps' => [
                    $this->step('availability_collected', 'Did you collect the employees\' availability?', [
                        'tip' => 'The proof is a screenshot of you contacting the emp and his availability showing in the screenshot',
                        'answer_type' => 'boolean',
                        'answer_required' => true,
                        'proof_type' => 'photo',
                        'proof_required' => true,
                        'proof_multiple' => true,
                    ]),
                    // Was "projected hours" (old key 13, whose answers are imported here): the slug stays.
                    $this->yesNo('projected_hours_checked', 'Did you check the target labor and overtime for your store for next week?'),
                    $this->step('events_checked', 'Did you check next week\'s events?', [
                        'tip' => 'Add in the note which events are near the store, and add a screenshot of your research, if nothing found put a screenshot that proves that',
                        'answer_type' => 'boolean',
                        'answer_required' => true,
                        'proof_type' => 'photo',
                        'proof_required' => true,
                    ]),
                    $this->step('sales_prediction', 'Sales prediction for next week', [
                        'tip' => 'Write your short sales prediction and why.',
                        'answer_type' => 'text',
                        'answer_required' => true,
                    ]),
                ],
                // Due in the evening, late at the end of the day.
                'triggers' => [['type' => 'calendar', 'frequency' => 'weekly', 'week_days' => [3], 'due_time' => '22:00:00', 'late' => 179]],
            ],
            [
                'slug' => 'schedule-thursday-first-draft',
                'name' => 'Thursday: first draft of the schedule',
                'category' => 'scheduling',
                'fill_mode' => 'store_once',
                'roles' => $scheduleRoles,
                'description' => 'Write next week\'s schedule and send it to the staffing specialist.',
                'steps' => [
                    $this->yesNo('draft_made', 'Did you prepare the schedule for next week?'),
                    $this->yesNo('staffing_specialist_notified', 'Did you notify the staffing specialist?'),
                    $this->yesNo('specialist_notes_applied', 'Did you apply the specialist\'s notes?', 'Answer no if he has not replied yet. Come back to this step once he has.'),
                ],
                'triggers' => [['type' => 'calendar', 'frequency' => 'weekly', 'week_days' => [4], 'due_time' => '21:00:00', 'late' => 179]],
            ],
            [
                'slug' => 'schedule-friday-specialist-check',
                'name' => 'Friday: schedule specialist check',
                'category' => 'scheduling',
                'fill_mode' => 'store_once',
                'roles' => $scheduleRoles,
                'description' => 'Get the schedule checked by the schedule specialist. Due Saturday 03:00 (Damascus time).',
                'steps' => [
                    $this->yesNo('schedule_ready_notified', 'Did you tell the schedule specialist the schedule is ready?', 'This replaces "sent the schedule to the management group".'),
                    $this->yesNo('specialist_agreed', 'Did the specialist agree?'),
                    $this->yesNo('adjustments_made', 'Did you make his adjustments?'),
                    $this->step('draft_sent_to_team', 'Did you send the draft to the team group?', [
                        'answer_type' => 'boolean',
                        'answer_required' => true,
                        'proof_type' => 'photo',
                        'proof_required' => true,
                    ]),
                ],
                'triggers' => [[
                    'type' => 'calendar',
                    'frequency' => 'weekly',
                    'week_days' => [5],
                    'due_time' => '03:00:00',
                    'due_day_offset' => 1,
                    'due_zone' => 'Asia/Damascus',
                    'late' => 60,
                ]],
            ],
            [
                'slug' => 'schedule-weekend-team-changes',
                'name' => 'Weekend: team changes',
                'category' => 'scheduling',
                'fill_mode' => 'store_once',
                'roles' => $scheduleRoles,
                'description' => 'Over the weekend, handle the changes the team asks for and send the official schedule. Due Sunday evening.',
                'steps' => [
                    $this->yesNo('team_asked_changes', 'Did the team ask for changes?'),
                    $this->yesNo('changes_applied', 'Did you apply the changes?'),
                    $this->step('official_copy_sent', 'Did you send the official copy to the team group?', [
                        'answer_type' => 'boolean',
                        'answer_required' => true,
                        'proof_type' => 'photo',
                        'proof_required' => true,
                    ]),
                ],
                // One task per weekend: it appears on Saturday and is due Sunday evening.
                'triggers' => [['type' => 'calendar', 'frequency' => 'weekly', 'week_days' => [6], 'due_day_offset' => 1, 'due_time' => '21:00:00', 'late' => 179]],
            ],

            // ───────────── Existing keys, folded in (triggers come from tasks:import-keys) ─────────────
            [
                'slug' => 'scorecard',
                'name' => 'Scorecard',
                'category' => 'people',
                'fill_mode' => 'each_manager',
                'description' => 'Fill in your scorecard and add it to Paychex.',
                'steps' => [
                    $this->yesNo('scorecard_completed', 'Completed your scorecard?'),
                    $this->yesNo('scorecard_added_to_paychex', 'Added the scorecard to Paychex?'),
                ],
            ],
            [
                'slug' => 'money-owed-turned-off',
                'name' => 'Money owed and items turned off',
                'category' => 'cash',
                'fill_mode' => 'each_manager',
                // Retired: the Money owed, Item turned off, Employee transfer and Sick hours reports are the forms now.
                'active' => false,
                'description' => 'End-of-day check of the money owed to employees and the items you turned off.',
                'steps' => [
                    $this->yesNo('money_owed_ticket_submitted', 'Any money owed? Did you submit a money owed ticket for all of it?'),
                    $this->step('items_turned_off', 'How many items did you turn off today?', [
                        'tip' => 'Enter 0 if none.',
                        'answer_type' => 'number',
                        'answer_required' => true,
                    ]),
                ],
            ],
            [
                'slug' => 'transfer-sick-tickets',
                'name' => 'Employee transfer and sick hours tickets',
                'category' => 'people',
                'fill_mode' => 'each_manager',
                // Retired: the Money owed, Item turned off, Employee transfer and Sick hours reports are the forms now.
                'active' => false,
                'description' => 'Did you submit the tickets for transferred employees and for sick hours?',
                'steps' => [
                    $this->yesNo('employee_transfer_ticket_submitted', 'Did you submit an employee transfer ticket for each employee transferred between stores?'),
                    $this->yesNo('sick_hours_ticket_submitted', 'Did you submit a sick hours ticket for each employee who had sick hours?'),
                ],
            ],
            [
                'slug' => 'inventory-daily',
                'name' => 'Daily inventory',
                'category' => 'inventory',
                'fill_mode' => 'each_manager',
                // Retired: replaced by the A14 inventory and ordering tasks; kept for history and the key import.
                'active' => false,
                'description' => 'Daily inventory, waste and transfers.',
                'steps' => [
                    $this->yesNo('inventory_posted', 'Have you made your inventory and posted it?'),
                    $this->yesNo('waste_checked', 'Have you checked if the waste was entered correctly?'),
                    $this->yesNo('transfers_posted', 'Did you post any transfer in/out in Altametrics and fill out an approval form for it?'),
                ],
            ],
            [
                'slug' => 'inventory-weekly',
                'name' => 'Weekly inventory',
                'category' => 'inventory',
                'fill_mode' => 'each_manager',
                // Retired: replaced by the A14 inventory and ordering tasks; kept for history and the key import.
                'active' => false,
                'description' => 'The weekly inventory.',
                'steps' => [
                    $this->yesNo('weekly_inventory_posted', 'Have you made your weekly inventory and posted it?'),
                ],
            ],
            [
                'slug' => 'blueline-order',
                'name' => 'BlueLine order',
                'category' => 'ordering',
                'fill_mode' => 'each_manager',
                // Active (owner, 2026-12-21): each store's order days come from its old key schedule (tasks:import-keys).
                'description' => 'Submit the BlueLine order on your order day.',
                'steps' => [
                    $this->yesNo('blueline_order_sent', 'Have you submitted your BlueLine order and sent the percentage to the Altametrics group?'),
                ],
            ],
            [
                'slug' => 'pepsi-order',
                'name' => 'Pepsi order',
                'category' => 'ordering',
                'fill_mode' => 'each_manager',
                // Active (owner, 2026-12-21): each store's order days come from its old key schedule (tasks:import-keys).
                'description' => 'Place the Pepsi order on your order day.',
                'steps' => [
                    $this->yesNo('pepsi_order_sent', 'Have you placed your Pepsi order and sent the percentage to the Altametrics group?'),
                ],
            ],
            [
                'slug' => 'labor-and-hours',
                'name' => 'Labor and hours',
                'category' => 'reporting',
                'fill_mode' => 'each_manager',
                'description' => 'The labor cost and the hours so far. The reports read these answers.',
                'steps' => [
                    $this->step('todays_labor_cost', 'What is today\'s labor cost?', ['answer_type' => 'money']),
                    $this->step('yesterdays_labor_cost', 'What is yesterday\'s labor cost?', ['answer_type' => 'money', 'answer_required' => true]),
                    $this->step('normal_hours', 'How many normal hours have you had so far in the schedule?', ['answer_type' => 'decimal', 'answer_required' => true]),
                    $this->step('overtime_hours', 'How many over-time hours have you had so far in the schedule?', ['answer_type' => 'decimal', 'answer_required' => true]),
                ],
            ],
            [
                'slug' => 'store-weekly-checks',
                'name' => 'Weekly store checks',
                'category' => 'store',
                'fill_mode' => 'each_manager',
                'description' => 'Weekly stickers and dough scale check.',
                'steps' => [
                    $this->step('day_dot_stickers', 'Day dot stickers (Making), puffs, stuffed and cookies expiry date', [
                        'tip' => 'Write what you checked and anything that needs to be thrown away.',
                        'answer_type' => 'text',
                        'answer_required' => true,
                    ]),
                    $this->step('dough_scale', 'Dough weight scale (18 oz, 10 oz)', [
                        'tip' => 'Write the weights the scale shows for the 18 oz and 10 oz dough.',
                        'answer_type' => 'text',
                        'answer_required' => true,
                    ]),
                ],
            ],
            [
                'slug' => 'weather-check',
                'name' => 'Weather outlook',
                'category' => 'store',
                'fill_mode' => 'each_manager',
                'description' => 'Check the weather for the next 3 to 5 days and tell your direct manager.',
                'steps' => [
                    $this->yesNo('weather_checked', 'Did you check the weather forecast for the next 3-5 days and any weather alerts that might affect your store or team?', 'Whatever the weather looks like, add it in the note along with where you saw it.'),
                    $this->yesNo('direct_manager_informed', 'Did you inform your direct manager about the weather outlook and any possible issues for your store or team?', 'Add in the note who you informed and what you told them.'),
                ],
            ],
            [
                'slug' => 'dough-and-sauce-counts',
                'name' => 'Dough and sauce counts',
                'category' => 'inventory',
                'fill_mode' => 'each_manager',
                // Retired: replaced by the A14 inventory and ordering tasks; kept for history and the key import.
                'active' => false,
                'description' => 'How much dough and sauce you have now. Dough & Sauce planning reads these answers.',
                'steps' => [
                    $this->step('sauce', 'How many sauce containers do you have now?', ['answer_type' => 'decimal', 'answer_required' => true]),
                    $this->step('dough_10oz', 'How many 10 OZ dough balls do you have now?', ['answer_type' => 'decimal', 'answer_required' => true]),
                    $this->step('dough_18oz', 'How many 18 OZ dough balls do you have now?', ['answer_type' => 'decimal', 'answer_required' => true]),
                ],
            ],
            [
                'slug' => 'shift-notes',
                'name' => 'Shift notes',
                'category' => 'store',
                'fill_mode' => 'each_manager',
                'description' => 'End of your shift: anything you did not report, and anything else you want to say.',
                'steps' => [
                    $this->yesNo('anything_unreported', 'Is there anything you did not report today?', 'Money owed, an item turned off, a transfer, sick hours, waste… If yes, file the report now or write it below.'),
                    $this->step('unreported_details', 'What was not reported?', ['answer_type' => 'text', 'tip' => 'Only if something was not reported.']),
                    $this->step('shift_notes', 'What other things do you want to say about your shift?', ['answer_type' => 'text']),
                ],
            ],


            // ───────────── A14 inventory and ordering (perfect-day-notes/INVENTORY-BUILD-PLAN.md) ─────────────
            [
                'slug' => 'resolve-exception',
                'icon' => 'shield-alert',
                'name' => 'Resolve the exception',
                'category' => 'inventory',
                'fill_mode' => 'store_once',
                'stays_open' => true,
                'overseers' => ['Store Manager'],
                'description' => 'Something in a check did not match. It stays open until you fix it or explain why it is fine.',
                'tip' => 'The note at the top says which task and which rows were flagged.',
                'steps' => [
                    $this->step('what_was_done', 'What did you do about it?', ['answer_type' => 'text', 'answer_required' => true]),
                    $this->yesNo('resolved', 'Is it resolved?'),
                ],
                // No trigger: opened by a flagged row or a failed check.
            ],
            [
                'slug' => 'ds-daily-checklist',
                'icon' => 'clipboard-list',
                'name' => 'Dough and sauce checklist',
                'category' => 'inventory',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'Enough dough and sauce for today, stickers at the make stations, stuffed crust and puffs, the prep picture on the BOH screen, and supervising the prep.',
                'steps' => [
                    $this->step('dough_sauce_on_hand', 'Is there enough dough and sauce for today?', [
                        'tip' => 'Count what is usable now. Each row shows the usage expected today; if you have less, enter the prep needed. Dough & Sauce planning reads these counts.',
                        'answer_type' => 'item_list', 'answer_required' => true,
                        'item_source' => 'dough_sauce', 'item_value_label' => 'On hand (usable)', 'item_second_label' => 'Prep needed',
                        'item_flag_rule' => 'below_expected',
                    ]),
                    $this->step('stickers_correct', 'Are the stickers correct on every ingredient at the make stations?', [
                        'tip' => 'Check every ingredient against the labeling standard. List anything wrong below and fix it.',
                        'answer_type' => 'choice', 'answer_required' => true,
                        'proof_type' => 'camera', 'proof_required' => true, 'camera_tile' => 'making',
                        'choices' => [['label' => 'All correct'], ['label' => 'Exceptions found']],
                    ]),
                    $this->step('sticker_exceptions', 'Sticker exceptions', [
                        'tip' => 'Only if you found exceptions: the ingredient, what was wrong in the note, and mark it corrected.',
                        'answer_type' => 'item_list', 'item_source' => 'free', 'item_flag_rule' => 'unresolved',
                        'exception' => 'resolve-exception',
                    ]),
                    $this->step('stuffed_crust_puffs', 'Is there enough stuffed crust and prepared puffs for today?', [
                        'tip' => 'Enter any shortage and the extra prep needed. 0 when there is enough.',
                        'answer_type' => 'item_list', 'answer_required' => true,
                        'item_source' => 'fixed', 'item_value_label' => 'Shortage', 'item_second_label' => 'Extra prep needed',
                        'item_flag_rule' => 'value_positive',
                        'items' => [['label' => 'Stuffed crust'], ['label' => 'Prepared puffs']],
                    ]),
                    $this->shot('prep_picture_on_boh', 'Is the picture of the dough and sauce prep amounts on the BOH screen?', 'boh', 'Screenshot from the BOH camera that shows the picture on the screen, visible to the team.', [
                        'answer_type' => 'boolean', 'answer_required' => true,
                    ]),
                    $this->step('supervised_prep', 'Were you there while the team made dough and sauce?', [
                        'tip' => 'Supervise the ingredient usage. Note any correction you made.',
                        'answer_type' => 'boolean', 'answer_required' => true,
                        'proof_type' => 'camera', 'camera_tile' => 'making',
                    ]),
                ],
                'triggers' => [['type' => 'store_open', 'offset' => 90, 'appear' => 60, 'late' => 60]],
            ],
            [
                'slug' => 'ds-pressed-dough-noon',
                'icon' => 'clock',
                'name' => 'Pressed dough ready by noon',
                'category' => 'inventory',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'At least 85% of the projected pressed dough must be ready before 12:00.',
                'tip' => 'Each row shows the projected need in dough balls. 85% of the total, saved before 12:00, passes; 84% does not. Without a projection the task is flagged.',
                'steps' => [
                    $this->step('pressed_dough_ready', 'How much pressed dough is ready?', [
                        'answer_type' => 'item_list', 'answer_required' => true,
                        'proof_type' => 'camera', 'camera_tile' => 'making',
                        'item_source' => 'pressed_dough', 'item_value_label' => 'Ready',
                        'check_type' => 'percent_of_target', 'check_percent' => 85,
                        'exception' => 'resolve-exception',
                    ]),
                ],
                'triggers' => [['type' => 'calendar', 'frequency' => 'daily', 'due_time' => '12:00:00', 'appear' => 240, 'late' => 0]],
            ],
            [
                'slug' => 'hnr-daily',
                'icon' => 'flame',
                'name' => 'HNR+ check',
                'category' => 'inventory',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'Count the Cres Core, match the sticker IDs with Real-Time Inventory, and tell the team what to stage.',
                'steps' => [
                    $this->step('cres_core_count', 'How many items are in the Cres Core?', [
                        'answer_type' => 'item_list', 'answer_required' => true,
                        'item_source' => 'hnr_items', 'item_value_label' => 'Count',
                    ]),
                    $this->step('sticker_ids_match', 'Do the sticker IDs match Real-Time Inventory on the register?', [
                        'answer_type' => 'choice', 'answer_required' => true,
                        'proof_type' => 'camera', 'camera_tile' => 'register',
                        'choices' => [['label' => 'All match'], ['label' => 'Mismatches']],
                    ]),
                    $this->step('sticker_id_mismatches', 'Sticker ID mismatches', [
                        'tip' => 'Only if something did not match: the item, both IDs in the note, and mark it resolved once it matches what is physically there.',
                        'answer_type' => 'item_list', 'item_source' => 'free', 'item_flag_rule' => 'unresolved',
                        'exception' => 'resolve-exception',
                    ]),
                    $this->step('staging_instructions', 'How many of each item did you tell the team to stage?', [
                        'answer_type' => 'item_list', 'answer_required' => true,
                        'item_source' => 'hnr_items', 'item_value_label' => 'Cres Core', 'item_second_label' => 'Ready Rack',
                    ]),
                ],
                'triggers' => [['type' => 'store_open', 'offset' => 60, 'appear' => 30, 'late' => 30]],
            ],
            [
                'slug' => 'hnr-waste-check',
                'icon' => 'trash-2',
                'name' => 'HNR+ waste check',
                'category' => 'inventory',
                'fill_mode' => 'store_once',
                'description' => 'Every 30 minutes: waste what must be wasted and record it. Record 0 when you checked and nothing was wasted.',
                'tip' => 'This is the Waste Tracker. Each 30-minute check is its own task; a missed one stays missed even if the next one is done.',
                'steps' => [
                    $this->step('wasted', 'What did you waste?', [
                        'answer_type' => 'item_list', 'answer_required' => true,
                        'item_source' => 'hnr_items', 'item_value_label' => 'Wasted',
                    ]),
                ],
                'triggers' => [['type' => 'interval', 'repeat_minutes' => 30, 'late' => 15]],
            ],
            [
                'slug' => 'pi-portioning',
                'icon' => 'users',
                'name' => 'Cups and scoops check',
                'category' => 'inventory',
                'fill_mode' => 'store_once',
                'description' => 'Ask the employee at the make station to show the right cups and scoops for each pizza type.',
                'steps' => [
                    $this->step('employee_checked', 'Who did you check?', ['answer_type' => 'employee', 'answer_required' => true]),
                    $this->step('portioning_result', 'Did they use the right cups and scoops?', [
                        'answer_type' => 'choice', 'answer_required' => true,
                        'proof_type' => 'camera', 'camera_tile' => 'making',
                        'choices' => [['label' => 'All correct'], ['label' => 'Coached']],
                    ]),
                    $this->step('portioning_coaching', 'What did you correct?', [
                        'tip' => 'Only if you coached: the pizza type, and what was corrected in the note.',
                        'answer_type' => 'item_list', 'item_source' => 'free',
                    ]),
                ],
                'triggers' => [['type' => 'calendar', 'frequency' => 'daily', 'due_time' => '15:00:00', 'late' => 120]],
            ],
            [
                'slug' => 'pi-inventory-count',
                'icon' => 'package',
                'name' => 'Inventory count',
                'category' => 'inventory',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'Supervise the count, include the make-station items, check the units in Altametrics and recount every Warning.',
                'tip' => 'The count itself is entered in Inventory on the dashboard (daily, weekly or period).',
                'steps' => [
                    $this->yesNo('supervised_count', 'Were you there while the inventory was counted?'),
                    $this->step('make_station_items', 'Make-station items counted and weighed', [
                        'tip' => 'Each item at the make stations: the count and the weight. Include them once, not twice.',
                        'answer_type' => 'item_list', 'item_source' => 'free', 'item_value_label' => 'Count', 'item_second_label' => 'Weight',
                    ]),
                    $this->step('units_correct', 'Are the quantities and units right in Altametrics?', [
                        'tip' => 'Check each item\'s case, bag or lb unit and its conversion. One conversion does not fit every item.',
                        'answer_type' => 'choice', 'answer_required' => true,
                        'choices' => [['label' => 'All right'], ['label' => 'Fixed some']],
                    ]),
                    $this->step('unit_fixes', 'Units you fixed', [
                        'tip' => 'Only if you fixed some: the item, what was wrong in the note, and mark it fixed.',
                        'answer_type' => 'item_list', 'item_source' => 'free', 'item_flag_rule' => 'unresolved',
                        'exception' => 'resolve-exception',
                    ]),
                    $this->step('warnings_recounted', 'Did you recount every item Altametrics flagged as a Warning?', [
                        'tip' => 'The item, what was counted first and your recount. Mark it confirmed once the right number is in. A difference that is not confirmed stays open.',
                        'answer_type' => 'item_list', 'item_source' => 'free', 'item_value_label' => 'Initial', 'item_second_label' => 'Recount',
                        'item_flag_rule' => 'second_differs',
                        'exception' => 'resolve-exception',
                    ]),
                    $this->step('inventory_submitted', 'Is the inventory submitted in Altametrics?', [
                        'tip' => 'Choosing "Submitted" opens the usage review, due a day later.',
                        'answer_type' => 'choice', 'answer_required' => true,
                        'choices' => [['label' => 'Submitted', 'follow_up' => 'pi-usage-review', 'minutes' => 1440], ['label' => 'Not yet']],
                    ]),
                ],
                // Per store schedules (daily, weekly, period) come from the old key 17 / 18 schedules (tasks:import-keys) or the head.
            ],
            [
                'slug' => 'pi-usage-review',
                'icon' => 'clipboard-list',
                'name' => 'Usage review',
                'category' => 'inventory',
                'fill_mode' => 'store_once',
                'description' => 'Review the item usage of the inventory that was just submitted and flag anything unusual.',
                'steps' => [
                    $this->yesNo('usage_reviewed', 'Did you review the item usage in Altametrics?'),
                    $this->step('unusual_usage', 'Unusual usage to investigate', [
                        'tip' => 'The item, its usage, and what you will check in the note.',
                        'answer_type' => 'item_list', 'item_source' => 'free', 'item_value_label' => 'Usage',
                    ]),
                ],
                'triggers' => [['type' => 'follow_up', 'late' => 240]],
            ],
            [
                'slug' => 'or-daily-updates',
                'icon' => 'message-square-warning',
                'name' => 'Ordering updates',
                'category' => 'ordering',
                'fill_mode' => 'store_once',
                'description' => 'The Blue Line review group on WhatsApp and the announcements on the dashboard and WhatsApp.',
                'steps' => [
                    $this->yesNo('bl_group_checked', 'Did you check the Altametrics Review Group on WhatsApp for Blue Line ordering and inventory updates?'),
                    $this->step('bl_updates', 'Updates that affect your store', ['answer_type' => 'text', 'tip' => 'Leave empty if none.']),
                    $this->yesNo('announcements_checked', 'Did you check the announcements on the dashboard and on WhatsApp?'),
                    $this->step('announcement_changes', 'Changes to ordering, receiving or inventory', ['answer_type' => 'text', 'tip' => 'Leave empty if none.']),
                ],
                'triggers' => [['type' => 'calendar', 'frequency' => 'daily', 'due_time' => '12:00:00', 'late' => 120]],
            ],
            [
                'slug' => 'or-receive-order',
                'icon' => 'truck',
                'name' => 'Receive the order',
                'category' => 'ordering',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'Check the delivery date, count the order when it arrives and deal with anything short or wrong.',
                'steps' => [
                    $this->step('received_on', 'When did the order arrive?', ['answer_type' => 'date', 'answer_required' => true]),
                    $this->step('delivery_counted', 'Does the delivery match the order?', [
                        'answer_type' => 'choice', 'answer_required' => true,
                        'proof_type' => 'photo', 'proof_required' => true,
                        'tip' => 'Photo of the invoice.',
                        'choices' => [['label' => 'Matches'], ['label' => 'Discrepancies']],
                    ]),
                    $this->step('discrepancies', 'Discrepancies', [
                        'tip' => 'Only if something is short or wrong: the item, ordered and received. Mark it resolved once it is fixed; until then it stays open.',
                        'answer_type' => 'item_list', 'item_source' => 'free', 'item_value_label' => 'Ordered', 'item_second_label' => 'Received',
                        'item_flag_rule' => 'unresolved',
                        'exception' => 'resolve-exception',
                    ]),
                ],
                'triggers' => [['type' => 'order_delivery', 'late' => 60]],
            ],
            [
                'slug' => 'or-pepsi-check',
                'icon' => 'shopping-cart',
                'name' => 'Pepsi order check',
                'category' => 'ordering',
                'fill_mode' => 'store_once',
                'description' => 'Three days before the order deadline: check your Pepsi supplier\'s order deadline and delivery date.',
                'tip' => 'Your supplier (PepsiCo or G&J) is shown on the task. If a date changed, enter the new one so the next check moves with it.',
                'steps' => [
                    $this->yesNo('supplier_checked', 'Did you check the order deadline and delivery date with your supplier?'),
                    $this->step('order_deadline', 'Order deadline', ['answer_type' => 'date', 'answer_required' => true]),
                    $this->step('delivery_date', 'Delivery date', ['answer_type' => 'date', 'answer_required' => true]),
                ],
                'triggers' => [['type' => 'supplier_cutoff', 'supplier' => 'pepsi', 'offset' => -4320, 'late' => 240]],
            ],
            [
                'slug' => 'or-pepsi-daily',
                'icon' => 'calendar-days',
                'name' => 'Pepsi date changes',
                'category' => 'ordering',
                'fill_mode' => 'store_once',
                'description' => 'Every day: did your Pepsi supplier change the order deadline or the delivery date?',
                'steps' => [
                    $this->step('dates_changed', 'Did the order deadline or delivery date change?', [
                        'answer_type' => 'choice', 'answer_required' => true,
                        'choices' => [['label' => 'No change'], ['label' => 'Changed']],
                    ]),
                    $this->step('new_deadline', 'New order deadline', ['answer_type' => 'date', 'tip' => 'Only if it changed.']),
                    $this->step('new_delivery_date', 'New delivery date', ['answer_type' => 'date', 'tip' => 'Only if it changed.']),
                ],
                'triggers' => [['type' => 'calendar', 'frequency' => 'daily', 'due_time' => '12:00:00', 'late' => 120]],
            ],

            // ───────────── Report it ─────────────
            [
                'slug' => 'report-free-item',
                'icon' => 'hand-coins',
                'name' => 'Gave employees a free item',
                'category' => 'store',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'You gave one or more employees a pizza or another item for free.',
                'steps' => [
                    $this->step('item', 'What did you give?', ['answer_type' => 'text', 'answer_required' => true, 'tip' => 'For example: 2 pepperoni pizzas.']),
                    $this->step('cost', 'How much did it cost?', ['answer_type' => 'money', 'answer_required' => true, 'tip' => 'The total for everything you gave.']),
                    $this->step('employees', 'Who got it? (optional)', ['answer_type' => 'item_list', 'item_source' => 'employees']),
                    $this->step('why', 'Why?', ['answer_type' => 'text', 'answer_required' => true]),
                ],
                'triggers' => [['type' => 'report_it']],
            ],
            [
                'slug' => 'report-voided-order',
                'icon' => 'receipt',
                'name' => 'Voided an order',
                'category' => 'store',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'You voided an order in the POS.',
                'steps' => [
                    $this->step('order_id', 'What is the order ID?', ['answer_type' => 'text', 'answer_required' => true]),
                    $this->step('why', 'Why was it voided?', ['answer_type' => 'text', 'answer_required' => true]),
                ],
                'triggers' => [['type' => 'report_it']],
            ],
            // The old "Urgent Action Record" form: its four closings are one report with a type each.
            [
                'slug' => 'report-store-closed',
                'icon' => 'clock',
                'name' => 'Store or online closed',
                'category' => 'store',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'You turned online ordering off, or the store opened late, closed early or closed.',
                'steps' => $this->urgentActionSteps(),
                'triggers' => [['type' => 'report_it']],
                'report_types' => ['Closing online', 'Closing store early', 'Opening late', 'Closing restaurant'],
            ],
            [
                'slug' => 'report-menu-change',
                'icon' => 'clipboard-list',
                'name' => 'Menu Manager change',
                'category' => 'store',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'You changed something in Menu Manager. If you ran out of an item, use "Item turned off".',
                'steps' => [
                    $this->step('change', 'What did you change?', ['answer_type' => 'text', 'answer_required' => true]),
                    ...$this->urgentActionSteps(),
                ],
                'triggers' => [['type' => 'report_it']],
            ],
            [
                'slug' => 'report-urgent-blueline',
                'icon' => 'shopping-cart',
                'name' => 'Urgent BlueLine order',
                'category' => 'ordering',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'You placed a BlueLine order outside your order day.',
                'steps' => $this->urgentActionSteps(),
                'triggers' => [['type' => 'report_it']],
            ],
            [
                'slug' => 'report-pay-out',
                'icon' => 'wallet',
                'name' => 'Pay Out',
                'category' => 'cash',
                'fill_mode' => 'store_once',
                'overseers' => ['Store Manager'],
                'description' => 'You paid for something with cash from the store.',
                'steps' => [
                    $this->step('amount', 'How much?', ['answer_type' => 'money', 'answer_required' => true]),
                    ...$this->urgentActionSteps(),
                ],
                'triggers' => [['type' => 'report_it']],
            ],
            [
                'slug' => 'report-money-owed',
                'icon' => 'hand-coins',
                'name' => 'Money owed',
                'category' => 'cash',
                'fill_mode' => 'store_once',
                'description' => 'The store owes an employee money, for example a missed tip or something they paid for. Pick the type; each type has its own approver.',
                'steps' => [
                    $this->step('employee', 'Which employee is owed money?', ['answer_type' => 'employee', 'answer_required' => true]),
                    $this->step('amount', 'How much is owed?', ['answer_type' => 'money', 'answer_required' => true]),
                    $this->step('why', 'Why is it owed?', ['answer_type' => 'text', 'answer_required' => true, 'tip' => 'What happened, in a few words.']),
                    $this->step('happened_on', 'When did it happen?', ['answer_type' => 'date', 'answer_required' => true]),
                    $this->step('receipt', 'Receipt', ['tip' => 'A photo of the receipt, if there is one.', 'proof_type' => 'camera_or_photo', 'camera_tile' => 'any']),
                ],
                'triggers' => [['type' => 'report_it']],
                // The head edits the types; each type names who must OK it.
                'report_types' => [
                    ['label' => 'Missed tip', 'approvals' => ['Upper MGMT']],
                    ['label' => 'Paid an expense', 'approvals' => ['Upper MGMT']],
                    ['label' => 'Short paycheck', 'approvals' => ['Upper MGMT']],
                    ['label' => 'Other', 'approvals' => ['Upper MGMT']],
                ],
            ],
            [
                'slug' => 'report-item-turned-off',
                'icon' => 'package-x',
                'name' => 'Item turned off',
                'category' => 'store',
                'fill_mode' => 'store_once',
                'description' => 'You took an item off the menu. A "Turn it back on" task stays open until it is back.',
                'steps' => [
                    $this->step('item_name', 'Which item did you turn off?', ['answer_type' => 'text', 'answer_required' => true]),
                    $this->step('reason', 'Why?', [
                        'answer_type' => 'choice', 'answer_required' => true,
                        'choices' => [['label' => 'Out of stock'], ['label' => 'Equipment down'], ['label' => 'Quality problem'], ['label' => 'Other']],
                    ]),
                    $this->step('expected_back', 'When do you expect it back?', ['answer_type' => 'date']),
                    $this->step('back_on', 'Is it back on already?', [
                        'answer_type' => 'choice', 'answer_required' => true,
                        'choices' => [['label' => 'Not yet', 'follow_up' => 'turn-item-back-on'], ['label' => 'Yes, it is back on']],
                    ]),
                ],
                'triggers' => [['type' => 'report_it']],
            ],
            [
                'slug' => 'turn-item-back-on',
                'icon' => 'package',
                'name' => 'Turn the item back on',
                'category' => 'store',
                'fill_mode' => 'store_once',
                'stays_open' => true,
                'description' => 'An item is off the menu. Close this once it is back on.',
                'tip' => 'The item is named at the top of the task.',
                'steps' => [
                    $this->yesNo('is_back_on', 'Is the item back on the menu?'),
                ],
                'triggers' => [['type' => 'follow_up']],
            ],
            [
                'slug' => 'report-employee-transfer',
                'icon' => 'arrow-right-left',
                'name' => 'Employee transfer',
                'category' => 'people',
                'fill_mode' => 'store_once',
                'description' => 'An employee worked a shift at another store, or came from one. The Schedule Specialist OKs it.',
                'steps' => [
                    $this->step('employee', 'Which employee?', ['answer_type' => 'employee', 'answer_required' => true]),
                    $this->step('direction', 'Which way?', [
                        'answer_type' => 'choice', 'answer_required' => true,
                        'choices' => [['label' => 'Worked at another store'], ['label' => 'Came from another store']],
                    ]),
                    $this->step('other_store', 'Which store?', ['answer_type' => 'store', 'answer_required' => true]),
                    $this->step('worked_on', 'Which day?', ['answer_type' => 'date', 'answer_required' => true]),
                    $this->step('hours', 'How many hours?', ['answer_type' => 'decimal', 'answer_required' => true]),
                ],
                'triggers' => [['type' => 'report_it']],
                'report_types' => [['label' => 'Employee transfer', 'approvals' => ['Schedule Specialist']]],
            ],
            [
                'slug' => 'report-call-off',
                'icon' => 'user-x',
                'name' => 'Employee called off or did not show',
                'category' => 'people',
                'fill_mode' => 'store_once',
                'description' => 'An employee called off a shift, or did not come and did not call. It is recorded on the shift in the schedule.',
                'tip' => 'Pick the shift from the schedule; the call-off or no-show is saved on that shift.',
                'steps' => [
                    $this->step('employee', 'Which employee?', ['answer_type' => 'employee', 'answer_required' => true]),
                    $this->step('shift', 'Which shift?', ['answer_type' => 'shift', 'answer_required' => true]),
                    $this->step('what_happened', 'What happened?', [
                        'answer_type' => 'choice', 'answer_required' => true,
                        'choices' => [
                            ['label' => 'Called off', 'action' => 'operations_call_off'],
                            ['label' => 'No call, no show', 'action' => 'operations_no_show'],
                        ],
                    ]),
                ],
                'triggers' => [['type' => 'report_it']],
            ],
            [
                'slug' => 'report-employee-note',
                'icon' => 'user-round-pen',
                'name' => 'Employee note',
                'category' => 'people',
                'fill_mode' => 'store_once',
                'description' => 'Something worth keeping about an employee: being late, or anything else. Call-offs and no-shows go through "Employee called off or did not show".',
                'steps' => [
                    $this->step('employee', 'Which employee?', ['answer_type' => 'employee', 'answer_required' => true]),
                    $this->step('minutes_late', 'How many minutes late?', ['answer_type' => 'number', 'tip' => 'Only for Late.']),
                    $this->step('note', 'What happened?', ['answer_type' => 'text', 'answer_required' => true]),
                ],
                'triggers' => [['type' => 'report_it']],
                'report_types' => $this->debriefTypes(),
            ],
            [
                // "Leave a task": made by a manager for the next person, the whole store or one
                // manager (POST /engine/stores/{store}/handovers). Never generated, so no triggers.
                'slug' => 'handover',
                'icon' => 'notebook-pen',
                'name' => 'Task left for you',
                'category' => 'store',
                'fill_mode' => 'store_once',
                'description' => 'A manager left this task for you. Do it, then tell them how it went.',
                'steps' => [
                    $this->step('done_note', 'Anything to tell them back?', ['answer_type' => 'text']),
                    $this->step('photo', 'Photo', ['proof_type' => 'camera_or_photo', 'camera_tile' => 'any']),
                ],
            ],
            [
                'slug' => 'report-sick-hours',
                'icon' => 'heart-pulse',
                'name' => 'Sick hours',
                'category' => 'people',
                'fill_mode' => 'store_once',
                'description' => 'An employee used sick hours. It goes on the payroll list.',
                'steps' => [
                    $this->step('employee', 'Which employee had sick hours?', ['answer_type' => 'employee', 'answer_required' => true]),
                    $this->step('sick_on', 'Which day?', ['answer_type' => 'date', 'answer_required' => true]),
                    $this->step('hours', 'How many sick hours?', ['answer_type' => 'decimal', 'answer_required' => true]),
                    $this->step('doctor_note', 'Doctor\'s note', ['tip' => 'A photo, if there is one.', 'proof_type' => 'camera_or_photo', 'camera_tile' => 'any']),
                ],
                'triggers' => [['type' => 'report_it']],
            ],
            [
                'slug' => 'report-inventory-transfer',
                'icon' => 'truck',
                'name' => 'Inventory transfer in / out',
                'category' => 'inventory',
                'fill_mode' => 'store_once',
                'description' => 'Stock went to another store or came from one. Post it in Altametrics too.',
                'steps' => [
                    $this->step('direction', 'Which way?', [
                        'answer_type' => 'choice', 'answer_required' => true,
                        'choices' => [['label' => 'Out to another store'], ['label' => 'In from another store']],
                    ]),
                    $this->step('other_store', 'Which store?', ['answer_type' => 'store', 'answer_required' => true]),
                    $this->step('items', 'Which items?', [
                        'tip' => 'Each item, the quantity, and its unit (case, bag, lb, each).',
                        'answer_type' => 'item_list', 'answer_required' => true, 'item_source' => 'free', 'item_value_label' => 'Quantity',
                    ]),
                    $this->yesNo('posted', 'Did you post it in Altametrics?'),
                    ...$this->urgentActionSteps(),
                ],
                'triggers' => [['type' => 'report_it']],
            ],
            [
                'slug' => 'report-waste',
                'icon' => 'trash-2',
                'name' => 'Waste outside the 30-minute check',
                'category' => 'inventory',
                'fill_mode' => 'store_once',
                'description' => 'A one-off loss: a dropped tray, a spoiled delivery, an expired product.',
                'steps' => [
                    $this->step('items', 'What was wasted?', [
                        'tip' => 'Each item, the quantity, and its unit.',
                        'answer_type' => 'item_list', 'answer_required' => true, 'item_source' => 'free', 'item_value_label' => 'Quantity',
                    ]),
                    $this->step('why', 'Why?', [
                        'answer_type' => 'choice', 'answer_required' => true,
                        'proof_type' => 'camera_or_photo', 'proof_required' => true, 'camera_tile' => 'any',
                        'tip' => 'A photo of what was wasted.',
                        'choices' => [['label' => 'Dropped'], ['label' => 'Spoiled'], ['label' => 'Expired'], ['label' => 'Wrong order'], ['label' => 'Other']],
                    ]),
                ],
                'triggers' => [['type' => 'report_it']],
            ],
            [
                'slug' => 'report-delivery-problem',
                'icon' => 'truck',
                'name' => 'Delivery problem',
                'category' => 'ordering',
                'fill_mode' => 'store_once',
                'description' => 'A delivery that is not in the orders, or a problem found after receiving. It stays open until it is sorted out.',
                'steps' => [
                    $this->step('vendor', 'Which vendor?', ['answer_type' => 'text', 'answer_required' => true]),
                    $this->step('delivered_on', 'Delivery date', ['answer_type' => 'date', 'answer_required' => true]),
                    $this->step('items', 'What is wrong?', [
                        'tip' => 'Each item: ordered and received. Mark it resolved once it is fixed; until then it stays open.',
                        'answer_type' => 'item_list', 'answer_required' => true, 'item_source' => 'free',
                        'item_value_label' => 'Ordered', 'item_second_label' => 'Received', 'item_flag_rule' => 'unresolved',
                        'exception' => 'resolve-exception',
                    ]),
                    $this->step('invoice', 'Invoice', ['tip' => 'A photo of the invoice.', 'proof_type' => 'photo']),
                ],
                'triggers' => [['type' => 'report_it']],
            ],
            [
                'slug' => 'report-equipment-problem',
                'icon' => 'wrench',
                'name' => 'Equipment problem',
                'category' => 'store',
                'fill_mode' => 'store_once',
                'description' => 'A piece of equipment is down or not working right. It opens a maintenance ticket for the MOS.',
                'steps' => [
                    $this->step('equipment', 'Which equipment?', ['answer_type' => 'text', 'answer_required' => true]),
                    $this->step('problem', 'What is wrong?', [
                        'answer_type' => 'text', 'answer_required' => true,
                        'proof_type' => 'camera_or_photo', 'camera_tile' => 'any',
                    ]),
                    $this->step('ticket', 'Maintenance ticket', [
                        'answer_type' => 'choice', 'answer_required' => true,
                        'choices' => [['label' => 'Open a maintenance ticket', 'action' => 'maintenance_ticket'], ['label' => 'Already reported']],
                    ]),
                ],
                'triggers' => [['type' => 'report_it']],
            ],
            [
                'slug' => 'report-temperature',
                'icon' => 'thermometer',
                'name' => 'Temperature out of range',
                'category' => 'store',
                'fill_mode' => 'store_once',
                'description' => 'A unit is too warm or too cold. Until the sensors are connected, report it here.',
                'steps' => [
                    $this->step('unit', 'Which unit?', ['answer_type' => 'text', 'answer_required' => true]),
                    $this->step('temperature', 'What temperature does it show?', ['answer_type' => 'decimal', 'answer_required' => true]),
                    $this->shot('check_unit', 'Check the unit', 'boh', 'Screenshot from the BOH camera that shows the unit and its door.'),
                    $this->step('what_was_done', 'What did you do?', ['answer_type' => 'text', 'answer_required' => true]),
                    $this->yesNo('back_in_range', 'Is it back in range?'),
                ],
                'triggers' => [['type' => 'report_it']],
            ],
        ];
    }
}
