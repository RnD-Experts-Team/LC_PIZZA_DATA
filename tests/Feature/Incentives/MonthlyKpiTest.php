<?php

namespace Tests\Feature\Incentives;

use App\Models\Incentives\IncKpiResult;
use App\Models\User;
use App\Services\EventConsume\Handlers\IncentiveCoverageRecordedHandler;
use Tests\Concerns\IncentivesTestSetup;
use Tests\IncentivesTestCase as TestCase;

/**
 * A whole month by hand: store A scores 80 every week, store B 60.
 *   P1 (A, shift 3): 80 + 15% × 60 (covered P2 once) + 50 store of the month = 139, LC A 85% → +$30
 *   P2 (B, shift 2): 60 − 15% × 60 (absent once) = 51, LC B 0% → −$20
 *   Senior: average of A and B = 70
 *   New hire (started this month): excluded
 */
class MonthlyKpiTest extends TestCase
{
    use IncentivesTestSetup;

    private const M = '2026-11';
    private const WEEKS = ['2026-11-03', '2026-11-10', '2026-11-17', '2026-11-24'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpIncentives(['A', 'B']);

        $this->person(101, 'P One', 'Store Manager', 3);
        $this->person(102, 'P Two', 'Store Manager', 2);
        $this->person(103, 'Senior S', 'Senior', 3);
        $this->person(104, 'New Hire', 'Store Manager', 2, '2026-11-05');

        foreach (self::WEEKS as $w) {
            $this->setTotal($w, 'A', 80);
            $this->setTotal($w, 'B', 60);
            $this->assign(101, $w, 'A');
            $this->assign(102, $w, 'B');
            $this->assign(103, $w, 'ALL');
            $this->assign(104, $w, 'B', 3);
            $this->postJson("/api/incentives/weeks/{$w}/publish", [], $this->headers())->assertOk();
        }

        $this->putJson('/api/incentives/months/' . self::M . '/weeks', ['weeks' => self::WEEKS], $this->headers())->assertOk();
        app(IncentiveCoverageRecordedHandler::class)->handle(['data' => [
            'coverage_id' => 1, 'date' => '2026-11-12', 'absent_user_id' => 102, 'covered_by_user_id' => 101,
        ]]);
    }

    private function prepare(): void
    {
        $this->putJson('/api/incentives/months/' . self::M . '/lc-audit', ['stores' => [
            ['store_id' => 'A', 'percent' => 85], ['store_id' => 'B', 'percent' => 0],
        ]], $this->headers())->assertOk();
        $this->putJson('/api/incentives/months/' . self::M . '/store-of-month', ['store_id' => 'A'], $this->headers())->assertOk();
    }

    public function test_suggested_weeks_are_tuesdays_mostly_inside_the_month(): void
    {
        $this->getJson('/api/incentives/months/2026-12/setup', $this->headers())->assertOk()
            ->assertJsonPath('suggested_weeks', ['2026-12-01', '2026-12-08', '2026-12-15', '2026-12-22']);
        $this->putJson('/api/incentives/months/2026-12/weeks', ['weeks' => ['2026-12-01', '2026-12-08', '2026-12-15']], $this->headers())
            ->assertStatus(422);
        $this->putJson('/api/incentives/months/2026-12/weeks', ['weeks' => ['2026-11-24', '2026-12-08', '2026-12-15', '2026-12-22']], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('weeks'); // 11-24 belongs to November
    }

    public function test_kpi_preview_matches_the_hand_calculation(): void
    {
        $this->prepare();
        $people = collect($this->getJson('/api/incentives/months/' . self::M . '/kpi/preview', $this->headers())->assertOk()->json('people'))->keyBy('user_id');

        $this->assertEquals(80, $people[101]['average']);
        $this->assertEquals(9, $people[101]['coverage']);
        $this->assertEquals(50, $people[101]['store_of_month']);
        $this->assertEquals(139, $people[101]['final_percent']);
        $this->assertEquals(30, $people[101]['lc_amount']);

        $this->assertEquals(9, $people[102]['absence']);
        $this->assertEquals(51, $people[102]['final_percent']);
        $this->assertEquals(-20, $people[102]['lc_amount']);

        $this->assertEquals(70, $people[103]['final_percent']);
        $this->assertSame('First month', $people[104]['excluded_reason']);
        $this->assertNull($people[104]['final_percent']);
    }

    public function test_two_people_covering_the_same_day_split_the_bonus(): void
    {
        $this->person(105, 'P Five', 'Store Manager', 3);
        app(IncentiveCoverageRecordedHandler::class)->handle(['data' => [
            'coverage_id' => 2, 'date' => '2026-11-12', 'absent_user_id' => 102, 'covered_by_user_id' => 105,
        ]]);
        $people = collect($this->getJson('/api/incentives/months/' . self::M . '/kpi/preview', $this->headers())->json('people'))->keyBy('user_id');

        $this->assertEquals(4.5, $people[101]['coverage']);
        $this->assertEquals(9, $people[102]['absence']); // still one day absent
    }

    public function test_finalize_needs_everything_then_freezes_the_results(): void
    {
        $url = '/api/incentives/months/' . self::M;
        $blocked = $this->postJson("{$url}/finalize", [], $this->headers())->assertStatus(422)->json('errors.month');
        $this->assertContains('The month is not locked yet.', $blocked);
        $this->assertContains('Management has not picked the store of the month.', $blocked);

        $this->prepare();
        $this->postJson("{$url}/lock", [], $this->headers())->assertOk()->assertJsonPath('status', 'locked');
        $this->postJson("{$url}/finalize", [], $this->headers())->assertOk()->assertJsonPath('status', 'finalized');

        $this->assertEquals(139, IncKpiResult::query()->where('user_id', 101)->value('final_percent'));
        $this->assertContains('data.v1.incentive.month.updated', $this->outboxSubjects());

        // Finalized: no more changes, only corrections.
        $this->putJson("{$url}/store-of-month", ['store_id' => 'B'], $this->headers())->assertStatus(422);

        $csv = $this->get("{$url}/export.csv", $this->headers())->assertOk()->streamedContent();
        $this->assertStringContainsString('P One', $csv);
        $this->assertStringContainsString('139', $csv);
    }

    public function test_a_correction_needs_a_second_person_to_approve(): void
    {
        $this->prepare();
        $this->postJson('/api/incentives/months/' . self::M . '/lock', [], $this->headers());
        $this->postJson('/api/incentives/months/' . self::M . '/finalize', [], $this->headers())->assertOk();
        $result = IncKpiResult::query()->where('user_id', 102)->firstOrFail();

        $c = $this->postJson("/api/incentives/kpi/{$result->id}/corrections", ['field' => 'final_percent', 'value' => 60, 'reason' => 'absence was a holiday'], $this->headers())
            ->assertCreated()->json();
        $this->postJson("/api/incentives/kpi-corrections/{$c['id']}/approve", [], $this->headers())->assertStatus(422);

        $this->authUser = User::query()->create(['id' => 77, 'name' => 'Manager', 'email' => 'm@example.test']);
        $this->postJson("/api/incentives/kpi-corrections/{$c['id']}/approve", [], $this->headers())->assertOk();
        $this->assertEquals(60, $result->fresh()->final_percent);
    }

    public function test_a_person_sees_their_own_month_live_then_final(): void
    {
        $live = $this->getJson('/api/incentives/kpi/people/101?month=' . self::M, $this->headers())->assertOk()->json();
        $this->assertFalse($live['is_final']);
        $this->assertSame('P One', $live['person']['name']);
        $this->assertSame(101, $live['result']['user_id']);

        $this->prepare();
        $this->postJson('/api/incentives/months/' . self::M . '/lock', [], $this->headers())->assertOk();
        $this->postJson('/api/incentives/months/' . self::M . '/finalize', [], $this->headers())->assertOk();

        $final = $this->getJson('/api/incentives/kpi/people/101?month=' . self::M, $this->headers())->assertOk()->json();
        $this->assertTrue($final['is_final']);
        $this->assertEquals(139, $final['result']['final_percent']);

        // The signed-in user (9) is not in the KPI; an unknown month format is refused.
        $this->getJson('/api/incentives/my-kpi?month=' . self::M, $this->headers())->assertNotFound();
        $this->getJson('/api/incentives/kpi/people/101?month=11-2026', $this->headers())->assertStatus(422);
        $this->person(9, 'Dana Whitfield');
        $this->getJson('/api/incentives/my-kpi?month=' . self::M, $this->headers())->assertOk()->assertJsonPath('person.user_id', 9);
    }
}
