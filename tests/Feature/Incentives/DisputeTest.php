<?php

namespace Tests\Feature\Incentives;

use App\Models\Incentives\Dispute;
use App\Services\EventConsume\Handlers\IncentiveDisputeSubmittedHandler;
use Tests\Concerns\IncentivesTestSetup;
use Tests\IncentivesTestCase as TestCase;

/** Disputes arrive from the Toolbox; the specialist recommends, the meeting decides. */
class DisputeTest extends TestCase
{
    use IncentivesTestSetup;

    private const W = '2026-11-10';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpIncentives(['S1']);
        $this->assign(9, self::W, 'S1');
        $this->setScore(self::W, 'S1', ['hnr' => 13], ['online' => 1, 'store' => 0]); // 93 − 25 = 68
        $this->postJson('/api/incentives/weeks/' . self::W . '/publish', [], $this->headers())->assertOk();
    }

    private function submit(array $metrics = ['hnr', 'closing'], int $id = 77): Dispute
    {
        app(IncentiveDisputeSubmittedHandler::class)->handle(['data' => [
            'dispute_id' => $id, 'store_id' => 'S1', 'week_start' => self::W, 'metrics' => $metrics,
            'explanation' => 'cooler broke', 'submitted_by_user_id' => 9,
            // a browser sending its own numbers must be ignored
            'snapshot' => ['hnr' => ['points' => 0]],
        ]]);

        return Dispute::query()->where('toolbox_dispute_id', $id)->with('items')->firstOrFail();
    }

    public function test_the_numbers_are_copied_from_the_published_card(): void
    {
        $d = $this->submit();
        $hnr = $d->items->firstWhere('metric', 'hnr');
        $this->assertSame(13, (int) $hnr->snapshot['points']);
        $this->assertEquals(7, $hnr->snapshot['lost']);
        $this->assertEquals(25, $d->items->firstWhere('metric', 'closing')->snapshot['lost']);
        $this->assertFalse($d->is_late);

        // NATS can deliver twice: no second dispute.
        $this->submit();
        $this->assertSame(1, Dispute::query()->count());
    }

    public function test_13_of_20_with_50_percent_becomes_16_5_and_closing_is_halved(): void
    {
        $d = $this->submit();

        $this->postJson('/api/incentives/dispute-items/' . $d->items->firstWhere('metric', 'hnr')->id . '/decide',
            ['category' => 'pne_maintenance', 'percent' => 50, 'note' => 'ticket'], $this->headers())
            ->assertOk()->assertJsonPath('latest_decision.points_returned', fn ($v) => $v == 3.5);
        $this->postJson('/api/incentives/dispute-items/' . $d->items->firstWhere('metric', 'closing')->id . '/decide',
            ['category' => 'unexpected_non_pne', 'percent' => 50], $this->headers())->assertOk();

        $card = $this->getJson('/api/stores/S1/incentives/weeks/' . self::W, $this->headers())->assertOk()->json();
        $this->assertEquals(16.5, collect($card['lines'])->firstWhere('metric', 'hnr')['points']);
        $this->assertEquals(12.5, $card['closing']['penalty']);
        $this->assertEquals(68.0, $card['original_score']);
        $this->assertEquals(84.0, $card['score']); // 96.5 − 12.5
        $this->assertSame('decided', $d->fresh()->status);
        $this->assertContains('data.v1.incentive.dispute.decided', $this->outboxSubjects());
    }

    public function test_percent_cannot_exceed_the_category_cap(): void
    {
        $item = $this->submit(['hnr'])->items->first();

        $this->postJson("/api/incentives/dispute-items/{$item->id}/decide", ['category' => 'pne_maintenance', 'percent' => 60], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('percent');
        $this->postJson("/api/incentives/dispute-items/{$item->id}/decide", ['category' => 'nope', 'percent' => 10], $this->headers())
            ->assertStatus(422);
    }

    public function test_a_decision_can_be_changed_and_the_latest_counts(): void
    {
        $item = $this->submit(['hnr'])->items->first();
        $url = "/api/incentives/dispute-items/{$item->id}/decide";

        $this->postJson($url, ['category' => 'upper_mgmt', 'percent' => 100], $this->headers())->assertOk();
        $this->postJson($url, ['category' => null, 'note' => 'rejected after review'], $this->headers())->assertOk();

        $this->assertSame(2, $item->decisions()->count());
        $card = $this->getJson('/api/stores/S1/incentives/weeks/' . self::W, $this->headers())->json();
        $this->assertEquals(13.0, collect($card['lines'])->firstWhere('metric', 'hnr')['points']);
    }

    public function test_recommendation_and_listing(): void
    {
        $d = $this->submit();
        $this->postJson("/api/incentives/disputes/{$d->id}/recommend", ['items' => [
            ['metric' => 'hnr', 'category' => 'blueline_shortage', 'percent' => 70, 'note' => 'supplier'],
        ]], $this->headers())->assertOk()->assertJsonPath('status', 'under_review');

        $this->postJson("/api/incentives/disputes/{$d->id}/recommend", ['items' => [
            ['metric' => 'portal', 'category' => 'upper_mgmt', 'percent' => 10],
        ]], $this->headers())->assertStatus(422);

        $list = $this->getJson('/api/incentives/disputes?week=' . self::W, $this->headers())->assertOk()->json('disputes');
        $this->assertCount(1, $list);
        $this->assertEquals(70, collect($list[0]['items'])->firstWhere('metric', 'hnr')['recommended_percent']);
    }

    public function test_the_list_can_be_filtered(): void
    {
        $open = $this->submit(['hnr', 'closing'], 77);
        $done = $this->submit(['closing'], 78);
        $this->postJson('/api/incentives/dispute-items/' . $done->items->first()->id . '/decide',
            ['category' => null, 'percent' => null], $this->headers())->assertOk();

        $ids = fn (string $query) => collect($this->getJson('/api/incentives/disputes?' . $query, $this->headers())
            ->assertOk()->json('disputes'))->pluck('toolbox_dispute_id')->sort()->values()->all();

        $this->assertSame([77, 78], $ids('week=' . self::W . '&store_id=S1'));
        $this->assertSame([], $ids('store_id=S2'));
        $this->assertSame([77], $ids('metric=hnr'));
        $this->assertSame([78], $ids('status=decided'));
        $this->assertSame([77], $ids('status=submitted'));
        $this->assertSame([77], $ids('pending=1'));
        $this->assertSame([77, 78], $ids('pending=0'));
        $this->assertSame([], $ids('metric=hnr&status=decided'));

        $this->getJson('/api/incentives/disputes?status=closed', $this->headers())->assertStatus(422);
        $this->getJson('/api/incentives/disputes?week=11-10-2026', $this->headers())->assertStatus(422);
        $this->assertNotNull($open);
    }

    public function test_attachments_added_later_are_appended_once(): void
    {
        $this->submit();
        $handler = app(\App\Services\EventConsume\Handlers\IncentiveDisputeAttachmentAddedHandler::class);
        $event = ['data' => ['dispute_id' => 77, 'attachment' => ['name' => 'cooler.jpg', 'url' => 'http://tb.test/files/cooler.jpg']]];
        $handler->handle($event);
        $handler->handle($event);   // NATS redelivery
        $handler->handle(['data' => ['dispute_id' => 999, 'attachment' => ['name' => 'x', 'url' => 'http://tb.test/x']]]);  // unknown: ignored

        $files = Dispute::query()->where('toolbox_dispute_id', 77)->value('attachments');
        $this->assertSame([['name' => 'cooler.jpg', 'url' => 'http://tb.test/files/cooler.jpg']], $files);
    }

    public function test_the_specialist_from_config_hears_about_new_disputes(): void
    {
        config(['incentives.specialist_user_ids' => [42, 43]]);
        $this->submit(['hnr'], 78);
        $note = \App\Models\DataOutboxEvent::query()->where('subject', 'like', 'notifications.%')->latest('created_at')->get()
            ->first(fn ($e) => collect(data_get($e->payload, 'data.users'))->pluck('id')->sort()->values()->all() === [42, 43]);
        $this->assertNotNull($note);
    }
}
