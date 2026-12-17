<?php

namespace App\Services\Incentives;

use App\Models\Incentives\IncAssignment;
use App\Models\Incentives\IncScoreOverride;
use App\Models\Incentives\IncWeek;
use App\Models\Incentives\IncWeekScore;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The weekly scorecard: preview, closing entry, overrides, publish. */
class WeekService
{
    public const CARD_FIELDS = ['closing_online', 'closing_store', 'total'];
    public const METRIC_FIELDS = ['goal', 'actual', 'points'];

    public function __construct(
        private readonly WeeklyScoreCalculator $calculator,
        private readonly StoreDirectory $stores,
        private readonly EnteredValueService $values,
        private readonly AuditLogger $audit,
        private readonly IncentiveEvents $events,
    ) {
    }

    public function weekRow(Week $week): IncWeek
    {
        return IncWeek::query()->firstOrCreate(['week_start' => $week->key()], ['status' => 'draft', 'version' => 0]);
    }

    /** Live cards for every store of the week, and what is missing before publishing. */
    public function preview(Week $week): array
    {
        $cards = array_map(fn (string $s) => $this->calculator->live($s, $week), $this->stores->forWeek($week));
        $row = $this->weekRow($week);

        return [
            'week_start' => $week->key(),
            'week_end' => $week->end()->toDateString(),
            'status' => $row->status,
            'version' => $row->version,
            'published_at' => $row->published_at?->toIso8601String(),
            'can_publish' => collect($cards)->every(fn ($c) => $c['missing'] === []),
            'missing' => collect($cards)->filter(fn ($c) => $c['missing'] !== [])
                ->map(fn ($c) => ['store_id' => $c['store_id'], 'missing' => $c['missing']])->values(),
            'stores' => $cards,
        ];
    }

    /** Closing counts per store, written to entered_key_values (keys Closing Online / Closing Store). */
    public function saveClosing(Week $week, array $rows, ?string $note): array
    {
        $online = $this->values->keyId('closing_online');
        $store = $this->values->keyId('closing_store');

        DB::transaction(function () use ($week, $rows, $note, $online, $store) {
            foreach ($rows as $row) {
                $this->assertStore($row['store_id']);
                $this->values->save($online, $row['store_id'], $week->key(), (int) $row['closing_online'], $note, Auth::id());
                $this->values->save($store, $row['store_id'], $week->key(), (int) $row['closing_store'], $note, Auth::id());
            }
        });

        return $this->preview($week);
    }

    /**
     * The specialist changes any field of a store's card. Reason required.
     * After publishing, the store gets a new version and its manager is told.
     *
     * @param array<int, array{metric: ?string, field: string, value: mixed}> $changes
     */
    public function override(Week $week, string $storeId, array $changes, string $reason): array
    {
        $this->assertStore($storeId);
        $metrics = config('incentives.metrics');
        $before = $this->calculator->live($storeId, $week);

        // An actual on a metric without a simple rule needs its points too.
        foreach ($changes as $i => $c) {
            $metric = $c['metric'] ?? null;
            if ($metric === null && !in_array($c['field'], self::CARD_FIELDS, true)) {
                throw ValidationException::withMessages(["changes.$i.field" => "Field {$c['field']} needs a metric."]);
            }
            if ($metric !== null && (!isset($metrics[$metric]) || !in_array($c['field'], self::METRIC_FIELDS, true))) {
                throw ValidationException::withMessages(["changes.$i" => "Unknown metric/field {$metric}.{$c['field']}."]);
            }
            if ($c['value'] !== null && in_array($c['field'], ['points', 'actual', 'closing_online', 'closing_store', 'total'], true) && !is_numeric($c['value'])) {
                throw ValidationException::withMessages(["changes.$i.value" => 'Must be a number.']);
            }
            if ($c['field'] === 'points' && $c['value'] !== null && ((float) $c['value'] < 0 || (float) $c['value'] > (float) $metrics[$metric]['max'])) {
                throw ValidationException::withMessages(["changes.$i.value" => "Points for {$metric} must be between 0 and {$metrics[$metric]['max']}."]);
            }
            if (in_array($c['field'], ['closing_online', 'closing_store'], true) && $c['value'] !== null
                && ((float) $c['value'] < 0 || floor((float) $c['value']) != (float) $c['value'])) {
                throw ValidationException::withMessages(["changes.$i.value" => 'A closing count is a whole number, 0 or more.']);
            }
            if ($c['field'] === 'total' && $c['value'] !== null && (float) $c['value'] < 0) {
                throw ValidationException::withMessages(["changes.$i.value" => 'The total cannot be negative.']);
            }
            if ($c['field'] === 'actual' && $metric !== null && !in_array($metric, WeeklyScoreCalculator::RECALCULABLE, true)) {
                $hasPoints = collect($changes)->contains(fn ($x) => ($x['metric'] ?? null) === $metric && $x['field'] === 'points');
                if (!$hasPoints) {
                    throw ValidationException::withMessages(["changes.$i" => "{$metrics[$metric]['label']} points are not recalculated from the actual here; send its points in the same change."]);
                }
            }
        }

        DB::transaction(function () use ($week, $storeId, $changes, $reason, $before) {
            foreach ($changes as $c) {
                $old = $this->currentValue($before, $c['metric'] ?? null, $c['field']);
                $override = IncScoreOverride::create([
                    'store_id' => $storeId,
                    'week_start' => $week->key(),
                    'metric' => $c['metric'] ?? null,
                    'field' => $c['field'],
                    'old_value' => $old === null ? null : (string) $old,
                    'new_value' => $c['value'] === null ? null : (string) $c['value'],
                    'reason' => $reason,
                    'user_id' => Auth::id(),
                ]);
                $this->audit->log('override', $override->id, trim(($c['metric'] ?? 'card') . '.' . $c['field'], '.'), $old, $c['value'], $reason);
            }

            if ($this->weekRow($week)->status === 'published') {
                $this->snapshot($week, $storeId);
                $this->notifyStore($week, $storeId, 'incentive_card_edited', 'Your scorecard was updated',
                    "Your scorecard for the week of {$week->key()} was changed: {$reason}");
            }
        });

        return $this->calculator->live($storeId, $week);
    }

    /** @return \Illuminate\Support\Collection<int, IncScoreOverride> */
    public function overrides(Week $week, ?string $storeId = null)
    {
        return IncScoreOverride::query()
            ->where('week_start', $week->key())
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->orderByDesc('id')
            ->get();
    }

    /** Freeze every store's card, mark the week published, tell the managers and the Toolbox. */
    public function publish(Week $week): array
    {
        $preview = $this->preview($week);
        if (!$preview['can_publish']) {
            throw ValidationException::withMessages(['week' => 'Cannot publish: data is missing for ' . collect($preview['missing'])->pluck('store_id')->implode(', ') . '.']);
        }
        if ($preview['stores'] === []) {
            throw ValidationException::withMessages(['week' => 'No store has goals or assignments in this week.']);
        }

        DB::transaction(function () use ($week, $preview) {
            $row = $this->weekRow($week);
            $row->update([
                'status' => 'published',
                'version' => $row->version + 1,
                'published_by' => Auth::id(),
                'published_at' => now(),
            ]);

            foreach ($preview['stores'] as $card) {
                $this->snapshot($week, $card['store_id'], $card);
                $this->notifyStore($week, $card['store_id'], 'incentive_week_published', 'Weekly scorecard published',
                    "Your scorecard for the week of {$week->key()} is ready: {$card['score']} ({$card['label']}).");
            }

            $this->audit->log('publish', $week->key(), null, null, 'version ' . $row->version, null);
        });

        return $this->preview($week);
    }

    /** All stores, original (published) and after disputes. */
    public function published(Week $week): array
    {
        $row = $this->weekRow($week);
        $cards = [];
        foreach ($this->stores->forWeek($week) as $storeId) {
            if ($card = $this->calculator->official($storeId, $week)) {
                $cards[] = $card;
            }
        }

        return ['week_start' => $week->key(), 'status' => $row->status, 'version' => $row->version, 'stores' => $cards];
    }

    private function snapshot(Week $week, string $storeId, ?array $card = null): IncWeekScore
    {
        $card ??= $this->calculator->live($storeId, $week);
        $version = (int) IncWeekScore::query()->where(['week_start' => $week->key(), 'store_id' => $storeId])->max('version') + 1;

        $snap = IncWeekScore::create([
            'week_start' => $week->key(),
            'store_id' => $storeId,
            'version' => $version,
            'points_total' => $card['points_total'],
            'closing_penalty' => $card['closing']['penalty'],
            'score' => $card['score'],
            'label' => $card['label'],
            'total_overridden' => $card['total_override'] !== null,
            'lines' => array_map(fn ($l) => array_intersect_key($l, array_flip(['metric', 'label', 'goal', 'actual', 'points', 'max', 'lost'])), $card['lines']),
            'closing' => ['online' => $card['closing']['online'], 'store' => $card['closing']['store'], 'penalty' => $card['closing']['penalty']],
        ]);

        $this->events->publish('data.v1.incentive.week.published', [
            'week_start' => $week->key(),
            'store_id' => $storeId,
            'version' => $version,
            'score' => $snap->score,
            'label' => $snap->label,
            'lines' => $snap->lines,
            'closing' => $snap->closing,
        ]);

        return $snap;
    }

    private function notifyStore(Week $week, string $storeId, string $type, string $title, string $body): void
    {
        $userIds = IncAssignment::query()->where(['week_start' => $week->key(), 'store_id' => $storeId])->pluck('user_id')->all();
        $this->events->notify($userIds, $type, $title, $body, "/incentives/scorecard?store={$storeId}&week={$week->key()}");
    }

    private function currentValue(array $card, ?string $metric, string $field): mixed
    {
        if ($metric === null) {
            return match ($field) {
                'closing_online' => $card['closing']['online'],
                'closing_store' => $card['closing']['store'],
                'total' => $card['score'],
                default => null,
            };
        }

        foreach ($card['lines'] as $line) {
            if ($line['metric'] === $metric) {
                return $line[$field] ?? null;
            }
        }

        return null;
    }

    private function assertStore(string $storeId): void
    {
        if (!$this->stores->exists($storeId)) {
            throw ValidationException::withMessages(['store_id' => "Store {$storeId} does not exist."]);
        }
    }
}
