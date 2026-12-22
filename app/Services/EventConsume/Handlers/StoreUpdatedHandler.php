<?php

namespace App\Services\EventConsume\Handlers;

use App\Models\Store;
use App\Services\EventConsume\EventHandlerInterface;
use App\Services\EventConsume\Handlers\Concerns\ReplicatesStores;
use Illuminate\Support\Facades\DB;

/**
 * `auth.v1.store.updated` carries deltas only:
 *   {store_id: <int pk>, changed_fields: {name|metadata|is_active: {from,to}}}
 * pizzasys tracks exactly those three fields, so store_number never changes.
 * A changed metadata arrives whole in `to`, so open_utc / close_utc / timezone
 * are re-read from it (a key that is gone from it clears the time, and the
 * zone falls back to the default). An update for a store that is not in the
 * replica is ignored (see below), not retried.
 */
class StoreUpdatedHandler implements EventHandlerInterface
{
    use ReplicatesStores;

    public function handle(array $event): void
    {
        $id = $this->resolveStorePk($event, $this->extractStorePayload($event));
        if ($id <= 0) {
            throw new \Exception('StoreUpdatedHandler: missing/invalid store id');
        }

        $changed = data_get($event, 'data.changed_fields');
        $changed = is_array($changed) ? $changed : [];

        DB::transaction(function () use ($id, $changed) {
            $store = Store::query()->lockForUpdate()->find($id);

            // A store the replica has never seen (it predates the events, or its
            // create has not arrived): nothing to update, and a delta carries no
            // store_number to build a row from. Retrying would never succeed, so
            // return quietly; `stores:import` fills the replica, and a created
            // event is a full refresh.
            if ($store === null) {
                return;
            }

            $update = [];

            if (array_key_exists('name', $changed)) {
                $update['name'] = $this->stringOrNull(data_get($changed, 'name.to'));
            }

            if (array_key_exists('is_active', $changed)) {
                $active = $this->boolOrNull(data_get($changed, 'is_active.to'));
                if ($active !== null) {
                    $update['is_active'] = $active;
                }
            }

            if (array_key_exists('metadata', $changed)) {
                $update = array_merge($update, $this->scheduleFromMetadata(data_get($changed, 'metadata.to')));
            }

            if ($update !== []) {
                $store->update($update);
            }
        });
    }
}
