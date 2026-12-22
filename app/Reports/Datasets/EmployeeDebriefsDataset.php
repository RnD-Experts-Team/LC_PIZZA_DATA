<?php

declare(strict_types=1);

namespace App\Reports\Datasets;

use App\Models\PerfectDay\TaskReportType;
use App\Models\PerfectDay\TaskTemplate;
use App\Reports\Contract\Column;
use App\Reports\Contract\ReportDataset;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Employee notes (the former debriefs): the Perfect Day "Employee note" reports
 * written about employees, cancelled and rejected ones left out; `count` counts
 * them. The key stays `data.employee_debriefs` so saved reports keep working.
 * `type` is the report type's label, which is also what its filter options send.
 */
class EmployeeDebriefsDataset extends ReportDataset
{
    public const KEY = 'data.employee_debriefs';

    private const TEMPLATE_SLUG = 'report-employee-note';

    public function label(): string
    {
        return 'Employee notes';
    }

    public function grain(): array
    {
        return ['store', 'date', 'employee'];
    }

    public function columns(): array
    {
        $types = TaskReportType::query()
            ->whereIn('template_id', TaskTemplate::query()->withTrashed()->where('slug', self::TEMPLATE_SLUG)->select('id'))
            ->orderBy('label')
            ->distinct()
            ->pluck('label')
            ->map(fn (string $label) => ['value' => $label, 'label' => $label])
            ->all();

        return [
            new Column('store', 'Store', 'string', 'task_instances.store_id', groupable: true),
            new Column('date', 'Date', 'date', 'task_instances.business_date', groupable: true),
            new Column('employee', 'Employee', 'integer', 'task_instances.subject_employee_id', groupable: true, aggregations: ['count_distinct']),
            new Column('type', 'Type', 'enum', 'task_report_types.label', options: $types, groupable: true),
            new Column('count', 'Notes', 'integer', 'task_instances.id', filterable: false, measure: true, aggregations: ['count']),
        ];
    }

    public function baseQuery(): Builder
    {
        return DB::table('task_instances')
            ->join('task_templates', 'task_templates.id', '=', 'task_instances.template_id')
            ->leftJoin('task_report_types', 'task_report_types.id', '=', 'task_instances.report_type_id')
            ->where('task_templates.slug', self::TEMPLATE_SLUG)
            ->whereNotIn('task_instances.status', ['cancelled', 'rejected']);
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
