<?php

namespace Tests\Feature\Incentives;

use App\Models\EnteredKeyValue;
use App\Models\Incentives\IncWeekScore;
use Tests\Concerns\IncentivesTestSetup;
use Tests\IncentivesTestCase as TestCase;

/** The weekly card: preview, closing, overrides, publish, the store manager's view. */
class WeeklyScorecardTest extends TestCase
{
    use IncentivesTestSetup;

    private const W = '2026-11-10';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpIncentives();
        $this->assign(9, self::W, 'S1');
        $this->assign(9, self::W, 'S2');
    }

    private function card(array $json, string $store): array
    {
        return collect($json['stores'])->firstWhere('store_id', $store);
    }

    public function test_preview_adds_points_and_subtracts_closing(): void
    {
        $this->setScore(self::W, 'S1', ['hnr' => 13], ['online' => 1, 'store' => 0]);
        $this->setScore(self::W, 'S2');

        $res = $this->getJson('/api/incentives/weeks/' . self::W . '/preview', $this->headers())->assertOk();

        $s1 = $this->card($res->json(), 'S1');
        $this->assertEquals(93.0, $s1['points_total']);
        $this->assertEquals(25.0, $s1['closing']['penalty']);
        $this->assertEquals(68.0, $s1['score']);
        $this->assertSame('Good', $s1['label']);
        $this->assertEquals(100.0, $this->card($res->json(), 'S2')['score']);
        $this->assertTrue($res->json('can_publish'));
    }

    public function test_week_must_be_a_tuesday(): void
    {
        $this->getJson('/api/incentives/weeks/2026-11-11/preview', $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('week');
    }

    public function test_score_never_goes_below_zero(): void
    {
        $this->setTotal(self::W, 'S1', 40);
        $this->setScore(self::W, 'S2');
        $this->putJson('/api/incentives/weeks/' . self::W . '/manual', [
            'stores' => [['store_id' => 'S1', 'closing_online' => 0, 'closing_store' => 2]],
        ], $this->headers())->assertOk();

        $s1 = $this->card($this->getJson('/api/incentives/weeks/' . self::W . '/preview', $this->headers())->json(), 'S1');
        $this->assertEquals(70.0, $s1['closing']['penalty']);
        $this->assertEquals(0.0, $s1['score']);
    }

    public function test_closing_entry_is_versioned_in_entered_key_values(): void
    {
        $this->setScore(self::W, 'S1');
        $this->setScore(self::W, 'S2');
        $url = '/api/incentives/weeks/' . self::W . '/manual';

        $this->putJson($url, ['stores' => [['store_id' => 'S1', 'closing_online' => 1, 'closing_store' => 0]]], $this->headers())->assertOk();
        $res = $this->putJson($url, ['stores' => [['store_id' => 'S1', 'closing_online' => 2, 'closing_store' => 0]]], $this->headers())->assertOk();

        $this->assertEquals(50.0, $this->card($res->json(), 'S1')['closing']['penalty']);
        $this->assertSame('specialist', $this->card($res->json(), 'S1')['closing']['source']);
        $rows = EnteredKeyValue::query()->where('store_id', 'S1')->orderBy('id')->get();
        $this->assertCount(3, $rows); // online 1 (mistaken) + online 2 + store 0
        $this->assertTrue($rows[0]->is_mistaken);
        $this->assertSame($rows[0]->id, $rows[2]->corrected_from_id);
    }

    public function test_closing_counts_must_be_whole_and_not_negative(): void
    {
        $this->putJson('/api/incentives/weeks/' . self::W . '/manual', [
            'stores' => [['store_id' => 'S1', 'closing_online' => -1, 'closing_store' => 1.5]],
        ], $this->headers())->assertStatus(422)->assertJsonValidationErrors(['stores.0.closing_online', 'stores.0.closing_store']);
    }

    public function test_override_needs_a_reason_and_points_within_max(): void
    {
        $this->setScore(self::W, 'S1');
        $url = '/api/incentives/weeks/' . self::W . '/overrides';

        $this->postJson($url, ['store_id' => 'S1', 'changes' => [['metric' => 'hnr', 'field' => 'points', 'value' => 10]]], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson($url, ['store_id' => 'S1', 'reason' => 'typo', 'changes' => [['metric' => 'hnr', 'field' => 'points', 'value' => 21]]], $this->headers())
            ->assertStatus(422);
        $this->postJson($url, ['store_id' => 'S9', 'reason' => 'typo', 'changes' => [['metric' => 'hnr', 'field' => 'points', 'value' => 2]]], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('store_id');
    }

    public function test_override_points_actual_and_total(): void
    {
        $this->setScore(self::W, 'S1');
        $url = '/api/incentives/weeks/' . self::W . '/overrides';

        // Points replace the calculation.
        $card = $this->postJson($url, ['store_id' => 'S1', 'reason' => 'HNR+ file was wrong',
            'changes' => [['metric' => 'hnr', 'field' => 'points', 'value' => 15]]], $this->headers())->assertOk()->json();
        $this->assertEquals(95.0, $card['score']);

        // Portal actual 85 vs goal 10 → full; goal 90 and actual 85 → 10 − 5 = 5 points.
        $card = $this->postJson($url, ['store_id' => 'S1', 'reason' => 'portal correction', 'changes' => [
            ['metric' => 'portal', 'field' => 'goal', 'value' => 90],
            ['metric' => 'portal', 'field' => 'actual', 'value' => 85],
        ]], $this->headers())->assertOk()->json();
        $this->assertEquals(5.0, collect($card['lines'])->firstWhere('metric', 'portal')['points']);
        $this->assertEquals(90.0, $card['score']);

        // HNR+ is tiered, no simple rule: an actual alone is refused.
        $this->postJson($url, ['store_id' => 'S1', 'reason' => 'hnr', 'changes' => [['metric' => 'hnr', 'field' => 'actual', 'value' => 25]]], $this->headers())
            ->assertStatus(422);

        // The total replaces everything.
        $card = $this->postJson($url, ['store_id' => 'S1', 'reason' => 'management decision',
            'changes' => [['metric' => null, 'field' => 'total', 'value' => 70]]], $this->headers())->assertOk()->json();
        $this->assertEquals(70.0, $card['score']);
        $this->assertEquals(90.0, $card['calculated_score']);

        // Back to calculated: value null.
        $card = $this->postJson($url, ['store_id' => 'S1', 'reason' => 'undo',
            'changes' => [['metric' => null, 'field' => 'total', 'value' => null]]], $this->headers())->assertOk()->json();
        $this->assertEquals(90.0, $card['score']);

        $log = $this->getJson($url, $this->headers())->assertOk()->json('overrides');
        $this->assertCount(5, $log);
        $this->assertSame('undo', $log[0]['reason']);
        $this->assertSame('70', $log[0]['old_value']);
    }

    public function test_publish_is_blocked_while_data_is_missing_and_a_hand_entry_unblocks_it(): void
    {
        $this->setScore(self::W, 'S1');
        $this->source[self::W]['S2'] = ['lines' => [], 'missing' => ['hnr: no data']];

        $this->postJson('/api/incentives/weeks/' . self::W . '/publish', [], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('week');

        $this->postJson('/api/incentives/weeks/' . self::W . '/overrides', ['store_id' => 'S2', 'reason' => 'HNR+ from the emailed file',
            'changes' => [['metric' => 'hnr', 'field' => 'points', 'value' => 18]]], $this->headers())->assertOk();

        $this->postJson('/api/incentives/weeks/' . self::W . '/publish', [], $this->headers())
            ->assertOk()->assertJsonPath('status', 'published')->assertJsonPath('version', 1);
    }

    public function test_store_manager_sees_the_card_only_after_publishing(): void
    {
        $this->setScore(self::W, 'S1', ['portal' => 4]);
        $this->setScore(self::W, 'S2');
        $card = '/api/stores/S1/incentives/weeks/' . self::W;

        $this->getJson($card, $this->headers())->assertNotFound();

        $this->postJson('/api/incentives/weeks/' . self::W . '/publish', [], $this->headers())->assertOk();

        $this->getJson($card, $this->headers())->assertOk()
            ->assertJsonPath('score', fn ($v) => $v == 94)
            ->assertJsonPath('version', 1);
        $this->assertSame(2, IncWeekScore::query()->count());
        $this->assertContains('data.v1.incentive.week.published', $this->outboxSubjects());
        $this->assertContains('notifications.v1.notification.send', $this->outboxSubjects());
    }

    public function test_an_edit_after_publishing_is_a_new_version_and_the_old_one_stays(): void
    {
        $this->setScore(self::W, 'S1');
        $this->setScore(self::W, 'S2');
        $this->postJson('/api/incentives/weeks/' . self::W . '/publish', [], $this->headers())->assertOk();

        $this->postJson('/api/incentives/weeks/' . self::W . '/overrides', ['store_id' => 'S1', 'reason' => 'late transfer found',
            'changes' => [['metric' => 'transfer_in', 'field' => 'actual', 'value' => 1]]], $this->headers())->assertOk();

        $this->assertSame([1, 2], IncWeekScore::query()->where('store_id', 'S1')->orderBy('version')->pluck('version')->all());
        $this->getJson('/api/stores/S1/incentives/weeks/' . self::W, $this->headers())
            ->assertJsonPath('version', 2)->assertJsonPath('score', fn ($v) => $v == 92.5);
    }
}
