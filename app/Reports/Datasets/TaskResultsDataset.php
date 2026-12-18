<?php

declare(strict_types=1);

namespace App\Reports\Datasets;

use App\Reports\Contract\Column;
use App\Reports\Contract\ReportDataset;
use App\Reports\Datasets\Support\Cols;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Answers to Perfect Day task steps (the old data-entry key values). Only current
 * answers: a row marked mistaken has been replaced by its correction. `value` is
 * the number, or 1/0 for a yes/no step; `text` is the written answer and `yes_no`
 * the same yes/no as a flag. An each_manager task has one answer per manager.
 * The key stays `data.key_values` so saved report definitions keep working.
 */
class TaskResultsDataset extends ReportDataset
{
    public const KEY = 'data.key_values';

    public function label(): string
    {
        return 'Task answers';
    }

    public function grain(): array
    {
        return ['store', 'date'];
    }

    public function columns(): array
    {
        return [
            Cols::store('task_instances.store_id'),
            Cols::date('task_instances.business_date'),
            Cols::text('template', 'Task', 'task_templates.name'),
            Cols::text('step', 'Step', 'task_steps.title'),
            // `key` was the old key label; saved reports that group or filter by it now get the step title.
            Cols::text('key', 'Key (step)', 'task_steps.title'),
            new Column(
                'value',
                'Value',
                'number',
                'COALESCE(task_step_results.value_number, task_step_results.value_boolean)',
                measure: true,
                aggregations: ['sum', 'avg', 'min', 'max', 'count'],
            ),
            Cols::text('text', 'Answer text', 'task_step_results.value_text'),
            Cols::flag('yes_no', 'Yes / No', 'task_step_results.value_boolean'),
            new Column('user', 'Answered by (user id)', 'integer', 'task_step_results.user_id', groupable: true, aggregations: ['count_distinct']),
        ];
    }

    public function baseQuery(): Builder
    {
        return DB::table('task_step_results')
            ->join('task_instances', 'task_instances.id', '=', 'task_step_results.instance_id')
            ->join('task_steps', 'task_steps.id', '=', 'task_step_results.step_id')
            ->join('task_templates', 'task_templates.id', '=', 'task_steps.template_id')
            ->where('task_step_results.is_mistaken', false);
    }

    public function storeColumn(): string
    {
        return 'task_instances.store_id';
    }

    public function dateColumn(): string
    {
        return 'task_instances.business_date';
    }

    /** store_id already holds the code. */
    public function storeKeys(array $codes): array
    {
        return $codes;
    }
}
