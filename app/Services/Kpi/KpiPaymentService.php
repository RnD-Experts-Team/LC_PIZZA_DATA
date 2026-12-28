<?php

namespace App\Services\Kpi;

use App\Models\Kpi\KpiPayment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The record of what people were paid on. The KPI itself stays open and keeps recalculating. */
class KpiPaymentService
{
    public function __construct(private readonly KpiService $kpi)
    {
    }

    /** Saves every manager's KPI as it is now, as the period's next version. */
    public function save(int $year, int $period, int $savedBy): int
    {
        $kpi = $this->kpi->period($year, $period);
        abort_if($kpi['final_labor_unavailable'], 503, 'Final labor could not be read from Hiring, so nothing was saved. Try again in a minute.');

        $managers = array_filter($kpi['managers'], fn (array $m): bool => $m['kpi'] !== null);

        if ($managers === []) {
            throw ValidationException::withMessages(['period' => 'Nobody has a KPI in this period yet.']);
        }

        return DB::transaction(function () use ($year, $period, $savedBy, $managers): int {
            $version = 1 + (int) KpiPayment::query()->where('year', $year)->where('period', $period)->max('version');

            foreach ($managers as $manager) {
                KpiPayment::query()->create(
                    ['year' => $year, 'period' => $period, 'version' => $version, 'saved_by_user_id' => $savedBy]
                    + array_intersect_key($manager, array_flip(['user_id', 'position', 'base', 'flex', 'bonus', 'kpi']))
                    + ['lc_audit' => $manager['lc_audit']['earned']]
                );
            }

            return $version;
        });
    }

    /** Every version of the period, newest first. @return list<array<string, mixed>> */
    public function versions(int $year, int $period): array
    {
        $payments = KpiPayment::query()->where('year', $year)->where('period', $period)->orderByDesc('version')->get();
        $names = User::query()->whereIn('id', $payments->pluck('user_id')->concat($payments->pluck('saved_by_user_id'))->unique())->pluck('name', 'id');

        return $payments->groupBy('version')->map(fn ($rows, int $version): array => [
            'version' => $version,
            'saved_at' => $rows[0]->created_at,
            'saved_by' => ['user_id' => $rows[0]->saved_by_user_id, 'name' => $names[$rows[0]->saved_by_user_id] ?? null],
            'managers' => $rows->map(fn (KpiPayment $p): array => ['name' => $names[$p->user_id] ?? null]
                + $p->only(['user_id', 'position', 'base', 'flex', 'bonus', 'kpi', 'lc_audit']))->sortBy('name')->values()->all(),
        ])->values()->all();
    }
}
