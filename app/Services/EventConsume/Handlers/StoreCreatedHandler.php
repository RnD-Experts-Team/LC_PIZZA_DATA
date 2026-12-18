<?php

namespace App\Services\EventConsume\Handlers;

use App\Models\PerfectDay\TaskTrigger;
use App\Models\Store;
use App\Services\EventConsume\EventHandlerInterface;
use App\Services\EventConsume\Handlers\Concerns\ReplicatesStores;
use Database\Seeders\PerfectDayCatalogSeeder;
use Illuminate\Support\Facades\DB;

class StoreCreatedHandler implements EventHandlerInterface
{
    use ReplicatesStores;

    public function handle(array $event): void
    {
        $storePayload = $this->extractStorePayload($event);

        $id = $this->resolveStorePk($event, $storePayload);
        if ($id <= 0) {
            throw new \Exception('StoreCreatedHandler: missing/invalid store.id');
        }

        // stores.store_number is pizzasys' external `store_id` string, the
        // {store_id} segment in our API routes.
        $storeNumber = $this->extractStoreNumber($storePayload);
        if ($storeNumber === null) {
            throw new \Exception("StoreCreatedHandler: missing store_id (store number) for store {$id}");
        }

        $attributes = array_merge(
            [
                'store_number' => $storeNumber,
                'name' => $this->stringOrNull(data_get($storePayload, 'name')),
                'is_active' => $this->boolOrNull(data_get($storePayload, 'is_active')) ?? true,
            ],
            $this->scheduleFromMetadata(data_get($storePayload, 'metadata')),
        );

        DB::transaction(function () use ($id, $attributes) {
            // Redelivery of a create is a full refresh.
            $store = Store::query()->find($id) ?? new Store(['id' => $id]);
            $store->fill($attributes)->save();

            // A new store gets the Perfect Day catalog's default triggers, like the stores that
            // existed when the catalog was seeded. A redelivered create finds triggers and adds none.
            if ($store->is_active && ! TaskTrigger::query()->where('store_id', $store->store_number)->exists()) {
                app(PerfectDayCatalogSeeder::class)->seedStore($store->store_number);
            }
        });
    }
}
