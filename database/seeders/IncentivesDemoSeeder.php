<?php

namespace Database\Seeders;

use App\Models\EnteredKeyValue;
use App\Models\Goal;
use App\Models\GoalMetric;
use App\Models\Incentives\IncAssignment;
use App\Models\Incentives\IncCoverage;
use App\Models\Incentives\IncPerson;
use App\Models\User;
use App\Models\UserStoreRole;
use App\Services\Incentives\DisputeService;
use App\Services\Incentives\EnteredValueService;
use App\Services\Incentives\MonthService;
use App\Services\Incentives\ScoreSources\FixtureScoreSource;
use App\Services\Incentives\ScoreSources\ScoreSource;
use App\Services\Incentives\Week;
use App\Services\Incentives\WeekService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * LOCAL TESTING ONLY. Resets the incentives tables and builds a small world:
 *   stores 99001–99004, people 90001–90007 (ids match the Toolbox demo seeder),
 *   November 2026: 4 weeks published, coverages, disputes (one 13/20 → 16.5),
 *                  LC audit for 3 of 4 stores, still open → ready to lock/finalize
 *   December 2026: week 12-01 published, week 12-08 draft with one missing number.
 *
 *   php artisan db:seed --class=IncentivesDemoSeeder
 */
class IncentivesDemoSeeder extends Seeder
{
    public const STORES = ['99001', '99002', '99003', '99004'];

    public const PEOPLE = [
        90001 => ['Rebecca Moore', 'Store Manager', 3, '2024-03-01'],
        90002 => ['Nadia Hassan', 'Store Manager', 3, '2023-09-15'],
        90003 => ['Omar Khalil', 'Store Manager', 2, '2025-01-10'],
        90004 => ['Sara Lopez', 'Doubler', 2, '2024-06-01'],
        90005 => ['Jack Turner', 'Senior', 3, '2022-01-01'],
        90006 => ['Ali New', 'Store Manager', 2, '2026-12-01'],
    ];

    public function run(): void
    {
        if (app()->environment('production')) {
            $this->command?->error('IncentivesDemoSeeder never runs in production.');

            return;
        }

        config(['incentives.only_stores' => self::STORES]);
        $this->reset();
        $this->usersAndRoles();

        $nov = ['2026-11-03', '2026-11-10', '2026-11-17', '2026-11-24'];
        $dec = ['2026-12-01', '2026-12-08', '2026-12-15', '2026-12-22'];

        $this->writeFixture(array_merge($nov, ['2026-12-01', '2026-12-08']));
        app()->instance(ScoreSource::class, new FixtureScoreSource());

        $months = app(MonthService::class);
        $months->setWeeks('2026-11', $nov);
        $months->setWeeks('2026-12', $dec);

        $this->goals(array_merge($nov, ['2026-12-01', '2026-12-08', '2026-12-15']));
        foreach ($nov as $w) {
            $this->assign($w, false);
        }
        $this->assign('2026-12-01', true);
        $this->assign('2026-12-08', true);

        $weeks = app(WeekService::class);
        foreach (array_merge($nov, ['2026-12-01']) as $w) {
            $weeks->publish(Week::parse($w));
        }

        // Coverages (copies of Toolbox coverages; in real life they arrive by NATS).
        foreach ([
            [9001, '2026-11-12', 90001, 90002],
            [9002, '2026-11-12', 90001, 90003], // two people covered the same day: split
            [9003, '2026-11-19', 90003, 90001],
        ] as [$id, $date, $absent, $by]) {
            IncCoverage::create(['toolbox_coverage_id' => $id, 'date' => $date, 'absent_user_id' => $absent, 'covered_by_user_id' => $by]);
        }

        // LC audit for November: 99004 left empty on purpose (finalize must say so).
        $lc = app(EnteredValueService::class);
        foreach (['99001' => 85, '99002' => 0, '99003' => 60] as $s => $pct) {
            $lc->save($lc->keyId('lc_audit'), $s, '2026-11-01', $pct, 'demo', null);
        }

        // Disputes, as if submitted in the Toolbox.
        $disputes = app(DisputeService::class);
        $d1 = $disputes->ingest(['dispute_id' => 5001, 'store_id' => '99002', 'week_start' => '2026-11-10', 'metrics' => ['hnr'],
            'explanation' => 'HNR+ file had the walk-in cooler outage week.', 'submitted_by_user_id' => 90002,
            'attachments' => [['name' => 'cooler-ticket.pdf', 'url' => 'https://example.test/cooler-ticket.pdf']]]);
        $disputes->decide($d1->items->first(), 'pne_maintenance', 50, 'Maintenance ticket confirmed.');

        $d2 = $disputes->ingest(['dispute_id' => 5002, 'store_id' => '99003', 'week_start' => '2026-11-17', 'metrics' => ['closing', 'portal'],
            'explanation' => 'Online ordering closed because of the POS outage.', 'submitted_by_user_id' => 90003]);
        $disputes->recommend($d2, [['metric' => 'closing', 'category' => 'unexpected_non_pne', 'percent' => 50, 'note' => 'POS vendor outage']]);

        $disputes->ingest(['dispute_id' => 5003, 'store_id' => '99001', 'week_start' => '2026-12-01', 'metrics' => ['portal'],
            'explanation' => 'Portal tablet was broken two days.', 'submitted_by_user_id' => 90001]);

        $this->command?->info('Incentives demo data ready. Set INCENTIVES_SCORE_SOURCE=fixture in .env so the API reads it.');
    }

    private function reset(): void
    {
        Schema::disableForeignKeyConstraints();
        foreach ([
            'inc_audit_log', 'inc_kpi_corrections', 'inc_kpi_results', 'inc_months', 'inc_coverages',
            'inc_assignments', 'inc_people', 'dispute_decisions', 'dispute_items', 'disputes',
            'inc_week_scores', 'inc_score_overrides', 'inc_weeks',
        ] as $t) {
            DB::table($t)->truncate();
        }
        Schema::enableForeignKeyConstraints();

        Goal::query()->whereIn('store_id', self::STORES)->delete();
        EnteredKeyValue::query()->whereIn('store_id', self::STORES)->delete();
        UserStoreRole::query()->whereIn('user_id', array_keys(self::PEOPLE))->delete();
    }

    private function usersAndRoles(): void
    {
        $all = self::PEOPLE + [90007 => ['Gina Group', 'Group Manager', null, '2020-01-01']];
        foreach ($all as $id => [$name]) {
            User::query()->updateOrCreate(['id' => $id], ['name' => $name, 'email' => "demo{$id}@example.test"]);
        }
        $roles = [90001 => '99001', 90002 => '99002', 90003 => '99003', 90004 => '99004', 90006 => '99004'];
        foreach ($roles as $uid => $store) {
            UserStoreRole::query()->create(['id' => 9900000 + $uid, 'user_id' => $uid, 'store_id' => $store, 'role_name' => 'store_manager', 'active' => true]);
        }
        foreach (self::PEOPLE as $id => [$name, $position, $shift, $start]) {
            IncPerson::query()->create(['user_id' => $id, 'name' => $name, 'position' => $position, 'shift' => $shift, 'start_date' => $start, 'active' => true]);
        }
    }

    private function assign(string $week, bool $december): void
    {
        $rows = [[90001, '99001', 7], [90002, '99002', 7], [90003, '99003', 7], [90004, '99004', 4], [90004, '99003', 3], [90005, 'ALL', 7]];
        if ($december) {
            $rows[] = [90006, '99004', 3];
        }
        foreach ($rows as [$uid, $store, $days]) {
            IncAssignment::create(['user_id' => $uid, 'week_start' => $week, 'store_id' => $store, 'days' => $days]);
        }
    }

    /** Goals in the existing goals table, so the goals screen has something to show. */
    private function goals(array $weeks): void
    {
        $metrics = collect(['Labor Floor %' => 18, 'Labor Ceil %' => 21, 'Overtime Hours' => 12, 'Portal %' => 90, 'HNR+ %' => 85, 'Orders vs Sales %' => 30])
            ->mapWithKeys(fn ($v, $name) => [GoalMetric::query()->firstOrCreate(['name' => $name])->id => $v]);

        foreach ($weeks as $w) {
            $week = Week::parse($w);
            foreach (self::STORES as $i => $s) {
                foreach ($metrics as $metricId => $value) {
                    Goal::query()->create([
                        'goal_metric_id' => $metricId, 'store_id' => $s,
                        'week_start_date' => $week->key(), 'week_end_date' => $week->end()->toDateString(),
                        'goal' => $value + $i * 0.5,
                    ]);
                }
            }
        }
    }

    /** Deterministic numbers per store and week, the way the reports would give them. */
    private function writeFixture(array $weeks): void
    {
        $data = [];
        foreach ($weeks as $wi => $w) {
            foreach (self::STORES as $si => $s) {
                $r = fn (int $salt) => (crc32("{$w}|{$s}|{$salt}") % 1000) / 1000; // 0..1
                $labor = round(17 + $r(1) * 6, 1);
                $portal = round(84 + $r(2) * 14, 1);
                $ovs = round(27 + $r(3) * 6, 1);
                $items = $r(4) > 0.8 ? 1 : 0;
                $transfer = $r(5) > 0.85 ? 1 : 0;
                $ot = round(6 + $r(6) * 12, 1);

                $lines = [
                    'labor' => ['goal' => '18–21', 'actual' => $labor, 'points' => $labor >= 18 && $labor <= 21 ? 30 : round(max(0, 30 - abs($labor - 19.5) * 6), 2)],
                    'hnr' => ['goal' => 85, 'actual' => round(78 + $r(7) * 15, 1), 'points' => round(12 + $r(8) * 8, 2)],
                    'orders_vs_sales' => ['goal' => 30, 'actual' => $ovs, 'points' => round(max(0, 15 - abs($ovs - 30)), 2)],
                    'overtime_hours' => ['goal' => 12, 'actual' => $ot, 'points' => $ot <= 12 ? 10 : round(max(0, 10 - ($ot - 12) * 1.5), 2)],
                    'portal' => ['goal' => 90, 'actual' => $portal, 'points' => round(max(0, 10 - max(0, 90 - $portal)), 2)],
                    'transfer_in' => ['goal' => null, 'actual' => $transfer, 'points' => $transfer ? 0 : 7.5],
                    'items_turned_off' => ['goal' => null, 'actual' => $items, 'points' => $items ? 4 : 7.5],
                ];
                $closing = ['online' => 0, 'store' => 0];

                if ($w === '2026-11-10' && $s === '99002') {
                    $lines['hnr'] = ['goal' => 85, 'actual' => 79.0, 'points' => 13]; // the 13/20 → 16.5 example
                }
                if ($w === '2026-11-17' && $s === '99003') {
                    $closing['online'] = 1; // −25, disputed
                }
                if ($w === '2026-12-08' && $s === '99004') {
                    unset($lines['hnr']); // HNR+ file missing: publish is blocked until the specialist fills it
                }

                $data[$w][$s] = ['lines' => $lines, 'closing' => $closing];
            }
        }

        Storage::disk('local')->put(FixtureScoreSource::PATH, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }
}
