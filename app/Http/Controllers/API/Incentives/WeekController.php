<?php

namespace App\Http\Controllers\API\Incentives;

use App\Http\Controllers\Controller;
use App\Services\Incentives\WeeklyScoreCalculator;
use App\Services\Incentives\WeekService;
use App\Services\Incentives\Week;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The weekly scorecard (specialist), and a store manager's own card. */
class WeekController extends Controller
{
    public function __construct(private readonly WeekService $weeks)
    {
    }

    public function config(): JsonResponse
    {
        return response()->json([
            'metrics' => collect(config('incentives.metrics'))->map(fn ($m, $k) => ['key' => $k, 'label' => $m['label'], 'max' => $m['max']])->values(),
            'closing' => config('incentives.closing'),
            'dispute_categories' => collect(config('incentives.dispute_categories'))->map(fn ($c, $k) => ['key' => $k] + $c)->values(),
            'positions' => config('incentives.positions'),
            'score_source' => config('incentives.score_source'),
            'labor_source' => config('incentives.labor_source'),
            'recalculable_metrics' => WeeklyScoreCalculator::RECALCULABLE,
        ]);
    }

    /** Pull Labor % / OT for this week from the HR project now (same as incentives:pull-labor). */
    public function laborRefresh(string $week, \App\Services\Incentives\HrLaborService $hr): JsonResponse
    {
        try {
            return response()->json($hr->pull(Week::parse($week)));
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function preview(string $week): JsonResponse
    {
        return response()->json($this->weeks->preview(Week::parse($week)));
    }

    public function manual(Request $request, string $week): JsonResponse
    {
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
            'stores' => ['required', 'array', 'min:1'],
            'stores.*.store_id' => ['required', 'string'],
            'stores.*.closing_online' => ['required', 'integer', 'min:0', 'max:50'],
            'stores.*.closing_store' => ['required', 'integer', 'min:0', 'max:50'],
        ]);

        return response()->json($this->weeks->saveClosing(Week::parse($week), $data['stores'], $data['note'] ?? null));
    }

    public function override(Request $request, string $week): JsonResponse
    {
        $data = $request->validate([
            'store_id' => ['required', 'string'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'changes' => ['required', 'array', 'min:1'],
            'changes.*.metric' => ['nullable', 'string'],
            'changes.*.field' => ['required', 'string'],
            'changes.*.value' => ['present'],
        ]);

        return response()->json($this->weeks->override(Week::parse($week), $data['store_id'], $data['changes'], $data['reason']));
    }

    public function overrides(Request $request, string $week): JsonResponse
    {
        return response()->json(['overrides' => $this->weeks->overrides(Week::parse($week), $request->query('store_id'))]);
    }

    public function publish(string $week): JsonResponse
    {
        return response()->json($this->weeks->publish(Week::parse($week)));
    }

    public function show(string $week): JsonResponse
    {
        return response()->json($this->weeks->published(Week::parse($week)));
    }

    /** A store manager's card: only once published. */
    public function storeCard(string $store_id, string $week, WeeklyScoreCalculator $calc): JsonResponse
    {
        $card = $calc->official($store_id, Week::parse($week));

        return $card
            ? response()->json($card)
            : response()->json(['message' => 'This week is not published yet.'], 404);
    }
}
