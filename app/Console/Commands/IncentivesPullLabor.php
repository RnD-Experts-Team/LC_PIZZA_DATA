<?php

namespace App\Console\Commands;

use App\Services\Incentives\HrLaborService;
use App\Services\Incentives\Week;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Daily: Labor % and Overtime hours of the last finished week from the HR
 * project. Never overwrites a number the specialist entered.
 *
 *   php artisan incentives:pull-labor                    (last finished week)
 *   php artisan incentives:pull-labor --week=2026-11-10
 */
class IncentivesPullLabor extends Command
{
    protected $signature = 'incentives:pull-labor {--week= : Tuesday of the week (default: the last finished week)}';

    protected $description = 'Incentives: pull weekly Labor % and Overtime from the HR project';

    public function handle(HrLaborService $hr): int
    {
        $week = $this->option('week')
            ? Week::parse((string) $this->option('week'))
            : Week::parse(Week::containing(CarbonImmutable::today())->start->subWeek()->toDateString());

        try {
            $r = $hr->pull($week);
        } catch (\Throwable $e) {
            $this->error("Week {$week->key()}: " . $e->getMessage());

            return self::FAILURE;
        }

        $this->info("Week {$r['week_start']}: {$r['saved']} saved, {$r['unchanged']} unchanged, " . count($r['stores']) . ' stores.');
        if ($r['kept_specialist']) {
            $this->line('Kept the specialist\'s numbers for: ' . implode(', ', $r['kept_specialist']));
        }
        if ($r['unknown_stores']) {
            $this->warn('HR stores not found here: ' . implode(', ', $r['unknown_stores']));
        }

        return self::SUCCESS;
    }
}
