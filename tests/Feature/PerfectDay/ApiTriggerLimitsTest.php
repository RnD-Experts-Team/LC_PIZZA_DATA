<?php

namespace Tests\Feature\PerfectDay;

use Tests\Concerns\HasYesterdayNumbers;

/** Setting up pos_limit: the metric catalog, the save rules, the preview's last 7 days, and limit_check on a task. */
class ApiTriggerLimitsTest extends ApiTestCase
{
    use HasYesterdayNumbers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpYesterdayNumbers();
    }

    private function limit(array $overrides = []): array
    {
        return $overrides + ['type' => 'pos_limit', 'metric' => 'over_short', 'comparison' => 'either_way', 'limit_value' => 5, 'starts_at' => '2026-12-01', 'store_ids' => [self::STORE]];
    }

    private function save(array $triggers)
    {
        return $this->sendApi('PUT', 'task-templates/'.$this->template()->id.'/triggers', ['triggers' => $triggers]);
    }

    public function test_the_catalog_lists_the_metrics_with_a_suggested_limit(): void
    {
        $metrics = $this->getApi('trigger-metrics')->assertOk()->json('metrics');

        $this->assertSame(['over_short', 'waste_cost', 'waste_percent', 'cancelled_orders', 'refunded_orders', 'portal_on_time_rate'], array_column($metrics, 'key'));
        $this->assertSame(['key' => 'over_short', 'label' => 'Over/short', 'unit' => 'money'], array_intersect_key($metrics[0], array_flip(['key', 'label', 'unit'])));
        $this->assertEquals(['comparison' => 'either_way', 'limit' => 5], $metrics[0]['suggested']);
        $this->assertNotEmpty($metrics[0]['description']);
    }

    public function test_a_limit_is_saved_and_listed(): void
    {
        $this->save([$this->limit(['metric' => 'waste_percent', 'comparison' => 'above', 'limit_value' => 2.5])])
            ->assertOk()
            ->assertJsonPath('0.type', 'pos_limit')
            ->assertJsonPath('0.metric', 'waste_percent')
            ->assertJsonPath('0.comparison', 'above')
            ->assertJsonPath('0.limit_value', 2.5);
    }

    public function test_the_save_refuses_an_incomplete_or_wrong_limit(): void
    {
        $this->save([$this->limit(['metric' => null])])->assertStatus(422)->assertJsonValidationErrors('triggers.0.metric');
        $this->save([$this->limit(['comparison' => null, 'limit_value' => null])])->assertStatus(422)->assertJsonValidationErrors(['triggers.0.comparison', 'triggers.0.limit_value']);
        $this->save([$this->limit(['metric' => 'tips'])])->assertStatus(422)->assertJsonValidationErrors('triggers.0.metric');
        $this->save([$this->limit(['comparison' => 'around'])])->assertStatus(422)->assertJsonValidationErrors('triggers.0.comparison');
        $this->save([$this->limit(['limit_value' => -1])])->assertStatus(422)->assertJsonValidationErrors('triggers.0.limit_value');
        $this->save([$this->limit(['comparison' => 'below', 'limit_value' => -1])])->assertOk();
        // Only pos_limit takes them.
        $this->save([['type' => 'pos_ready', 'metric' => 'over_short', 'starts_at' => '2026-12-01', 'store_ids' => [self::STORE]]])
            ->assertStatus(422)->assertJsonValidationErrors('triggers.0.metric');
    }

    public function test_one_store_has_one_limit_per_metric_in_a_task(): void
    {
        $this->save([$this->limit(['store_ids' => [self::STORE, self::OTHER_STORE]]), $this->limit(['limit_value' => 10, 'store_ids' => [self::OTHER_STORE]])])
            ->assertStatus(422)
            ->assertJsonValidationErrors('triggers.1');

        // Another store with its own limit, or another metric, is fine.
        $this->save([
            $this->limit(['store_ids' => [self::STORE]]),
            $this->limit(['limit_value' => 10, 'store_ids' => [self::OTHER_STORE]]),
            $this->limit(['metric' => 'waste_cost', 'comparison' => 'above', 'limit_value' => 50, 'store_ids' => [self::STORE]]),
        ])->assertOk()->assertJsonCount(3);
    }

    public function test_the_preview_shows_the_last_7_days_and_a_plain_sentence(): void
    {
        $this->day(self::STORE, '2026-12-02', ['over_short' => -12.4]);
        $this->day(self::STORE, '2026-12-01', ['over_short' => 3]);
        $this->day(self::STORE, '2026-11-26', ['over_short' => 5]);

        $preview = $this->sendApi('POST', 'task-templates/'.$this->template()->id.'/triggers/preview', [
            'store_id' => self::STORE, 'from' => '2026-12-03', 'trigger' => $this->limit(),
        ])->assertOk();

        $this->assertStringStartsWith('Every morning when yesterday\'s data arrives: a task if Over/short is beyond ±$5.00.', $preview->json('sentence'));
        $history = $preview->json('limit_history');
        $this->assertSame(['2026-12-02', '2026-12-01', '2026-11-30', '2026-11-29', '2026-11-28', '2026-11-27', '2026-11-26'], array_column($history, 'business_date'));
        $this->assertEquals([-12.4, 3, null, null, null, null, 5], array_column($history, 'value'));
        $this->assertSame([true, false, false, false, false, false, false], array_column($history, 'missed'));

        $this->sendApi('POST', 'task-templates/'.$this->template()->id.'/triggers/preview', ['store_id' => self::STORE, 'trigger' => $this->limit(['limit_value' => null])])
            ->assertStatus(422)->assertJsonValidationErrors('trigger.limit_value');
    }

    public function test_a_task_from_a_limit_says_what_missed(): void
    {
        $template = $this->template();
        $task = $this->makeInstance($template, [
            'source_type' => 'pos_limit', 'source_ref' => '2026-12-02',
            'limit_metric' => 'over_short', 'limit_comparison' => 'either_way', 'limit_value' => 5, 'limit_actual' => -12.4,
        ]);
        $other = $this->makeInstance($template);

        $this->getApi('stores/'.self::STORE.'/tasks/'.$task->id)->assertOk()->assertJsonPath('limit_check', [
            'metric' => 'over_short', 'label' => 'Over/short', 'unit' => 'money', 'business_date' => '2026-12-02',
            'value' => -12.4, 'comparison' => 'either_way', 'limit' => 5,
        ]);
        $this->getApi('stores/'.self::STORE.'/tasks/'.$other->id)->assertOk()->assertJsonPath('limit_check', null);
    }
}
