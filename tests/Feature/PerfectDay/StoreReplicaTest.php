<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\TaskTemplate;
use App\Models\PerfectDay\TaskTrigger;
use App\Models\Store;
use App\Services\EventConsume\EventRouter;
use App\Services\EventConsume\Handlers\StoreCreatedHandler;
use App\Services\EventConsume\Handlers\StoreUpdatedHandler;
use Database\Seeders\PerfectDayCatalogSeeder;
use Illuminate\Foundation\Testing\TestCase;
use Tests\Concerns\MigratesPerfectDay;

class StoreReplicaTest extends TestCase
{
    use MigratesPerfectDay;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migratePerfectDay();
    }

    private function created(array $store = []): array
    {
        return ['data' => ['store' => array_merge([
            'id' => 7,
            'store_id' => '03795-00012',
            'name' => 'Downtown',
            'metadata' => ['phone' => '+1', 'timezone' => 'America/Chicago', 'open_utc' => '14:00', 'close_utc' => '04:30'],
            'is_active' => true,
        ], $store)]];
    }

    private function updated(array $changed, int $pk = 7): array
    {
        return ['data' => ['store_id' => $pk, 'changed_fields' => $changed]];
    }

    public function test_router_maps_both_store_subjects(): void
    {
        config(['nats.dev_mode' => false]);
        $router = new EventRouter();

        $this->assertSame(StoreCreatedHandler::class, $router->resolve('auth.v1.store.created'));
        $this->assertSame(StoreUpdatedHandler::class, $router->resolve('auth.v1.store.updated'));

        config(['nats.dev_mode' => true]);
        $router = new EventRouter();

        $this->assertSame(StoreCreatedHandler::class, $router->resolve('auth.testing.v1.store.created'));
        $this->assertSame(StoreUpdatedHandler::class, $router->resolve('auth.testing.v1.store.updated'));
    }

    public function test_the_auth_consumer_filter_covers_store_events(): void
    {
        $auth = collect(config('nats.streams'))->first(fn ($s) => str_starts_with($s['filter_subject'], 'auth.'));

        $this->assertNotNull($auth);
        $this->assertContains($auth['filter_subject'], ['auth.v1.>', 'auth.testing.v1.>']);
    }

    public function test_created_fills_the_replica_from_the_snapshot(): void
    {
        (new StoreCreatedHandler())->handle($this->created());

        $store = Store::query()->findOrFail(7);

        $this->assertSame('03795-00012', $store->store_number);
        $this->assertSame('Downtown', $store->name);
        $this->assertSame('America/Chicago', $store->timezone);
        $this->assertSame('14:00:00', $store->open_utc);
        $this->assertSame('04:30:00', $store->close_utc);
        $this->assertTrue($store->is_active);
    }

    public function test_created_without_metadata_uses_defaults_and_is_idempotent(): void
    {
        $event = $this->created(['metadata' => null, 'is_active' => false]);

        (new StoreCreatedHandler())->handle($event);
        (new StoreCreatedHandler())->handle($event);

        $this->assertSame(1, Store::query()->count());

        $store = Store::query()->find(7);
        $this->assertNull($store->timezone, 'no time zone stays visibly missing');
        $this->assertNull($store->open_utc);
        $this->assertNull($store->close_utc);
        $this->assertFalse($store->is_active);
    }

    public function test_created_ignores_malformed_hours_and_unknown_timezones(): void
    {
        (new StoreCreatedHandler())->handle($this->created([
            'metadata' => ['timezone' => 'Mars/Olympus', 'open_utc' => '25:00', 'close_utc' => 'late'],
        ]));

        $store = Store::query()->find(7);
        $this->assertNull($store->timezone, 'no time zone stays visibly missing');
        $this->assertNull($store->open_utc);
        $this->assertNull($store->close_utc);
    }

    public function test_created_requires_a_store_number(): void
    {
        $this->expectExceptionMessage('missing store_id');

        (new StoreCreatedHandler())->handle($this->created(['store_id' => null]));
    }

    public function test_updated_applies_only_the_changed_fields(): void
    {
        (new StoreCreatedHandler())->handle($this->created());

        (new StoreUpdatedHandler())->handle($this->updated(['name' => ['from' => 'Downtown', 'to' => 'Uptown']]));

        $store = Store::query()->find(7);
        $this->assertSame('Uptown', $store->name);
        $this->assertSame('03795-00012', $store->store_number);
        $this->assertSame('14:00:00', $store->open_utc, 'untouched');
        $this->assertSame('America/Chicago', $store->timezone, 'untouched');
        $this->assertTrue($store->is_active, 'untouched');

        (new StoreUpdatedHandler())->handle($this->updated(['is_active' => ['from' => true, 'to' => false]]));
        $this->assertFalse(Store::query()->find(7)->is_active);
    }

    public function test_updated_metadata_delta_rewrites_hours_and_timezone(): void
    {
        (new StoreCreatedHandler())->handle($this->created());

        (new StoreUpdatedHandler())->handle($this->updated(['metadata' => [
            'from' => ['timezone' => 'America/Chicago', 'open_utc' => '14:00', 'close_utc' => '04:30'],
            'to' => ['timezone' => 'America/Denver', 'open_utc' => '15:00', 'phone' => '+1'],
        ]]));

        $store = Store::query()->find(7);
        $this->assertSame('America/Denver', $store->timezone);
        $this->assertSame('15:00:00', $store->open_utc);
        $this->assertNull($store->close_utc, 'dropped from metadata');
        $this->assertSame('Downtown', $store->name, 'untouched');

        (new StoreUpdatedHandler())->handle($this->updated(['metadata' => ['from' => [], 'to' => null]]));

        $store = Store::query()->find(7);
        $this->assertNull($store->open_utc);
        $this->assertNull($store->timezone, 'no time zone stays visibly missing');
    }

    public function test_an_update_for_a_store_not_in_the_replica_is_ignored_not_retried(): void
    {
        (new StoreUpdatedHandler())->handle($this->updated(['name' => ['from' => 'a', 'to' => 'b']], 99));

        $this->assertSame(0, Store::query()->count());
    }

    public function test_a_created_store_gets_the_catalog_default_triggers_once(): void
    {
        Store::query()->create(['id' => 1, 'store_number' => '03795-00001', 'name' => 'Old', 'is_active' => true]);
        $this->seed(PerfectDayCatalogSeeder::class);
        $defaults = TaskTrigger::query()->where('store_id', '03795-00001')->count();
        $this->assertGreaterThan(20, $defaults);

        (new StoreCreatedHandler())->handle($this->created());

        $new = TaskTrigger::query()->where('store_id', '03795-00012');
        $this->assertSame($defaults, $new->count());
        $this->assertSame(
            TaskTrigger::query()->where('store_id', '03795-00001')->orderBy('template_id')->orderBy('type')->get(['template_id', 'type', 'offset_minutes', 'late_after_minutes', 'due_time'])->toArray(),
            TaskTrigger::query()->where('store_id', '03795-00012')->orderBy('template_id')->orderBy('type')->get(['template_id', 'type', 'offset_minutes', 'late_after_minutes', 'due_time'])->toArray(),
        );

        // A redelivered create (the head may have changed the store's triggers since) adds nothing.
        TaskTrigger::query()->where('store_id', '03795-00012')->where('template_id', TaskTemplate::query()->where('slug', 'happy-birthday')->value('id'))->delete();
        (new StoreCreatedHandler())->handle($this->created());
        $this->assertSame($defaults - 1, TaskTrigger::query()->where('store_id', '03795-00012')->count());
    }

    public function test_a_created_store_before_the_catalog_exists_gets_no_triggers(): void
    {
        (new StoreCreatedHandler())->handle($this->created());

        $this->assertSame(0, TaskTrigger::query()->count());
    }

    public function test_the_command_lists_the_stores_without_a_time_zone_or_hours(): void
    {
        Store::query()->create(['id' => 1, 'store_number' => '03795-00001', 'name' => 'Set', 'timezone' => 'America/New_York', 'open_utc' => '14:00:00', 'close_utc' => '03:00:00', 'is_active' => true]);
        Store::query()->create(['id' => 2, 'store_number' => '03795-00002', 'name' => 'No zone', 'timezone' => null, 'open_utc' => '14:00:00', 'close_utc' => '03:00:00', 'is_active' => true]);
        Store::query()->create(['id' => 3, 'store_number' => '03795-00003', 'name' => 'Nothing', 'timezone' => null, 'is_active' => false]);

        $this->artisan('stores:missing-timezones')
            ->expectsOutput('2 of 3 stores have no time zone (New York is used):')
            ->expectsOutput('  03795-00002  No zone')
            ->expectsOutput('  03795-00003  Nothing  (inactive)')
            ->expectsOutput('1 of 3 stores have no opening or closing hour:')
            ->expectsOutput('  03795-00003  Nothing  (inactive)')
            ->assertSuccessful();
    }
}
