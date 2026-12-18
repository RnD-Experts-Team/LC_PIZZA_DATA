<?php

namespace App\Services\EventConsume\Handlers\Concerns;

/**
 * Shared parsing for pizzasys store events.
 *
 * `auth.v1.store.created` carries a full snapshot at data.store:
 *   {id, store_id, name, metadata, is_active, created_at, updated_at}
 *
 * `auth.v1.store.updated` carries only deltas:
 *   {store_id: <int pk>, changed_fields: {name|metadata|is_active: {from,to}}, updated_at}
 * and a changed `metadata` arrives as the whole new object in `to`.
 *
 * Note the name collision: on `created`, `store_id` is the external STRING
 * ("03795-00012"); on `updated`, `store_id` is the integer PK. They are
 * resolved separately below, so do not merge these two lookups.
 *
 * metadata.open_utc / close_utc ("HH:MM", UTC) and metadata.timezone (IANA)
 * feed the stores replica; everything else in metadata is ignored.
 */
trait ReplicatesStores
{
    protected function extractStorePayload(array $event): array
    {
        foreach (['data.store', 'store', 'payload.store'] as $path) {
            $store = data_get($event, $path);
            if (is_array($store)) {
                return $store;
            }
        }

        return [];
    }

    /** The integer primary key, however this particular event spells it. */
    protected function resolveStorePk(array $event, array $storePayload): int
    {
        $id = $this->asInt(data_get($storePayload, 'id'));
        if ($id > 0) {
            return $id;
        }

        // On `updated`, data.store_id IS the integer pk.
        return $this->asInt(
            data_get($event, 'data.store_id')
            ?? data_get($event, 'store_id')
        );
    }

    /** The external store number string, e.g. "03795-00012". */
    protected function extractStoreNumber(array $storePayload): ?string
    {
        // pizzasys calls it store_id; prefer that.
        $value = $this->stringOrNull(data_get($storePayload, 'store_id'));
        if ($value !== null) {
            return $value;
        }

        return $this->stringOrNull(data_get($storePayload, 'store_number'));
    }

    /**
     * open_utc, close_utc and timezone out of a metadata value (array, or the
     * JSON string it may arrive as). A key that is absent or malformed comes
     * back null: a store without a time zone stays visibly without one (the
     * generator uses New York for it, and the schedule preview says so).
     *
     * @return array{open_utc: ?string, close_utc: ?string, timezone: ?string}
     */
    protected function scheduleFromMetadata(mixed $metadata): array
    {
        if (is_string($metadata)) {
            $metadata = json_decode($metadata, true);
        }
        if (!is_array($metadata)) {
            $metadata = [];
        }

        $timezone = $this->stringOrNull(data_get($metadata, 'timezone'));
        if ($timezone !== null && !in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            $timezone = null;
        }

        return [
            'open_utc' => $this->timeOrNull(data_get($metadata, 'open_utc')),
            'close_utc' => $this->timeOrNull(data_get($metadata, 'close_utc')),
            'timezone' => $timezone,
        ];
    }

    /** "HH:MM" or "HH:MM:SS" as "HH:MM:SS"; anything else null. */
    protected function timeOrNull(mixed $value): ?string
    {
        $value = $this->stringOrNull($value);

        if ($value === null || preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', $value, $m) !== 1) {
            return null;
        }

        return sprintf('%s:%s:%s', $m[1], $m[2], $m[3] ?? '00');
    }

    protected function boolOrNull(mixed $value): ?bool
    {
        if ($value === null) {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }

    protected function stringOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $value = trim($value);

            return $value === '' ? null : $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return null;
    }

    protected function asInt(mixed $v): int
    {
        if (is_int($v)) {
            return $v;
        }

        if (is_string($v) && ctype_digit($v)) {
            return (int) $v;
        }

        if (is_numeric($v)) {
            return (int) $v;
        }

        return 0;
    }
}
