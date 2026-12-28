<?php

namespace Tests\Feature\Kpi;

use App\Http\Controllers\API\ReportsController;
use App\Models\Kpi\KpiManagerWeek;
use App\Models\Store;
use App\Models\User;
use App\Services\Kpi\HiringLaborClient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\PerfectDay\ApiTestCase;

/**
 * The period KPI and score disputes over HTTP. The weekly store scores are
 * given (their own maths is covered by StoreScoreTest and FinalLaborScoreTest).
 * Period 11 of 2026 is Oct 6 to Nov 2; today is 2026-12-04 (UTC).
 */
class KpiTest extends ApiTestCase
{
    private const A = self::STORE;

    private const B = self::OTHER_STORE;

    private const WEEKS = ['2026-10-06', '2026-10-13', '2026-10-20', '2026-10-27'];

    private bool $laborUnavailable = false;

    /** store => week => [labor score of 30, other score of 70, penalty] */
    private array $scores = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', ['--realpath' => true, '--force' => true, '--path' => array_map(database_path(...), [
            'migrations/2026_12_23_000001_create_goer_reviews_tables.php',
            'migrations/2026_12_23_100000_create_kpi_tables.php',
            'migrations/2026_12_28_100000_add_lc_audits_to_kpi.php',
        ])])->assertExitCode(0);
        Store::create(['id' => 2, 'store_number' => self::B, 'name' => 'Uptown', 'is_active' => true]);
        foreach ([1 => 'Ana', 2 => 'Ben', 3 => 'Cam'] as $id => $name) {
            User::query()->create(['id' => $id, 'name' => $name, 'email' => "{$name}@example.com"]);
        }

        $this->mock(HiringLaborClient::class)->shouldReceive('weeklyFinalLabor')->andReturn([]);
        $reports = $this->mock(ReportsController::class);
        $reports->shouldReceive('weekStoreScores')->andReturnUsing(function (CarbonImmutable $week, ?string $store = null): array {
            $out = [];
            foreach ($this->scores as $number => $weeks) {
                if (($store === null || $store === $number) && isset($weeks[$week->toDateString()])) {
                    [$labor, $other, $penalty] = $weeks[$week->toDateString()];
                    $out[$number] = [
                        'score' => (float) max(0, $labor + $other - $penalty),
                        'has_final_labor' => ! $this->laborUnavailable,
                        'final_labor_unavailable' => $this->laborUnavailable,
                        'details' => [
                            ['key' => 'labor', 'label' => 'Labor', 'score' => $labor, 'max' => 30],
                            ['key' => 'portal', 'label' => 'Portal', 'score' => $other, 'max' => 70],
                        ],
                        'non_negotiable' => ['penalty' => $penalty],
                    ];
                }
            }

            return $out;
        });
    }

    private function score(string $store, float $total, array $weeks = self::WEEKS): void
    {
        foreach ($weeks as $week) {
            $this->scores[$store][$week] = [30, $total - 30, 0];
        }
    }

    private function api(string $method, string $uri, array $data = []): TestResponse
    {
        return $this->json($method, "/api/{$uri}", $data, $this->headers());
    }

    private function manager(string $name): array
    {
        return collect($this->api('GET', 'kpi/2026/11')->assertOk()->json('managers'))->firstWhere('name', $name);
    }

    public function test_the_owners_example_one_day_off_moves_15_percent_of_the_absent_managers_kpi(): void
    {
        $this->score(self::A, 70);
        $this->score(self::B, 40);
        $this->giveRole('Store Manager', self::A, 1);
        $this->giveRole('Store Manager', self::B, 2);
        $this->giveRole('Store Manager', 'all', 3);

        $this->api('POST', 'kpi/flex-days', ['date' => '2026-10-15', 'absent_user_id' => 1, 'covering_user_id' => 2])->assertCreated();

        $this->assertEquals([70, -10.5, 59.5], [$this->manager('Ana')['base'], $this->manager('Ana')['flex'], $this->manager('Ana')['kpi']]);
        $this->assertEquals([40, 10.5, 50.5], [$this->manager('Ben')['base'], $this->manager('Ben')['flex'], $this->manager('Ben')['kpi']]);
        $this->assertCount(2, $this->api('GET', 'kpi/2026/11')->json('managers'), 'a Store Manager of "all" runs no store');

        // A second day is 15% of the same base, and one outside the period does not count.
        $this->api('POST', 'kpi/flex-days', ['date' => '2026-11-02', 'absent_user_id' => 1, 'covering_user_id' => 3])->assertCreated();
        $this->api('POST', 'kpi/flex-days', ['date' => '2026-11-03', 'absent_user_id' => 1, 'covering_user_id' => 2])->assertCreated();
        $this->assertEquals(49, $this->manager('Ana')['kpi']);
        $this->assertEquals(50.5, $this->manager('Ben')['kpi']);
        $this->assertEquals([null, 10.5], [$this->manager('Cam')['base'], $this->manager('Cam')['kpi']]);
    }

    public function test_what_was_paid_stays_while_the_kpi_keeps_changing(): void
    {
        $this->api('POST', 'kpi/2026/11/payments')->assertJsonValidationErrors('period');

        $this->score(self::A, 70);
        $this->score(self::B, 40);
        $this->giveRole('Store Manager', self::A, 1);
        $this->giveRole('Store Manager', self::B, 2);
        $this->assertNull($this->manager('Ana')['paid']);

        $flexDay = $this->api('POST', 'kpi/flex-days', ['date' => '2026-10-15', 'absent_user_id' => 1, 'covering_user_id' => 2])->json('id');
        $this->api('POST', 'kpi/2026/11/payments')->assertCreated()->assertJsonPath('version', 1);

        // A complaint is accepted afterwards: the KPI moves, what was paid does not.
        $this->api('DELETE', "kpi/flex-days/{$flexDay}")->assertOk();
        $ana = $this->manager('Ana');
        $this->assertEquals([70, 59.5, -10.5, 10.5], [$ana['kpi'], $ana['paid']['kpi'], $ana['paid']['flex'], $ana['paid']['difference']]);
        $this->assertEquals(-10.5, $this->manager('Ben')['paid']['difference']);

        // Paying again adds a version and keeps the first. Ben, no longer a manager, still shows what they were paid.
        DB::table('user_store_roles')->where('user_id', 2)->delete();
        $this->api('POST', 'kpi/2026/11/payments')->assertCreated()->assertJsonPath('version', 2);
        $this->assertEquals([2, 0], [$this->manager('Ana')['paid']['version'], $this->manager('Ana')['paid']['difference']]);
        $this->assertEquals([null, 50.5, -50.5], [$this->manager('Ben')['kpi'], $this->manager('Ben')['paid']['kpi'], $this->manager('Ben')['paid']['difference']]);

        $versions = $this->api('GET', 'kpi/2026/11/payments')->assertOk()->json('data');
        $this->assertSame([2, 1], array_column($versions, 'version'));
        $this->assertEquals(['Ana' => 59.5, 'Ben' => 50.5], array_column($versions[1]['managers'], 'kpi', 'name'));
        $this->assertNotNull($versions[0]['saved_by']['user_id']);
        $this->assertSame([], $this->api('GET', 'kpi/2026/10/payments')->json('data'));
    }

    public function test_without_final_labor_the_kpi_still_shows_but_nothing_can_be_paid_on_it(): void
    {
        $this->score(self::A, 70);
        $this->giveRole('Store Manager', self::A, 1);
        $this->laborUnavailable = true;

        $this->api('GET', 'kpi/2026/11')->assertOk()->assertJsonPath('final_labor_unavailable', true)->assertJsonPath('stores.0.kpi', 70);
        $this->api('POST', 'kpi/2026/11/payments')->assertStatus(503);
        $this->assertDatabaseCount('kpi_payments', 0);
    }

    public function test_the_people_to_pick_from_are_names_only(): void
    {
        $people = $this->api('GET', 'kpi/people')->assertOk()->json('data');
        $this->assertContains(['id' => 1, 'name' => 'Ana'], $people);
        $this->assertSame(['id', 'name'], array_keys($people[0]));
    }

    public function test_flex_days_are_checked_and_can_be_removed(): void
    {
        $day = ['date' => '2026-10-15', 'absent_user_id' => 1, 'covering_user_id' => 2];
        $id = $this->api('POST', 'kpi/flex-days', $day)->assertCreated()->json('id');
        $this->api('POST', 'kpi/flex-days', ['covering_user_id' => 3] + $day)->assertJsonValidationErrors('absent_user_id');
        $this->api('POST', 'kpi/flex-days', ['covering_user_id' => 1] + $day)->assertJsonValidationErrors('covering_user_id');
        $this->api('DELETE', "kpi/flex-days/{$id}")->assertOk();
        $this->assertDatabaseCount('kpi_flex_days', 0);
    }

    public function test_a_week_in_two_stores_is_their_average_and_a_move_mixes_the_weeks(): void
    {
        $this->score(self::A, 80);
        $this->score(self::B, 60);
        $this->giveRole('Store Manager', self::A, 1);

        $this->api('PUT', 'kpi/weeks/2026-10-13/stores/'.self::B.'/managers', ['user_ids' => [1]])->assertOk();
        $this->api('PUT', 'kpi/weeks/2026-10-20/stores/'.self::A.'/managers', ['user_ids' => []])->assertOk();
        $this->api('PUT', 'kpi/weeks/2026-10-20/stores/'.self::B.'/managers', ['user_ids' => [1]])->assertOk();

        $ana = $this->manager('Ana');
        $this->assertEquals([80, 70, 60, 80], array_column($ana['weeks'], 'score'));
        $this->assertEquals(72.5, $ana['kpi']);

        $this->api('PUT', 'kpi/weeks/2026-10-14/stores/'.self::B.'/managers', ['user_ids' => [1]])->assertJsonValidationErrors('week_start');
    }

    public function test_the_store_of_the_month_bonus_depends_on_the_doublers_picked_for_that_period(): void
    {
        $this->score(self::A, 80);
        $this->score(self::B, 60);
        $this->giveRole('Store Manager', self::A, 1);
        $this->giveRole('Store Manager', self::A, 2);
        $this->giveRole('Store Manager', self::B, 3);

        $this->api('PUT', 'kpi/2026/11/store-of-month', ['store' => self::B])->assertOk();
        $this->api('PUT', 'kpi/2026/11/store-of-month', ['store' => self::A])->assertOk();
        $this->api('PUT', 'kpi/2026/11/doublers', ['user_ids' => [2]])->assertOk();

        $this->assertEquals([130, 'Store Manager'], [$this->manager('Ana')['kpi'], $this->manager('Ana')['position']]);
        $this->assertEquals([105, 'Doubler'], [$this->manager('Ben')['kpi'], $this->manager('Ben')['position']]);
        $this->assertEquals(60, $this->manager('Cam')['kpi']);
        $this->assertSame([], collect($this->api('GET', 'kpi/2026/10')->json('managers'))->where('position', 'Doubler')->all());

        $this->api('PUT', 'kpi/2026/11/store-of-month', ['store' => null])->assertOk();
        $this->assertEquals(80, $this->manager('Ana')['kpi']);
    }

    public function test_an_lc_audit_is_gained_or_lost_by_everyone_who_ran_the_store_with_the_amount_set_for_each(): void
    {
        $this->score(self::A, 80);
        $this->score(self::B, 60);
        $this->giveRole('Store Manager', self::A, 1);
        $this->giveRole('Store Manager', self::B, 3);
        // Ben ran the store in another week than the audit's.
        $this->api('PUT', 'kpi/weeks/2026-10-27/stores/'.self::A.'/managers', ['user_ids' => [1, 2]])->assertOk();
        $this->assertEquals(['amount' => null, 'earned' => 0, 'stores' => []], $this->manager('Ana')['lc_audit']);

        $this->audit(1, self::A, '2026-10-06', 0, 'FAIL 0.00%');
        $this->audit(2, self::A, '2026-10-12', 74.5, 'PASS');
        $this->audit(3, self::A, '2026-10-20', 0, 'FAIL', 'Self Assessment');
        $this->audit(4, self::A, '2026-11-03', 0, 'FAIL');

        // The latest one counts; what it is worth waits for the amount.
        $ana = $this->manager('Ana')['lc_audit'];
        $this->assertEquals([null, null, 'gain', 2], [$ana['amount'], $ana['earned'], $ana['stores'][0]['result'], $ana['stores'][0]['report_number']]);

        $this->api('PUT', 'kpi/2026/11/lc-audit-amounts', ['amounts' => [['user_id' => 1, 'amount' => 30]]])->assertOk();
        $this->api('PUT', 'kpi/2026/11/lc-audit-amounts', ['amounts' => [['user_id' => 2, 'amount' => 20]]])->assertOk();
        $this->assertEquals([30, 20, 0], [$this->manager('Ana')['lc_audit']['earned'], $this->manager('Ben')['lc_audit']['earned'], $this->manager('Cam')['lc_audit']['earned']]);
        $this->assertEquals(80, $this->manager('Ana')['kpi'], 'the dollars are not part of the KPI');

        // The amount holds for the next periods, never for the ones before.
        $next = collect($this->api('GET', 'kpi/2026/12')->json('managers'))->firstWhere('name', 'Ana')['lc_audit'];
        $this->assertEquals([30, -30, 'loss'], [$next['amount'], $next['earned'], $next['stores'][0]['result']]);
        $this->assertNull(collect($this->api('GET', 'kpi/2026/10')->json('managers'))->firstWhere('name', 'Ana')['lc_audit']['amount']);

        // What was paid keeps its dollars.
        $this->api('POST', 'kpi/2026/11/payments')->assertCreated();
        $this->api('PUT', 'kpi/2026/11/lc-audit-amounts', ['amounts' => [['user_id' => 1, 'amount' => 25]]])->assertOk();
        $this->assertEquals([25, 30], [$this->manager('Ana')['lc_audit']['earned'], $this->manager('Ana')['paid']['lc_audit']]);
        $this->assertEquals(['Ana' => 30, 'Ben' => 20, 'Cam' => 0], array_column($this->api('GET', 'kpi/2026/11/payments')->json('data.0.managers'), 'lc_audit', 'name'));

        // The store's own page has its audit.
        $this->api('GET', 'stores/'.self::A.'/kpi/2026/11')->assertJsonPath('store.lc_audit.rating', 'PASS')->assertJsonPath('store.lc_audit.date', '2026-10-12');
        $this->api('GET', 'stores/'.self::B.'/kpi/2026/11')->assertJsonPath('store.lc_audit', null);
        $this->api('GET', 'kpi/2026/11')->assertJsonPath('stores.0.lc_audit.result', 'gain')->assertJsonPath('stores.1.lc_audit', null);

        $this->api('PUT', 'kpi/2026/11/lc-audit-amounts', ['amounts' => [['user_id' => 1, 'amount' => -5]]])->assertJsonValidationErrors('amounts.0.amount');
        $this->api('PUT', 'kpi/2026/11/lc-audit-amounts', ['amounts' => [['user_id' => 99, 'amount' => 5]]])->assertJsonValidationErrors('amounts.0.user_id');
    }

    public function test_two_audited_stores_are_averaged_and_a_plain_fail_costs_nothing(): void
    {
        $this->score(self::A, 80);
        $this->giveRole('Store Manager', self::A, 1);
        $this->giveRole('Store Manager', self::B, 1);
        $this->api('PUT', 'kpi/2026/11/lc-audit-amounts', ['amounts' => [['user_id' => 1, 'amount' => 30]]])->assertOk();

        $this->audit(1, self::A, '2026-10-08', 90.5, 'A');
        $this->audit(2, self::B, '2026-10-09', 65, 'FAIL');
        $this->assertEquals(15, $this->manager('Ana')['lc_audit']['earned']);

        $this->audit(3, self::B, '2026-11-02', 0, 'FAIL');
        $this->assertEquals(0, $this->manager('Ana')['lc_audit']['earned']);
        $this->assertSame(['gain', 'loss'], array_column($this->manager('Ana')['lc_audit']['stores'], 'result'));
    }

    public function test_weeks_can_be_added_and_removed_and_count_in_one_period_only(): void
    {
        $weeks = fn (int $period): array => array_column($this->api('GET', "kpi/2026/{$period}")->assertOk()->json('weeks'), 'week_start');
        $this->assertSame(self::WEEKS, $weeks(11));

        // Nov 3 comes in from period 12, Oct 6 counts nowhere.
        $this->api('PUT', 'kpi/2026/11/weeks', ['weeks' => ['2026-10-13', '2026-10-20', '2026-10-27', '2026-11-03']])->assertOk();
        $this->assertSame(['2026-10-13', '2026-10-20', '2026-10-27', '2026-11-03'], $weeks(11));
        $this->assertSame(['2026-11-10', '2026-11-17', '2026-11-24'], $weeks(12));
        $this->assertNotContains('2026-10-06', $weeks(10));

        // Putting them back restores both periods and leaves nothing behind.
        $this->api('PUT', 'kpi/2026/11/weeks', ['weeks' => self::WEEKS])->assertOk();
        $this->assertSame(self::WEEKS, $weeks(11));
        $this->assertContains('2026-11-03', $weeks(12));
        $this->assertDatabaseCount('kpi_week_overrides', 0);

        // Period 12 takes a week period 11 had borrowed back again.
        $this->api('PUT', 'kpi/2026/11/weeks', ['weeks' => [...self::WEEKS, '2026-11-03']])->assertOk();
        $this->api('PUT', 'kpi/2026/12/weeks', ['weeks' => ['2026-11-03', '2026-11-10', '2026-11-17', '2026-11-24']])->assertOk();
        $this->assertSame(self::WEEKS, $weeks(11));

        $this->api('PUT', 'kpi/2026/11/weeks', ['weeks' => ['2026-10-07']])->assertJsonValidationErrors('weeks.0');
        $this->api('GET', 'kpi/2026/14')->assertNotFound();
    }

    public function test_a_week_that_has_not_ended_is_listed_but_not_counted(): void
    {
        $this->score(self::A, 80, ['2026-11-24']);
        $this->score(self::A, 20, ['2026-12-01']);
        $this->api('PUT', 'kpi/2026/12/weeks', ['weeks' => ['2026-11-24', '2026-12-01']])->assertOk();

        $response = $this->api('GET', 'kpi/2026/12')->assertOk();
        $this->assertSame([true, false], array_column($response->json('weeks'), 'is_over'));
        $this->assertEquals(80, $response->json('stores.0.kpi'));
    }

    public function test_a_dispute_gives_back_its_share_and_can_be_decided_again(): void
    {
        $this->score(self::A, 80);
        $this->scores[self::A]['2026-10-13'] = [10, 60, 35];
        $kpi = fn (): array => $this->api('GET', 'stores/'.self::A.'/kpi/2026/11')->assertOk()->json('store');
        $this->assertEquals([(80 * 3 + 35) / 4, 35], [$kpi()['kpi'], $kpi()['weeks'][1]['final_score']]);

        $id = $this->dispute()->assertCreated()->assertJsonPath('status', 'pending')->json('id');
        $this->assertEquals(35, $kpi()['weeks'][1]['final_score'], 'a pending dispute changes nothing');

        $this->api('PUT', "score-disputes/{$id}/decision", ['approved_percent' => 60])->assertJsonValidationErrors('approved_percent');
        $this->api('PUT', "score-disputes/{$id}/decision", ['approved_percent' => 50, 'note' => 'Oven was down'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertEquals([10, 45], [$kpi()['weeks'][1]['lines'][0]['returned'], $kpi()['weeks'][1]['final_score']]);

        // Labor corrected afterwards: half of what is still missing, not the old 10 points on top.
        $this->scores[self::A]['2026-10-13'][0] = 20;
        $this->assertEquals(20 + 5 + 60 - 35, $kpi()['weeks'][1]['final_score']);

        // The penalty is a line of its own.
        $penalty = $this->dispute(['line' => 'non_negotiable', 'category' => 'upper_mgmt'])->assertCreated()->json('id');
        $this->api('PUT', "score-disputes/{$penalty}/decision", ['approved_percent' => 100])->assertOk();
        $this->assertEquals(85, $kpi()['weeks'][1]['final_score']);

        $this->api('PUT', "score-disputes/{$id}/decision", ['approved_percent' => 0])->assertOk()->assertJsonPath('status', 'rejected');
        $this->assertEquals(80, $kpi()['weeks'][1]['final_score']);
        $this->assertCount(2, $this->api('GET', 'score-disputes')->json('data'));
        $this->assertCount(0, $this->api('GET', 'score-disputes?pending=1')->json('data'));
    }

    public function test_disputes_say_what_their_line_lost_and_a_rejected_one_is_not_sent_again(): void
    {
        $week = self::WEEKS[0];
        $this->scores[self::A][$week] = [10, 60, 25];
        $this->scores[self::B][$week] = [20, 70, 0];
        $this->dispute(['week_start' => $week])->assertCreated()->assertJson(['label' => 'Labor', 'lost' => 20, 'max' => 30]);
        $this->dispute(['week_start' => $week, 'line' => 'non_negotiable'])->assertCreated()->assertJson(['label' => 'Non-negotiable', 'lost' => 25, 'max' => null]);
        $this->api('POST', 'stores/'.self::B.'/score-disputes', ['week_start' => $week, 'line' => 'labor', 'category' => 'upper_mgmt', 'reason' => 'x'])->assertCreated();

        $rows = collect($this->api('GET', 'score-disputes?per_page=2')->assertOk()->assertJsonPath('total', 3)->assertJsonPath('last_page', 2)->json('data'));
        $this->assertEquals([[self::B, 10, 30], [self::A, 25, null]], $rows->map(fn (array $d): array => [$d['store'], $d['lost'], $d['max']])->all());

        $id = $this->api('GET', 'score-disputes?per_page=2&page=2')->json('data.0.id');
        $this->api('PUT', "score-disputes/{$id}/decision", ['approved_percent' => 0])->assertOk()->assertJson(['status' => 'rejected', 'lost' => 20]);
        $this->dispute(['week_start' => $week])->assertJsonValidationErrors('line');

        // The store's week always lists them, whatever the decision.
        $listed = collect($this->api('GET', 'stores/'.self::A.'/kpi/2026/11')->json('store.weeks'))->firstWhere('week_start', $week)['disputes'];
        $this->assertEqualsCanonicalizing(['rejected', 'pending'], array_column($listed, 'status'));

        // A line the score no longer has.
        unset($this->scores[self::A][$week]);
        $this->assertNull($this->api('GET', 'score-disputes?per_page=2&page=2')->json('data.0.lost'));
    }

    public function test_a_period_that_has_not_started_lists_its_weeks_managers_and_doublers(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-20 12:00'));
        $this->giveRole('Store Manager', self::A, 1);
        $this->api('PUT', 'kpi/2026/12/doublers', ['user_ids' => [2]])->assertOk();

        $period = $this->api('GET', 'kpi/2026/12')->assertOk()->assertJsonPath('stores', [])->json();
        $this->assertSame([false, false, false, false], array_column($period['weeks'], 'is_over'));
        $managers = collect($period['managers'])->keyBy('name');
        $this->assertSame('Doubler', $managers['Ben']['position']);
        $this->assertSame([], $managers['Ben']['weeks']);
        $this->assertNull($managers['Ana']['kpi']);
        $this->assertSame([['store' => self::A, 'final_score' => null]], $managers['Ana']['weeks'][0]['stores']);

        // The same in a week that is still running.
        $running = collect($this->api('GET', 'kpi/2026/11')->json('managers'))->firstWhere('name', 'Ana')['weeks'];
        $this->assertContains('2026-10-20', array_column($running, 'week_start'));
    }

    public function test_a_dispute_needs_a_finished_week_with_lost_points_and_is_made_once(): void
    {
        $this->score(self::A, 80, ['2026-10-13', '2026-12-01']);

        $this->dispute(['line' => 'labor'])->assertJsonValidationErrors('line');
        $this->dispute(['line' => 'nonsense'])->assertJsonValidationErrors('line');
        $this->dispute(['line' => 'portal', 'week_start' => '2026-12-01'])->assertJsonValidationErrors('week_start');
        $this->dispute(['line' => 'portal', 'week_start' => '2026-10-06'])->assertJsonValidationErrors('week_start');

        $file = $this->post('/api/stores/'.self::A.'/score-disputes', [
            'week_start' => '2026-10-13', 'line' => 'portal', 'category' => 'sales_increase', 'reason' => 'Festival', 'files' => [$this->proofFile()],
        ], $this->headers())->assertCreated()->json('files.0');
        $this->assertSame('proof.png', $file['name']);
        $this->dispute(['line' => 'portal'])->assertJsonValidationErrors('line');
    }

    public function test_screens_says_who_ran_the_store_and_later_role_changes_or_runs_do_not_change_it(): void
    {
        // Ana manages A but worked at B; Ben was on holiday all week; Cam holds no role and worked at A.
        $this->giveRole('Store Manager', self::A, 1);
        $this->giveRole('Store Manager', self::A, 2);
        $this->screens(['2026-11-24' => [1 => self::B, 3 => self::A], '2026-11-25' => [1 => self::B, 3 => self::A], '2026-11-27' => [1 => self::B, 3 => self::A], '2026-11-28' => [1 => self::A]]);

        $this->artisan('kpi:save-managers')->assertExitCode(0);
        $expected = [[self::A, 2], [self::A, 3], [self::B, 1]];
        $this->assertEqualsCanonicalizing($expected, $this->savedManagers());

        DB::table('user_store_roles')->delete();
        $this->artisan('kpi:save-managers')->assertExitCode(0);
        $this->assertEqualsCanonicalizing($expected, $this->savedManagers());
        Http::assertSent(fn ($r) => $r->hasHeader('X-Secret-Key', 'screens-key') && $r['date'] === '2026-11-24');
    }

    public function test_managers_set_by_hand_are_kept_and_the_rest_is_filled_in(): void
    {
        $this->api('PUT', 'kpi/weeks/2026-11-24/stores/'.self::A.'/managers', ['user_ids' => []])->assertOk();
        $this->screens(array_fill_keys(['2026-11-24', '2026-11-25', '2026-11-26'], [1 => self::A, 2 => self::B]));

        $this->artisan('kpi:save-managers', ['week' => '2026-11-24'])->assertExitCode(0);
        $this->assertEqualsCanonicalizing([[self::A, null], [self::B, 2]], $this->savedManagers());
    }

    public function test_nothing_is_saved_before_screens_has_the_whole_week(): void
    {
        $this->screens(['2026-11-24' => [1 => self::A]], final: false);
        $this->artisan('kpi:save-managers')->assertExitCode(0);
        $this->assertSame([], $this->savedManagers());
    }

    public function test_only_days_off_beyond_two_a_week_are_suggested_as_flex(): void
    {
        $week = '2026-11-24';
        foreach ([self::A => 1, self::B => 2] as $store => $user) {
            $this->api('PUT', "kpi/weeks/{$week}/stores/{$store}/managers", ['user_ids' => [$user]])->assertOk();
        }
        // Nov 26 is a holiday. Ana is off 27, 28 and 29 (nobody came in on the 29th); Ben is off two days.
        $this->screens([
            '2026-11-24' => [1 => self::A, 2 => self::B],
            '2026-11-25' => [1 => self::A, 2 => self::B],
            '2026-11-27' => [3 => self::A, 2 => self::B],
            '2026-11-28' => [3 => self::A, 2 => self::B],
            '2026-11-29' => [3 => self::B],
            '2026-11-30' => [1 => self::A, 3 => self::B],
        ]);

        $cam = [['user_id' => 3, 'name' => 'Cam']];
        $rows = $this->api('GET', 'kpi/2026/12/flex-suggestions')->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertEquals([
            'week_start' => $week, 'user_id' => 1, 'name' => 'Ana', 'stores' => [self::A], 'days_off' => 3, 'extra_days' => 1,
            'days' => [['date' => '2026-11-27', 'covered_by' => $cam], ['date' => '2026-11-28', 'covered_by' => $cam]],
        ], $rows[0]);

        // Once the extra day is recorded there is nothing left to suggest, and nothing was added by itself.
        $this->assertDatabaseCount('kpi_flex_days', 0);
        $this->api('POST', 'kpi/flex-days', ['date' => '2026-11-27', 'absent_user_id' => 1, 'covering_user_id' => 3])->assertCreated();
        $this->assertSame([], $this->api('GET', 'kpi/2026/12/flex-suggestions')->json('data'));
    }

    public function test_flex_suggestions_say_when_screens_does_not_answer(): void
    {
        config(['services.screens' => ['base_url' => 'https://screens.test', 'secret_key' => 'screens-key']]);
        Http::fake(['screens.test/*' => Http::response([], 500)]);
        $this->api('GET', 'kpi/2026/12/flex-suggestions')->assertStatus(503);
    }

    /** @param array<string, array<int, string>> $days date => user id => the store they worked at */
    private function screens(array $days, bool $final = true): void
    {
        config(['services.screens' => ['base_url' => 'https://screens.test/', 'secret_key' => 'screens-key']]);
        Http::fake(['screens.test/api/usage/export/daily*' => function ($request) use ($days, $final) {
            $station = fn (string $store, float $hours): array => ['store' => $store, 'connected_hours' => $hours];
            $managers = [];
            foreach ($days[$request['date']] ?? [] as $user => $store) {
                // Two stations add up to a shift; a look at the other store does not count.
                $managers[] = ['user_id' => $user, 'stations' => [$station($store, 2), $station($store, 1.5), $station($store === self::A ? self::B : self::A, 0.5)]];
            }

            return Http::response(['date' => $request['date'], 'final' => $final, 'managers' => $managers]);
        }]);
    }

    private function audit(int $number, string $store, string $date, float $score, string $rating, string $type = 'Franchise Business Consultant'): void
    {
        DB::table('goer_reviews')->insert([
            'report_number' => $number, 'store_number' => $store, 'form_name' => 'GOER', 'review_type' => $type, 'auditor' => 'x',
            'review_date' => $date, 'started_at' => "{$date} 10:00:00", 'score' => $score, 'rating' => $rating,
            'points' => 0, 'total_points' => 100, 'points_score' => $score,
        ]);
    }

    private function savedManagers(): array
    {
        return KpiManagerWeek::query()->where('week_start', '2026-11-24')->get()->map(fn ($m) => [$m->store_id, $m->user_id])->all();
    }

    private function dispute(array $data = []): TestResponse
    {
        return $this->api('POST', 'stores/'.self::A.'/score-disputes', $data + [
            'week_start' => '2026-10-13', 'line' => 'labor', 'category' => 'pne_maintenance', 'reason' => 'The oven was down',
        ]);
    }
}
