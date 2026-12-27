<?php

namespace App\Http\Requests\Goals;

use App\Models\Goal;
use App\Models\GoalMetric;
use App\Rules\BusinessWeekStart;
use App\Services\Goals\GoalBulkService;
use App\Support\ScoreGoalMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * POST /goals/bulk {store_ids: [...], goals: [{store_id, goal_metric_id, week_start_date, goal}]}
 *
 * store_ids is there for pizzasys: its rules read store ids from plain keys of
 * the body, not from inside a list, so every store of the rows is listed once
 * at the top and each row's store must be one of them.
 *
 * Every wrong row is reported at once, under goals.N.field, and nothing is saved.
 */
class SaveGoalsBulkRequest extends FormRequest
{
    public const MAX_STORES = 50;

    public const MAX_ROWS = 2000;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $stores = array_values(array_filter((array) $this->input('store_ids', []), 'is_string'));

        return [
            'store_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_STORES],
            'store_ids.*' => ['required', 'string', 'max:50'],
            'goals' => ['required', 'array', 'min:1', 'max:'.self::MAX_ROWS],
            'goals.*' => ['required', 'array'],
            'goals.*.store_id' => ['required', 'string', Rule::in($stores)],
            'goals.*.goal_metric_id' => ['required', 'integer', Rule::in(GoalMetric::query()->pluck('id')->all())],
            'goals.*.week_start_date' => ['bail', 'required', 'date_format:Y-m-d', new BusinessWeekStart],
            'goals.*.goal' => ['present', 'nullable', 'numeric', 'min:0', 'max:99999999999'],
        ];
    }

    public function messages(): array
    {
        return [
            'goals.*.store_id.in' => 'This store is not in store_ids.',
            'goals.*.goal_metric_id.in' => 'This goal metric does not exist.',
            'goals.*.goal.present' => 'Send a number, or null to remove the goal.',
            'goals.*.goal.numeric' => 'The goal must be a number.',
            'goals.*.goal.min' => 'The goal can not be below 0.',
        ];
    }

    public function attributes(): array
    {
        return [
            'goals.*.week_start_date' => 'week start',
            'goals.*.goal' => 'goal',
            'goals.*.store_id' => 'store',
            'goals.*.goal_metric_id' => 'goal metric',
        ];
    }

    public function after(): array
    {
        return [fn (Validator $v) => $this->checkRows($v)];
    }

    protected function failedValidation(ValidatorContract $validator): void
    {
        throw new HttpResponseException(response()->json([
            'message' => 'Some goals are not valid.',
            'errors' => $validator->errors(),
        ], 422));
    }

    /**
     * What needs the other rows or the saved goals: the same goal twice, a
     * percent over 100, a week inside a goal that runs over several weeks, and
     * the labor floor below the ceiling.
     */
    private function checkRows(Validator $v): void
    {
        $errors = $v->errors();
        if ($errors->has('goals') || $errors->has('store_ids')) {
            return;
        }

        $rows = [];
        $seen = [];
        foreach ((array) $this->input('goals') as $i => $row) {
            if (! is_array($row) || $errors->has("goals.{$i}.*") || $errors->has("goals.{$i}")) {
                continue;
            }

            $metric = (int) $row['goal_metric_id'];
            $week = CarbonImmutable::parse($row['week_start_date'])->toDateString();
            $goal = $row['goal'] === null ? null : (float) $row['goal'];
            $key = GoalBulkService::key($row['store_id'], $metric, $week);

            if (isset($seen[$key])) {
                $errors->add("goals.{$i}.goal", 'This goal is in the request twice (same store, metric and week).');

                continue;
            }
            $seen[$key] = true;

            if ($goal !== null && $goal > 100 && ScoreGoalMetrics::isPercent($metric)) {
                $errors->add("goals.{$i}.goal", 'A percent goal can not be over 100.');

                continue;
            }

            $rows[$i] = ['store' => $row['store_id'], 'metric' => $metric, 'week' => $week, 'goal' => $goal];
        }

        if ($rows === []) {
            return;
        }

        $saved = $this->savedGoals($rows);

        foreach ($rows as $i => $row) {
            foreach ($saved[$row['store'].'|'.$row['metric']] ?? [] as $goal) {
                $weekEnd = CarbonImmutable::parse($row['week'])->addDays(6)->toDateString();
                $overlaps = $goal['start'] <= $weekEnd && $goal['end'] >= $row['week'];
                $sameWeek = $goal['start'] === $row['week'] && $goal['end'] === $weekEnd;

                if ($overlaps && ! $sameWeek) {
                    $errors->add("goals.{$i}.week_start_date", "This week is part of a goal from {$goal['start']} to {$goal['end']}. Change or remove that goal first.");
                    unset($rows[$i]);

                    break;
                }
            }
        }

        $this->checkLaborFloorBelowCeiling($errors, $rows, $saved);
    }

    /**
     * @param  array<int, array{store: string, metric: int, week: string, goal: ?float}>  $rows
     * @param  array<string, list<array{start: string, end: string, goal: float}>>  $saved
     */
    private function checkLaborFloorBelowCeiling($errors, array $rows, array $saved): void
    {
        $floorId = ScoreGoalMetrics::IDS['labor_floor'];
        $ceilId = ScoreGoalMetrics::IDS['labor_ceil'];

        $sent = [];
        foreach ($rows as $i => $row) {
            if ($row['metric'] === $floorId || $row['metric'] === $ceilId) {
                $sent[$row['store'].'|'.$row['week']][$row['metric']] = ['row' => $i, 'goal' => $row['goal']];
            }
        }

        foreach ($sent as $storeWeek => $both) {
            [$store, $week] = explode('|', $storeWeek);
            $value = fn (int $metric): ?float => array_key_exists($metric, $both)
                ? $both[$metric]['goal']
                : $this->savedValue($saved[$store.'|'.$metric] ?? [], $week);

            $floor = $value($floorId);
            $ceil = $value($ceilId);

            if ($floor !== null && $ceil !== null && $floor >= $ceil) {
                foreach ($both as $sentRow) {
                    if ($sentRow['goal'] !== null) {
                        $errors->add("goals.{$sentRow['row']}.goal", 'The labor floor must be lower than the labor ceiling.');
                    }
                }
            }
        }
    }

    /** @param  list<array{start: string, end: string, goal: float}>  $goals */
    private function savedValue(array $goals, string $week): ?float
    {
        $weekEnd = CarbonImmutable::parse($week)->addDays(6)->toDateString();
        foreach ($goals as $goal) {
            if ($goal['start'] <= $weekEnd && $goal['end'] >= $week) {
                return $goal['goal'];
            }
        }

        return null;
    }

    /**
     * The saved goals that touch the weeks of $rows, by "store|metric"; the
     * labor floor and ceiling are always read, to compare with the one sent.
     *
     * @param  array<int, array{store: string, metric: int, week: string, goal: ?float}>  $rows
     * @return array<string, list<array{start: string, end: string, goal: float}>>
     */
    private function savedGoals(array $rows): array
    {
        $weeks = array_column($rows, 'week');
        $metrics = array_unique(array_merge(array_column($rows, 'metric'), [ScoreGoalMetrics::IDS['labor_floor'], ScoreGoalMetrics::IDS['labor_ceil']]));

        $saved = [];
        Goal::query()->without('metric')
            ->whereIn('store_id', array_unique(array_column($rows, 'store')))
            ->whereIn('goal_metric_id', $metrics)
            ->where('week_start_date', '<=', CarbonImmutable::parse(max($weeks))->addDays(6)->toDateString())
            ->where('week_end_date', '>=', min($weeks))
            ->orderBy('week_start_date')
            ->get(['store_id', 'goal_metric_id', 'week_start_date', 'week_end_date', 'goal'])
            ->each(function (Goal $g) use (&$saved) {
                $saved[$g->store_id.'|'.(int) $g->goal_metric_id][] = [
                    'start' => $g->week_start_date->toDateString(),
                    'end' => $g->week_end_date->toDateString(),
                    'goal' => (float) $g->goal,
                ];
            });

        return $saved;
    }
}
