<?php

namespace App\Console\Commands;

use App\Models\Store;
use Illuminate\Console\Command;

/**
 * Every store pizzasys sent without a time zone (metadata.timezone). Their tasks run on New York time
 * until one is set in pizzasys; the schedule preview says so too. Stores without opening hours are listed
 * as well: their opening, closing and every-N-minutes tasks are never made.
 */
class ListStoresWithoutTimezone extends Command
{
    protected $signature = 'stores:missing-timezones';

    protected $description = 'List the stores with no time zone (treated as New York) or no opening hours';

    public function handle(): int
    {
        $stores = Store::query()->orderBy('store_number')->get();
        $noZone = $stores->filter(fn (Store $store) => ! $store->hasZone());
        $noHours = $stores->filter(fn (Store $store) => $store->open_utc === null || $store->close_utc === null);

        $this->line("{$noZone->count()} of {$stores->count()} stores have no time zone (New York is used):");
        $noZone->each(fn (Store $store) => $this->line("  {$store->store_number}  {$store->name}".($store->is_active ? '' : '  (inactive)')));

        $this->line("{$noHours->count()} of {$stores->count()} stores have no opening or closing hour:");
        $noHours->each(fn (Store $store) => $this->line("  {$store->store_number}  {$store->name}".($store->is_active ? '' : '  (inactive)')));

        return self::SUCCESS;
    }
}
