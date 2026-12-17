<?php

namespace App\Console\Commands;

use App\Services\Incentives\TargetsService;
use App\Services\Incentives\Week;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Every Tuesday: tells the specialist (INCENTIVES_SPECIALIST_USER_IDS) which
 * stores still lack targets for NEXT week, so they are ready before it starts.
 *
 *   php artisan incentives:remind-targets [--week=2026-12-22]
 */
class IncentivesRemindTargets extends Command
{
    protected $signature = 'incentives:remind-targets {--week= : Tuesday of the week to check (default: next week)}';

    protected $description = 'Incentives: remind the specialist of missing targets';

    public function handle(TargetsService $targets): int
    {
        $week = $this->option('week')
            ? Week::parse((string) $this->option('week'))
            : Week::parse(Week::containing(CarbonImmutable::today())->start->addWeek()->toDateString());

        $missing = $targets->remind($week);
        if ($missing === []) {
            $this->info("Week {$week->key()}: every store has its targets.");
        } else {
            foreach ($missing as $store => $names) {
                $this->line("{$store}: " . implode(', ', $names));
            }
            $this->warn(count($missing) . " store(s) missing targets for {$week->key()}; specialist notified.");
        }

        return self::SUCCESS;
    }
}
