<?php

namespace App\Services\Incentives;

use App\Models\Incentives\Dispute;
use App\Models\Incentives\DisputeDecision;
use App\Models\Incentives\DisputeItem;
use App\Models\Incentives\IncWeekScore;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Disputes are submitted in the Toolbox and arrive here as an event. Here:
 * the specialist recommends, the meeting decides. Returned points =
 * lost × percent (13/20, 50% → 3.5 back → 16.5). For closing the percent
 * reduces the penalty (50% of −25 → −12.5).
 */
class DisputeService
{
    public function __construct(
        private readonly MonthService $months,
        private readonly AuditLogger $audit,
        private readonly IncentiveEvents $events,
    ) {
    }

    /**
     * From toolbox.v1.incentive.dispute.submitted. The numbers are copied from
     * the published snapshot here, never from the payload. Idempotent.
     */
    public function ingest(array $p): Dispute
    {
        $week = Week::parse((string) ($p['week_start'] ?? ''), 'week_start');
        $storeId = (string) ($p['store_id'] ?? '');

        $snap = IncWeekScore::query()->where(['store_id' => $storeId, 'week_start' => $week->key()])->orderByDesc('version')->first();
        if (!$snap) {
            throw new \RuntimeException("Dispute for unpublished week {$week->key()} store {$storeId}");
        }

        return DB::transaction(function () use ($p, $week, $storeId, $snap) {
            $toolboxId = (int) ($p['dispute_id'] ?? 0);
            if ($toolboxId <= 0) {
                throw new \RuntimeException('Dispute event without dispute_id');
            }
            $dispute = Dispute::query()->firstOrNew(['toolbox_dispute_id' => $toolboxId]);
            if ($dispute->exists) {
                return $dispute->load('items'); // already received (NATS can redeliver)
            }

            $month = $this->months->forWeek($week);
            $dispute->fill([
                'store_id' => $storeId,
                'week_start' => $week->key(),
                'submitted_by' => $p['submitted_by_user_id'] ?? null,
                'submitted_at' => $p['submitted_at'] ?? now(),
                'explanation' => $p['explanation'] ?? null,
                'status' => 'submitted',
                'is_late' => $month !== null && $month->status !== 'open',
                'attachments' => $p['attachments'] ?? [],
            ])->save();

            $lines = collect($snap->lines)->keyBy('metric');
            foreach (array_unique($p['metrics'] ?? []) as $metric) {
                if ($metric === 'closing') {
                    $snapshot = ['online' => $snap->closing['online'] ?? 0, 'store' => $snap->closing['store'] ?? 0, 'lost' => (float) ($snap->closing['penalty'] ?? 0)];
                } elseif ($lines->has($metric)) {
                    $l = $lines[$metric];
                    $snapshot = ['goal' => $l['goal'], 'actual' => $l['actual'], 'points' => $l['points'], 'max' => $l['max'], 'lost' => $l['lost']];
                } else {
                    continue;
                }
                $dispute->items()->create(['metric' => $metric, 'snapshot' => $snapshot]);
            }

            return $dispute->load('items');
        });
    }

    /** @param array<int, array{metric: string, category: ?string, percent: ?float, note: ?string}> $items */
    public function recommend(Dispute $dispute, array $items): Dispute
    {
        $byMetric = $dispute->items->keyBy('metric');
        foreach ($items as $i => $row) {
            $item = $byMetric[$row['metric']] ?? throw ValidationException::withMessages(["items.$i.metric" => "This dispute has no {$row['metric']} line."]);
            if ($row['category'] !== null) {
                $this->assertWithinCap($row['category'], (float) ($row['percent'] ?? 0), "items.$i.percent");
            }
            $item->update([
                'recommended_category' => $row['category'],
                'recommended_percent' => $row['percent'],
                'recommendation_note' => $row['note'] ?? null,
            ]);
        }
        if ($dispute->status === 'submitted') {
            $dispute->update(['status' => 'under_review']);
        }

        return $dispute->fresh('items');
    }

    /** A decision on one line. category null = rejected (0%). Can be changed later; each change is a new row. */
    public function decide(DisputeItem $item, ?string $category, float $percent, ?string $note): DisputeItem
    {
        if ($category === null) {
            $percent = 0.0;
        } else {
            $this->assertWithinCap($category, $percent, 'percent');
        }

        $lost = (float) ($item->snapshot['lost'] ?? 0);
        $returned = round($lost * $percent / 100, 2);

        DB::transaction(function () use ($item, $category, $percent, $note, $returned) {
            $previous = $item->latestDecision;
            DisputeDecision::create([
                'dispute_item_id' => $item->id,
                'category' => $category,
                'percent' => $percent,
                'points_returned' => $returned,
                'note' => $note,
                'decided_by' => Auth::id(),
            ]);

            $dispute = $item->dispute;
            $allDecided = $dispute->items()->whereDoesntHave('decisions')->doesntExist();
            $dispute->update(['status' => $allDecided ? 'decided' : 'under_review']);

            $this->audit->log('decision', $item->id, $item->metric,
                $previous ? "{$previous->category} {$previous->percent}%" : null,
                ($category ?? 'rejected') . " {$percent}% (+{$returned})", $note);

            $this->events->publish('data.v1.incentive.dispute.decided', [
                'dispute_id' => $dispute->toolbox_dispute_id,
                'metric' => $item->metric,
                'category' => $category,
                'percent' => $percent,
                'points_returned' => $returned,
                'status' => $dispute->status,
            ]);
            $this->events->notify([$dispute->submitted_by], 'incentive_dispute_decided', 'Dispute decision',
                "Your dispute on {$item->metric} for the week of {$dispute->week_start}: " . ($category === null ? 'rejected.' : "{$percent}% approved, {$returned} points back."),
                "/incentives/disputes/{$dispute->toolbox_dispute_id}");
        });

        return $item->fresh(['latestDecision', 'decisions']);
    }

    private function assertWithinCap(string $category, float $percent, string $field): void
    {
        $cats = config('incentives.dispute_categories');
        if (!isset($cats[$category])) {
            throw ValidationException::withMessages([$field => "Unknown category {$category}."]);
        }
        if ($percent < 0 || $percent > $cats[$category]['cap']) {
            throw ValidationException::withMessages([$field => "{$cats[$category]['label']} allows 0–{$cats[$category]['cap']}%."]);
        }
    }
}
