<?php

namespace App\Services\Incentives;

use App\Models\EnteredKey;
use App\Models\EnteredKeyValue;
use Illuminate\Support\Facades\DB;

/**
 * Numbers the incentives module keeps in the existing manual-entry tables
 * (entered_keys / entered_key_values), with the same versioning as
 * ValueController: a change keeps the old row (is_mistaken) and adds a new
 * current row linked by corrected_from_id. The incentive keys have no
 * key_store_rules, so store managers never see them as due.
 */
class EnteredValueService
{
    private array $keyIds = [];

    /** Id of an incentive key by its config name (config/incentives.php keys). */
    public function keyId(string $name): int
    {
        $label = config("incentives.keys.{$name}") ?? throw new \InvalidArgumentException("Unknown incentive key {$name}");

        return $this->keyIds[$label] ??= EnteredKey::query()->firstOrCreate(
            ['label' => $label],
            ['data_type' => 'decimal', 'is_active' => true],
        )->id;
    }

    /** The current row itself (to see who wrote it). */
    public function currentRow(int $keyId, string $storeId, string $date): ?EnteredKeyValue
    {
        return EnteredKeyValue::query()
            ->where(['key_id' => $keyId, 'store_id' => $storeId])
            ->whereDate('entry_date', $date)
            ->current()
            ->orderByDesc('id')
            ->first();
    }

    public function current(int $keyId, string $storeId, string $date): ?float
    {
        $value = EnteredKeyValue::query()
            ->where(['key_id' => $keyId, 'store_id' => $storeId])
            ->whereDate('entry_date', $date)
            ->current()
            ->orderByDesc('id')
            ->value('value_number');

        return $value === null ? null : (float) $value;
    }

    /** @return array<string, float> store_id => value */
    public function currentForStores(int $keyId, string $date): array
    {
        return EnteredKeyValue::query()
            ->where('key_id', $keyId)
            ->whereDate('entry_date', $date)
            ->current()
            ->orderBy('id')
            ->get(['store_id', 'value_number'])
            ->mapWithKeys(fn ($row) => [$row->store_id => (float) $row->value_number])
            ->all();
    }

    public function save(int $keyId, string $storeId, string $date, float $value, ?string $note, ?int $userId): EnteredKeyValue
    {
        $identity = ['key_id' => $keyId, 'store_id' => $storeId, 'entry_date' => $date];
        $attributes = ['value_number' => $value, 'note' => $note, 'user_id' => $userId];

        return DB::transaction(function () use ($identity, $attributes) {
            $current = EnteredKeyValue::query()
                ->where(['key_id' => $identity['key_id'], 'store_id' => $identity['store_id']])
                ->whereDate('entry_date', $identity['entry_date'])
                ->current()->orderByDesc('id')->lockForUpdate()->first();

            if (!$current) {
                return EnteredKeyValue::create($identity + $attributes + ['is_mistaken' => false]);
            }

            if (abs((float) $current->value_number - $attributes['value_number']) < 0.00005) {
                $current->update(['note' => $attributes['note'] ?? $current->note]);

                return $current;
            }

            $current->update(['is_mistaken' => true, 'superseded_at' => now()]);

            return EnteredKeyValue::create($identity + $attributes + [
                'is_mistaken' => false,
                'corrected_from_id' => $current->id,
            ]);
        });
    }
}
