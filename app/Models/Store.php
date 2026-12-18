<?php

namespace App\Models;

use App\Models\PerfectDay\StoreCashSetting;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Replica of the pizzasys stores table (fed by auth.v1.store.* events).
 * `id` is the pizzasys primary key; `store_number` is the external id
 * ("03795-00012") used in every API path and `store_id` column.
 */
class Store extends Model
{
    public $incrementing = false;

    protected $keyType = 'int';

    protected $fillable = [
        'id',
        'store_number',
        'name',
        'timezone',
        'open_utc',
        'close_utc',
        'is_active',
    ];

    protected $casts = [
        'id' => 'integer',
        'is_active' => 'boolean',
    ];

    /** What a store with no time zone set is treated as (shown as a warning in the schedule preview). */
    public const DEFAULT_TIMEZONE = 'America/New_York';

    /**
     * The day `open_utc` / `close_utc` were written into pizzasys (2026-10-29, from the Syrian column of
     * the store-hours sheet). It was US summer time then, so those UTC times are the store's opening
     * hours as they were in summer. Read once on that date, they give the store's local opening time,
     * which the store keeps all year: the UTC instant moves an hour when US clocks change, the local
     * time does not.
     */
    public const HOURS_SET_ON = '2026-10-29';

    /** The store's IANA time zone, or New York when none is set. */
    public function zone(): string
    {
        return $this->timezone ?: self::DEFAULT_TIMEZONE;
    }

    public function hasZone(): bool
    {
        return filled($this->timezone);
    }

    /** A stored UTC opening or closing time as the store's local time of day ("HH:MM:SS"), null when unset. */
    public function localTime(?string $utc): ?string
    {
        return $utc === null ? null : Carbon::parse(self::HOURS_SET_ON.' '.$utc, 'UTC')->setTimezone($this->zone())->format('H:i:s');
    }

    /**
     * The store's opening and closing instants (UTC) on a store-local day, at the same local time every day
     * of the year (see HOURS_SET_ON). null for an hour the store does not have. Close at or before open is
     * the next day.
     *
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    public function hoursOn(Carbon $day): array
    {
        $date = $day->copy()->setTimezone($this->zone())->toDateString();
        $at = fn (?string $local) => $local === null ? null : Carbon::parse("{$date} {$local}", $this->zone())->utc();

        $open = $at($this->localTime($this->open_utc));
        $close = $at($this->localTime($this->close_utc));

        if ($open !== null && $close !== null && $close->lte($open)) {
            $close->addDay();
        }

        return [$open, $close];
    }

    public function cashSettings(): HasOne
    {
        return $this->hasOne(StoreCashSetting::class, 'store_id', 'store_number');
    }
}
