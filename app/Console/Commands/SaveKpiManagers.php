<?php

namespace App\Console\Commands;

use App\Rules\BusinessWeekStart;
use App\Services\Kpi\KpiPeriodService;
use App\Support\FiscalCalendar;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/** Keeps who ran each store in an ended week: roles only say who runs it now. */
class SaveKpiManagers extends Command
{
    protected $signature = 'kpi:save-managers {week? : The Tuesday of an earlier week; default the week that just ended}';

    protected $description = 'Save who ran each store in a business week, from Screens and the roles, for the KPI.';

    public function handle(KpiPeriodService $periods): int
    {
        $last = FiscalCalendar::weekStart(now('America/New_York'))->subWeek()->toDateString();
        $week = $this->argument('week') ?? $last;
        Validator::validate(['week' => $week], ['week' => ['bail', 'date_format:Y-m-d', new BusinessWeekStart, "before_or_equal:{$last}"]]);

        $this->info($periods->saveManagers($week) ? "Saved the week of {$week}." : "The week of {$week} is not final in Screens yet.");

        return self::SUCCESS;
    }
}
