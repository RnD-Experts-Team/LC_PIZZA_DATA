<?php

use Illuminate\Support\Facades\Schedule;

// ════════════════════════════════════════════════════════════════════════════════════════════
// DATE HELPERS
// ════════════════════════════════════════════════════════════════════════════════════════════

$yesterday = now()->subDay()->toDateString();
$sevenDaysAgo = now()->subDays(7)->toDateString();

// ════════════════════════════════════════════════════════════════════════════════════════════
// IMPORTS (BACKFILL - 3 PASSES, LAST 7 DAYS)
// ════════════════════════════════════════════════════════════════════════════════════════════

// 9:20 AM ET
Schedule::command("import:backfill --start={$sevenDaysAgo} --end={$yesterday}")
    ->dailyAt('09:20')
    ->timezone('America/New_York')
    ->withoutOverlapping()
    ->onOneServer()
    ->appendOutputTo(storage_path('logs/import-backfill-morning.log'))
    ->name('import-backfill-morning');

// 1:00 PM ET
Schedule::command("import:backfill --start={$sevenDaysAgo} --end={$yesterday}")
    ->dailyAt('13:00')
    ->timezone('America/New_York')
    ->withoutOverlapping()
    ->onOneServer()
    ->appendOutputTo(storage_path('logs/import-backfill-afternoon.log'))
    ->name('import-backfill-afternoon');

// FINAL PASS (last 7 days)
Schedule::command("import:backfill --start={$sevenDaysAgo} --end={$yesterday}")
    ->dailyAt('21:00')
    ->timezone('America/New_York')
    ->withoutOverlapping()
    ->onOneServer()
    ->appendOutputTo(storage_path('logs/import-backfill-final.log'))
    ->name('import-backfill-final');

// LATE CORRECTIONS (days 8-12 back, once a night)
// Refunds and reversals can be posted after a day leaves the 7-day window above; without this
// pass they never reached us (Refunded stayed "No", the Reversal row was missing). Re-importing
// replaces those store-days with the source's current data; the rebuild below re-sums them.
// The gateway keeps a day's report for only about 14 days, so stay short of that.
$lateStart = now()->subDays(12)->toDateString();
$lateEnd = now()->subDays(8)->toDateString();

Schedule::command("import:backfill --start={$lateStart} --end={$lateEnd}")
    ->dailyAt('01:30')
    ->timezone('America/New_York')
    ->withoutOverlapping()
    ->onOneServer()
    ->appendOutputTo(storage_path('logs/import-backfill-late.log'))
    ->name('import-backfill-late');

// ════════════════════════════════════════════════════════════════════════════════════════════
// AGGREGATIONS (REBUILD - AFTER FINAL IMPORT)
// ════════════════════════════════════════════════════════════════════════════════════════════

$aggStart = now()->subDays(7)->toDateString();
$aggEnd = now()->subDay()->toDateString();

// Every pass rebuilds the last 7 days and then every fiscal week, period, quarter and year they
// touch (App\Support\FiscalCalendar), in that order, so the summaries always equal the sum of
// the days — including the current period/quarter/year and any day a late import corrected.
$aggStages = 'hourly,daily,weekly,monthly,quarterly,yearly';

// MORNING PASS
Schedule::command("aggregation:rebuild --start={$aggStart} --end={$aggEnd} --stages={$aggStages}")
    ->dailyAt('10:30')
    ->timezone('America/New_York')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/aggregation-daily-morning.log'))
    ->name('aggregation-daily-morning');

// AFTERNOON PASS
Schedule::command("aggregation:rebuild --start={$aggStart} --end={$aggEnd} --stages={$aggStages}")
    ->dailyAt('13:30')
    ->timezone('America/New_York')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/aggregation-daily-afternoon.log'))
    ->name('aggregation-daily-afternoon');

// LATE CORRECTIONS PASS: re-sums the days 8-12 back that the 01:30 late import refreshed.
Schedule::command("aggregation:rebuild --start={$lateStart} --end={$lateEnd} --stages={$aggStages}")
    ->dailyAt('05:00')
    ->timezone('America/New_York')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/aggregation-late.log'))
    ->name('aggregation-late');

// ════════════════════════════════════════════════════════════════════════════════════════════
// PARTITION SCHEDULES
// ════════════════════════════════════════════════════════════════════════════════════════════

Schedule::command('partition:archive-data')
    ->dailyAt('02:00')
    ->timezone('America/New_York')
    ->withoutOverlapping()
    ->onOneServer()
    ->appendOutputTo(storage_path('logs/partition-archive.log'))
    ->name('partition-archive');

Schedule::command('partition:optimize --analyze')
    ->monthlyOn(1, '05:30')
    ->timezone('America/New_York')
    ->withoutOverlapping()
    ->onOneServer()
    ->appendOutputTo(storage_path('logs/partition-optimize.log'))
    ->name('partition-optimize');

// ════════════════════════════════════════════════════════════════════════════════════════════
// VALIDATION SCHEDULES
// ════════════════════════════════════════════════════════════════════════════════════════════

Schedule::command('validation:check-data')
    ->dailyAt('11:00')
    ->timezone('America/New_York')
    ->withoutOverlapping()
    ->onOneServer()
    ->appendOutputTo(storage_path('logs/validation-check.log'))
    ->name('validation-daily')
    ->onFailure(function () {
        \Illuminate\Support\Facades\Log::error('Data validation failed - check logs');
    });

// ════════════════════════════════════════════════════════════════════════════════════════════
// MAINTENANCE SCHEDULES
// ════════════════════════════════════════════════════════════════════════════════════════════


Schedule::call(function () {
    $logPath = storage_path('logs');
    $files = glob("{$logPath}/*.log");
    $cutoff = now()->subDays(30);

    foreach ($files as $file) {
        if (filemtime($file) < $cutoff->timestamp) {
            @unlink($file);
        }
    }
})
    ->weekly()
    ->tuesdays()
    ->at('01:00')
    ->timezone('America/New_York')
    ->name('clear-old-logs');

Schedule::command('uploads:cleanup-temp')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer()
    ->appendOutputTo(storage_path('logs/cleanup-temp-uploads.log'))
    ->name('cleanup-temp-uploads');
// ════════════════════════════════════════════════════════════════════════════════════════════
// PERFECT DAY: create / cancel / mark-missed task instances, then notify the due and late ones
Schedule::command('tasks:generate')
    ->everyMinute()
    ->timezone('America/New_York')
    ->withoutOverlapping(5)
    ->onOneServer()
    ->name('perfect-day-generate-tasks');

Schedule::command('tasks:send-due-notifications')
    ->everyMinute()
    ->timezone('America/New_York')
    ->withoutOverlapping(5)
    ->onOneServer()
    ->name('perfect-day-due-notifications');

// DATA OUTBOX PUBLISHER
Schedule::command('outbox:publish-pending')
    ->everyMinute()
    ->timezone('America/New_York')
    ->withoutOverlapping()
    ->onOneServer()
    ->name('data-publish-pending');

// REPORT BUILDER: runs and their files are kept 7 days
Schedule::command('reports:prune-runs')
    ->dailyAt('04:00')
    ->timezone('America/New_York')
    ->withoutOverlapping()
    ->onOneServer()
    ->name('report-runs-prune');

// REPORT BUILDER: start the report schedules that are due
Schedule::command('reports:dispatch-due')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->onOneServer()
    ->name('report-schedules-dispatch');

// ════════════════════════════════════════════════════════════════════════════════════════════
// STORE-MANAGER INCENTIVES (weeks run Tuesday..Monday)
// ════════════════════════════════════════════════════════════════════════════════════════════

// Labor % / OT of the last finished week from the HR project (keeps the specialist's numbers).
Schedule::command('incentives:pull-labor')
    ->dailyAt('06:00')
    ->timezone('America/New_York')
    ->withoutOverlapping()
    ->onOneServer()
    ->appendOutputTo(storage_path('logs/incentives.log'))
    ->name('incentives-pull-labor');

// Open the new week as a draft.
Schedule::command('incentives:prepare-week')
    ->weeklyOn(2, '00:30')
    ->timezone('America/New_York')
    ->onOneServer()
    ->appendOutputTo(storage_path('logs/incentives.log'))
    ->name('incentives-prepare-week');

// Remind the specialist of missing targets for next week.
Schedule::command('incentives:remind-targets')
    ->weeklyOn(2, '09:00')
    ->timezone('America/New_York')
    ->onOneServer()
    ->appendOutputTo(storage_path('logs/incentives.log'))
    ->name('incentives-remind-targets');
