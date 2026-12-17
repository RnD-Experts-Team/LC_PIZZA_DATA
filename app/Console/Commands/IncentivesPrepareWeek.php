<?php

namespace App\Console\Commands;

use App\Models\Incentives\IncWeek;
use App\Services\Incentives\TargetsService;
use App\Services\Incentives\Week;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Every Tuesday: opens the week that starts today as a draft, and lists the
 * stores whose targets are incomplete.
 *
 *   php artisan incentives:prepare-week [--week=2026-12-15]
 */
class IncentivesPrepareWeek extends Command
{
    protected $signature = 'incentives:prepare-week {--week= : Tuesday of the week (default: the week containing today)}';

    protected $description = 'Incentives: open this week as a draft';

    public function handle(TargetsService $targets): int
    {
        $week = $this->option('week')
            ? Week::parse((string) $this->option('week'))
            : Week::containing(CarbonImmutable::today());

        $row = IncWeek::query()->firstOrCreate(['week_start' => $week->key()], ['status' => 'draft', 'version' => 0]);
        $this->info("Week {$week->key()}: " . ($row->wasRecentlyCreated ? 'opened as draft' : "already {$row->status}") . '.');

        $missing = $targets->missing($week);
        $this->line($missing === [] ? 'All stores have their targets.' : 'Targets incomplete: ' . implode(', ', array_keys($missing)));

        return self::SUCCESS;
    }
}
