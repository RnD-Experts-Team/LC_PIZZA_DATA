<?php

namespace App\Console\Commands;

use App\Models\Store;
use App\Services\EventConsume\Handlers\Concerns\ReplicatesStores;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Fills the stores replica for stores that existed before the auth.v1.store.*
 * events were consumed. Reads a CSV export of the pizzasys (pizza_auth) `stores`
 * table with the columns id, store_id, name, metadata, is_active (header row
 * required, any column order, metadata as the JSON text). Idempotent upsert by
 * id; prints nothing. A row without a valid id or store_id is skipped.
 * See docs/PERFECT-DAY.md section 1.
 */
class ImportStores extends Command
{
    use ReplicatesStores;

    protected $signature = 'stores:import {csv : CSV export of the pizza_auth stores table}';

    protected $description = 'Upsert the stores replica from a CSV export of the pizzasys stores table';

    public function handle(): int
    {
        $path = (string) $this->argument('csv');
        $handle = is_file($path) ? fopen($path, 'rb') : false;

        if ($handle === false) {
            throw new RuntimeException("stores:import: cannot read {$path}");
        }

        try {
            $header = fgetcsv($handle);

            if ($header === false || $header === [null]) {
                throw new RuntimeException('stores:import: the CSV is empty');
            }

            // Strip a UTF-8 BOM from the first heading.
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
            $columns = array_flip(array_map(fn ($name) => strtolower(trim((string) $name)), $header));

            foreach (['id', 'store_id'] as $required) {
                if (! isset($columns[$required])) {
                    throw new RuntimeException("stores:import: the CSV has no {$required} column");
                }
            }

            DB::transaction(function () use ($handle, $columns) {
                while (($row = fgetcsv($handle)) !== false) {
                    $cell = fn (string $name) => isset($columns[$name]) ? ($row[$columns[$name]] ?? null) : null;

                    $id = $this->asInt($cell('id'));
                    $number = $this->stringOrNull($cell('store_id'));

                    if ($id <= 0 || $number === null) {
                        continue;
                    }

                    $store = Store::query()->find($id) ?? new Store(['id' => $id]);
                    $store->fill([
                        'store_number' => $number,
                        'name' => $this->stringOrNull($cell('name')),
                        'is_active' => $this->boolOrNull($cell('is_active')) ?? true,
                    ] + $this->scheduleFromMetadata($cell('metadata')))->save();
                }
            });
        } finally {
            fclose($handle);
        }

        return self::SUCCESS;
    }
}
