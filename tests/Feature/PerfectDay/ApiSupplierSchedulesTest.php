<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\StoreSupplierSchedule;
use App\Models\PerfectDay\TaskTrigger;
use App\Models\Store;

class ApiSupplierSchedulesTest extends ApiTestCase
{
    private function row(string $supplier, array $extra = []): array
    {
        return $extra + ['supplier' => $supplier, 'cutoff_weekday' => 4, 'cutoff_time' => '14:30'];
    }

    public function test_a_save_replaces_the_stores_rows_and_the_head_and_store_lists_read_them(): void
    {
        Store::create(['id' => 2, 'store_number' => self::OTHER_STORE, 'name' => 'Uptown', 'timezone' => 'America/New_York', 'is_active' => true]);
        StoreSupplierSchedule::create(['store_id' => self::OTHER_STORE, 'supplier' => 'blueline', 'cutoff_weekday' => 2, 'cutoff_time' => '09:00']);

        $this->sendApi('PUT', 'supplier-schedules/'.self::STORE, ['schedules' => [
            $this->row('gj', ['delivery_weekday' => 6]),
            $this->row('blueline', ['cutoff_weekday' => 1, 'cutoff_time' => '08:15:00', 'next_cutoff_on' => '2026-12-14']),
        ]])->assertOk()->assertJsonPath('0.supplier', 'blueline')->assertJsonPath('1.supplier', 'gj');

        // Saving again replaces the rows.
        $saved = $this->sendApi('PUT', 'supplier-schedules/'.self::STORE, ['schedules' => [$this->row('pepsico')]])->assertOk();
        $this->assertSame(['pepsico'], array_column($saved->json(), 'supplier'));
        $this->assertSame(1, StoreSupplierSchedule::query()->where('store_id', self::STORE)->count());
        $this->assertSame(2, StoreSupplierSchedule::query()->count());

        $all = $this->getApi('supplier-schedules')->assertOk()->json();
        $this->assertSame([self::STORE, self::OTHER_STORE], array_column($all, 'store_id'));
        $this->assertSame(['Downtown', 'Uptown'], array_column($all, 'store_name'));
        $this->assertSame('PepsiCo', $all[0]['supplier_label']);
        $this->assertSame('14:30', $all[0]['cutoff_time']);
        $this->assertSame(4, $all[0]['cutoff_weekday']);
        $this->assertNull($all[0]['delivery_weekday']);
        $this->assertNull($all[0]['next_cutoff_on']);

        $mine = $this->getApi('stores/'.self::STORE.'/supplier-schedules')->assertOk()->json();
        $this->assertSame(['pepsico'], array_column($mine, 'supplier'));

        // An empty list clears the store.
        $this->sendApi('PUT', 'supplier-schedules/'.self::STORE, ['schedules' => []])->assertOk()->assertExactJson([]);
        $this->assertSame(1, StoreSupplierSchedule::query()->count());
    }

    public function test_a_store_cannot_have_both_pepsi_suppliers_or_one_twice(): void
    {
        $this->sendApi('PUT', 'supplier-schedules/'.self::STORE, ['schedules' => [$this->row('pepsico'), $this->row('gj')]])
            ->assertStatus(422)->assertJsonValidationErrors('schedules');
        $this->sendApi('PUT', 'supplier-schedules/'.self::STORE, ['schedules' => [$this->row('blueline'), $this->row('blueline')]])
            ->assertStatus(422)->assertJsonValidationErrors('schedules');

        $this->assertSame(0, StoreSupplierSchedule::query()->count());
    }

    public function test_the_fields_are_validated_and_the_store_must_exist(): void
    {
        $this->sendApi('PUT', 'supplier-schedules/'.self::STORE, ['schedules' => [
            ['supplier' => 'acme', 'cutoff_weekday' => 8, 'cutoff_time' => '25:00', 'delivery_weekday' => 0, 'next_cutoff_on' => 'soon'],
        ]])->assertStatus(422)->assertJsonValidationErrors([
            'schedules.0.supplier', 'schedules.0.cutoff_weekday', 'schedules.0.cutoff_time', 'schedules.0.delivery_weekday', 'schedules.0.next_cutoff_on',
        ]);
        $this->sendApi('PUT', 'supplier-schedules/'.self::STORE, [])->assertStatus(422)->assertJsonValidationErrors('schedules');

        $this->sendApi('PUT', 'supplier-schedules/'.self::OTHER_STORE, ['schedules' => [$this->row('gj')]])->assertNotFound();
    }

    public function test_triggers_take_the_new_types_with_their_fields(): void
    {
        $template = $this->template();

        $rows = $this->sendApi('PUT', 'task-templates/'.$template->id.'/triggers', ['triggers' => [
            ['type' => 'interval', 'repeat_minutes' => 90, 'starts_at' => '2026-01-01', 'store_ids' => [self::STORE]],
            ['type' => 'order_delivery', 'supplier' => 'Blue Line', 'starts_at' => '2026-01-01', 'store_ids' => [self::STORE]],
            ['type' => 'supplier_cutoff', 'supplier' => 'pepsi', 'offset_minutes' => -4320, 'starts_at' => '2026-01-01', 'store_ids' => [self::STORE]],
        ]])->assertOk()->json();

        $this->assertSame([90, null, null], array_column($rows, 'repeat_minutes'));
        $this->assertSame([null, 'Blue Line', 'pepsi'], array_column($rows, 'supplier'));
        $this->assertSame(['interval', 'order_delivery', 'supplier_cutoff'], array_column($this->getApi('task-templates/'.$template->id.'/triggers')->json(), 'type'));
        $this->assertSame(3, TaskTrigger::query()->where('template_id', $template->id)->count());
    }

    public function test_interval_needs_a_step_of_5_to_720_minutes_and_a_cutoff_needs_a_supplier_family(): void
    {
        $uri = 'task-templates/'.$this->template()->id.'/triggers';
        $base = ['starts_at' => '2026-01-01', 'store_ids' => [self::STORE]];

        $this->sendApi('PUT', $uri, ['triggers' => [$base + ['type' => 'interval']]])->assertStatus(422)->assertJsonValidationErrors('triggers.0.repeat_minutes');
        $this->sendApi('PUT', $uri, ['triggers' => [$base + ['type' => 'interval', 'repeat_minutes' => 4]]])->assertStatus(422)->assertJsonValidationErrors('triggers.0.repeat_minutes');
        $this->sendApi('PUT', $uri, ['triggers' => [$base + ['type' => 'interval', 'repeat_minutes' => 721]]])->assertStatus(422)->assertJsonValidationErrors('triggers.0.repeat_minutes');
        $this->sendApi('PUT', $uri, ['triggers' => [$base + ['type' => 'supplier_cutoff']]])->assertStatus(422)->assertJsonValidationErrors('triggers.0.supplier');
        $this->sendApi('PUT', $uri, ['triggers' => [$base + ['type' => 'supplier_cutoff', 'supplier' => 'gj']]])->assertStatus(422)->assertJsonValidationErrors('triggers.0.supplier');
    }
}
