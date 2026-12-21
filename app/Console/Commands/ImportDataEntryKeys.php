<?php

namespace App\Console\Commands;

use App\Models\EnteredKeyValue;
use App\Models\KeyStoreRule;
use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskProof;
use App\Models\PerfectDay\TaskStep;
use App\Models\PerfectDay\TaskStepResult;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\PerfectDay\TaskTrigger;
use App\Models\PerfectDay\TaskTriggerWeekDay;
use App\Models\Store;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One-time move of the old data-entry keys into Perfect Day tasks. Idempotent, prints nothing.
 *
 *  a. every store's key_store_rules row becomes a calendar task_triggers row on the target
 *     template (identical schedules of keys that share a template are merged, and a schedule
 *     already covered by a trigger of that template is not added twice). The rules of keys
 *     13 to 16 are not copied: the weekly scheduling tasks keep the catalog's schedule. Rules that already ended are not copied: they can never fire.
 *     A rule without a due time is due at 21:00 and late at 23:59 (store time); one with a due
 *     time is late 60 minutes after it.
 *  b. every entered_key_values row becomes a step result on a `done` instance of that day
 *     (mistaken versions and their corrected_from links included), its attachments become note attachments (kind `attachment`, not proof).
 *
 * Needs PerfectDayCatalogSeeder to have run. Keys 12 (attendance) and 24 (test) are not migrated.
 */
class ImportDataEntryKeys extends Command
{
    protected $signature = 'tasks:import-keys';

    protected $description = 'One-time: copy the old data-entry key schedules and answers into Perfect Day tasks (safe to re-run)';

    /** Old key id => [template slug, step slug]. */
    public const KEY_MAP = [
        7 => ['scorecard', 'scorecard_completed'],
        8 => ['scorecard', 'scorecard_added_to_paychex'],
        9 => ['money-owed-turned-off', 'money_owed_ticket_submitted'],
        10 => ['transfer-sick-tickets', 'employee_transfer_ticket_submitted'],
        11 => ['transfer-sick-tickets', 'sick_hours_ticket_submitted'],
        13 => ['schedule-wednesday-prepare', 'projected_hours_checked'],
        14 => ['schedule-thursday-first-draft', 'draft_made'],
        15 => ['schedule-friday-specialist-check', 'schedule_ready_notified'],
        16 => ['schedule-weekend-team-changes', 'official_copy_sent'],
        17 => ['inventory-daily', 'inventory_posted'],
        18 => ['inventory-weekly', 'weekly_inventory_posted'],
        19 => ['inventory-daily', 'waste_checked'],
        20 => ['inventory-daily', 'transfers_posted'],
        21 => ['blueline-order', 'blueline_order_sent'],
        22 => ['pepsi-order', 'pepsi_order_sent'],
        23 => ['labor-and-hours', 'todays_labor_cost'],
        25 => ['labor-and-hours', 'normal_hours'],
        26 => ['labor-and-hours', 'overtime_hours'],
        27 => ['money-owed-turned-off', 'items_turned_off'],
        28 => ['labor-and-hours', 'yesterdays_labor_cost'],
        29 => ['shift-notes', 'shift_notes'],
        30 => ['store-weekly-checks', 'day_dot_stickers'],
        31 => ['store-weekly-checks', 'dough_scale'],
        32 => ['weather-check', 'weather_checked'],
        33 => ['weather-check', 'direct_manager_informed'],
        34 => ['dough-and-sauce-counts', 'sauce'],
        35 => ['dough-and-sauce-counts', 'dough_10oz'],
        36 => ['dough-and-sauce-counts', 'dough_18oz'],
    ];

    /**
     * Templates whose schedule is the catalog's own (keys 13 to 16 were folded into the weekly
     * scheduling tasks): their old key rules are not copied, only their answers.
     */
    public const OWN_SCHEDULE = [
        'schedule-wednesday-prepare',
        'schedule-thursday-first-draft',
        'schedule-friday-specialist-check',
        'schedule-weekend-team-changes',
    ];

    /**
     * Where an old key's schedule goes when its answers' template is retired: the daily and weekly
     * inventory keys schedule the A14 "Inventory count". Rules of other retired templates (waste,
     * transfers, dough counts) are not copied: the A14 tasks have their own triggers. Blue Line and Pepsi
     * orders are active: each store keeps its own order days.
     */
    public const SCHEDULE_TARGET = [
        17 => 'pi-inventory-count',
        18 => 'pi-inventory-count',
    ];

    /** @var Collection<string, TaskTemplate> slug => template */
    private Collection $templates;

    /** @var array<int, array<string, TaskStep>> template id => step slug => step */
    private array $steps = [];

    /** @var array<string, string> store number => IANA timezone */
    private array $timezones = [];

    public function handle(): int
    {
        $this->loadCatalog();
        $this->loadTimezones();

        DB::transaction(fn () => $this->importRules());
        $this->importValues();

        return self::SUCCESS;
    }

    private function loadCatalog(): void
    {
        $slugs = array_values(array_unique([...array_column(self::KEY_MAP, 0), ...array_values(self::SCHEDULE_TARGET)]));

        $this->templates = TaskTemplate::withTrashed()->whereIn('slug', $slugs)->get()->keyBy('slug');

        $steps = TaskStep::query()->whereIn('template_id', $this->templates->pluck('id'))->get();

        foreach ($steps as $step) {
            $this->steps[$step->template_id][$step->slug] = $step;
        }

        foreach (self::KEY_MAP as $keyId => [$slug, $stepSlug]) {
            $template = $this->templates->get($slug);

            if (! $template || ! isset($this->steps[$template->id][$stepSlug])) {
                throw new \RuntimeException("Key {$keyId} maps to {$slug}/{$stepSlug}, which does not exist: run PerfectDayCatalogSeeder first.");
            }
        }
    }

    private function loadTimezones(): void
    {
        if (Schema::hasTable('stores')) {
            $this->timezones = Store::query()->pluck('timezone', 'store_number')->all();
        }
    }

    // ───────────────────────── a. schedules ─────────────────────────

    private function importRules(): void
    {
        $today = Carbon::today();
        $targets = [];

        foreach (KeyStoreRule::query()->whereIn('key_id', array_keys(self::KEY_MAP))->orderBy('id')->get() as $rule) {
            if (($rule->ends_at && $rule->ends_at->lt($today)) || in_array(self::KEY_MAP[$rule->key_id][0], self::OWN_SCHEDULE, true)) {
                continue;
            }

            $target = $this->templates->get(self::SCHEDULE_TARGET[$rule->key_id] ?? self::KEY_MAP[$rule->key_id][0]);

            // A retired template generates nothing: its schedule has no home.
            if (! $target || ! $target->is_active || $target->trashed()) {
                continue;
            }

            $targets[$target->slug][$rule->store_id][] = $rule;
        }

        foreach ($targets as $slug => $stores) {
            $template = $this->templates->get($slug);

            foreach ($stores as $storeId => $rules) {
                // A rule with a deadline goes first, so a merged schedule keeps it.
                usort($rules, fn (KeyStoreRule $a, KeyStoreRule $b) => [$a->due_time === null, $a->starts_at, $a->key_id]
                    <=> [$b->due_time === null, $b->starts_at, $b->key_id]);

                $existing = TaskTrigger::query()
                    ->with('weekDays')
                    ->where('template_id', $template->id)
                    ->where('store_id', $storeId)
                    ->where('type', 'calendar')
                    ->where('busy_days', 'any')
                    ->get();

                foreach ($rules as $rule) {
                    if ($existing->contains(fn (TaskTrigger $trigger) => $this->covers($trigger, $rule))) {
                        continue;
                    }

                    $existing->push($this->createTrigger($template, $rule));
                }
            }
        }
    }

    private function covers(TaskTrigger $trigger, KeyStoreRule $rule): bool
    {
        if ($trigger->frequency_type !== $rule->frequency_type
            || (int) $trigger->interval !== max(1, (int) $rule->interval)
            || $trigger->ends_at?->toDateString() !== $rule->ends_at?->toDateString()) {
            return false;
        }

        if ($rule->frequency_type === 'weekly') {
            return array_diff($this->ruleWeekDays($rule), $trigger->week_days) === [];
        }

        $int = fn ($value) => $value === null ? null : (int) $value;

        return $int($trigger->month_day) === $int($rule->month_day)
            && $int($trigger->week_of_month) === $int($rule->week_of_month)
            && $int($trigger->week_day) === $int($rule->week_day)
            && $int($trigger->year_month) === $int($rule->year_month);
    }

    /** @return array<int, int> */
    private function ruleWeekDays(KeyStoreRule $rule): array
    {
        return collect($rule->week_days ?? [])->map(fn ($day) => (int) $day)->unique()->sort()->values()->all();
    }

    private function createTrigger(TaskTemplate $template, KeyStoreRule $rule): TaskTrigger
    {
        $trigger = TaskTrigger::query()->create([
            'template_id' => $template->id,
            'store_id' => $rule->store_id,
            'type' => 'calendar',
            'offset_minutes' => 0,
            'appear_before_minutes' => 0,
            // Like the seeded calendar tasks: a rule without a deadline is due in the evening and late
            // at the end of the day; one with a deadline is late an hour after it.
            'late_after_minutes' => $rule->due_time === null ? 179 : 60,
            'frequency_type' => $rule->frequency_type,
            'interval' => max(1, (int) $rule->interval),
            'month_day' => $rule->month_day,
            'week_of_month' => $rule->week_of_month,
            'week_day' => $rule->week_day,
            'year_month' => $rule->year_month,
            'due_time' => $rule->due_time ?? '21:00:00',
            'due_day_offset' => 0,
            'due_zone' => 'store',
            'busy_days' => 'any',
            'starts_at' => $rule->starts_at,
            'ends_at' => $rule->ends_at,
            'is_active' => true,
        ]);

        foreach ($this->ruleWeekDays($rule) as $isoDay) {
            TaskTriggerWeekDay::query()->create(['trigger_id' => $trigger->id, 'iso_day' => $isoDay]);
        }

        $trigger->setRelation('weekDays', $trigger->weekDays()->get());

        return $trigger;
    }

    // ───────────────────────── b. answers ─────────────────────────

    private function importValues(): void
    {
        EnteredKeyValue::query()
            ->whereIn('key_id', array_keys(self::KEY_MAP))
            ->chunkById(500, function ($values) {
                // Ascending id: a corrected row always comes after the row it supersedes.
                foreach ($values as $value) {
                    DB::transaction(fn () => $this->importValue($value));
                }
            });
    }

    private function importValue(EnteredKeyValue $value): void
    {
        [$slug, $stepSlug] = self::KEY_MAP[$value->key_id];
        $template = $this->templates->get($slug);
        $step = $this->steps[$template->id][$stepSlug];

        $when = $value->updated_at ?? $value->created_at;
        $instance = $this->locateInstance($value, $template) ?? $this->createInstance($value, $template, $when);

        if ($instance->status === 'done' && $when && (! $instance->completed_at || $when->gt($instance->completed_at))) {
            $instance->update(['completed_at' => $when, 'completed_by_user_id' => $value->user_id]);
        }

        $result = $this->locateResult($instance->id, $step->id, $value);

        if (! $result) {
            $result = new TaskStepResult();
            $result->forceFill([
                'instance_id' => $instance->id,
                'step_id' => $step->id,
                'user_id' => (int) $value->user_id,
                'value_text' => $value->value_text,
                'value_number' => $value->value_number,
                'value_boolean' => $value->value_boolean,
                'note' => $value->note,
                'is_mistaken' => (bool) $value->is_mistaken,
                'superseded_at' => $value->superseded_at,
                'corrected_from_id' => $this->correctedFromId($value),
                'created_at' => $value->created_at,
                'updated_at' => $value->updated_at,
            ]);
            $result->save();
        }

        foreach ($value->attachments as $attachment) {
            $mime = $attachment->mime_type ?: 'application/octet-stream';

            // Old attachments were files on a note, not proof: they never count towards a required proof.
            TaskProof::query()->firstOrCreate(
                [
                    'result_id' => $result->id,
                    'disk' => $attachment->disk ?: 'public',
                    'file_path' => $attachment->file_path,
                ],
                [
                    'kind' => TaskProof::KIND_ATTACHMENT,
                    'original_name' => $attachment->original_name ?: basename($attachment->file_path),
                    'mime_type' => $mime,
                    'size' => (int) $attachment->size,
                ],
            );
        }
    }

    private function occurrenceKey(EnteredKeyValue $value): string
    {
        return 'cal:'.$value->entry_date->toDateString();
    }

    private function assigneeKey(EnteredKeyValue $value, TaskTemplate $template): int
    {
        return $template->fill_mode === 'each_manager' ? (int) $value->user_id : 0;
    }

    private function locateInstance(EnteredKeyValue $value, TaskTemplate $template): ?TaskInstance
    {
        return TaskInstance::query()
            ->where('template_id', $template->id)
            ->where('store_id', $value->store_id)
            ->where('occurrence_key', $this->occurrenceKey($value))
            ->where('assignee_key', $this->assigneeKey($value, $template))
            ->first();
    }

    private function createInstance(EnteredKeyValue $value, TaskTemplate $template, ?Carbon $when): TaskInstance
    {
        $zone = $this->timezones[$value->store_id] ?? 'America/New_York';
        $date = $value->entry_date->toDateString();
        $startOfDay = Carbon::parse($date, $zone)->startOfDay()->utc();
        $endOfDay = Carbon::parse($date, $zone)->endOfDay()->utc()->startOfSecond();

        return TaskInstance::query()->create([
            'template_id' => $template->id,
            'store_id' => $value->store_id,
            'business_date' => $date,
            'source_type' => 'calendar',
            'occurrence_key' => $this->occurrenceKey($value),
            'assignee_key' => $this->assigneeKey($value, $template),
            'appears_at' => $startOfDay,
            'due_at' => $endOfDay,
            'status' => 'done',
            'completed_by_user_id' => $value->user_id,
            'completed_at' => $when ?? $endOfDay,
        ]);
    }

    /** The result an old row was already imported as: same instance and step, same creation time. */
    private function locateResult(int $instanceId, int $stepId, EnteredKeyValue $value): ?TaskStepResult
    {
        return TaskStepResult::query()
            ->where('instance_id', $instanceId)
            ->where('step_id', $stepId)
            ->where('created_at', $value->created_at)
            ->first();
    }

    private function correctedFromId(EnteredKeyValue $value): ?int
    {
        if (! $value->corrected_from_id) {
            return null;
        }

        $parent = EnteredKeyValue::query()->find($value->corrected_from_id);

        if (! $parent || ! isset(self::KEY_MAP[$parent->key_id])) {
            return null;
        }

        [$slug, $stepSlug] = self::KEY_MAP[$parent->key_id];
        $template = $this->templates->get($slug);
        $instance = $this->locateInstance($parent, $template);

        return $instance
            ? $this->locateResult($instance->id, $this->steps[$template->id][$stepSlug]->id, $parent)?->id
            : null;
    }
}
