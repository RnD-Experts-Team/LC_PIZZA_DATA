<?php

namespace App\Http\Controllers\API\Incentives;

use App\Http\Controllers\Controller;
use App\Models\Incentives\Dispute;
use App\Models\Incentives\DisputeItem;
use App\Services\Incentives\DisputeService;
use App\Services\Incentives\MonthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Review and decision. Submitting is in the Toolbox. */
class DisputeController extends Controller
{
    public function __construct(private readonly DisputeService $disputes)
    {
    }

    /**
     * Filters (all optional, combined with AND): month, week, status
     * (submitted|under_review|decided), store_id, metric (has a line for it),
     * pending=1 (not fully decided yet).
     */
    public function index(Request $request, MonthService $months): JsonResponse
    {
        $f = $request->validate([
            'month' => ['nullable', 'string'],
            'week' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', 'in:submitted,under_review,decided'],
            'store_id' => ['nullable', 'string', 'max:50'],
            'metric' => ['nullable', 'string', 'max:50'],
            'pending' => ['nullable', 'boolean'],
        ]);

        $q = Dispute::query()->with(['items.latestDecision'])->orderByDesc('id');
        if (!empty($f['month'])) {
            $q->whereIn('week_start', $months->row($f['month'])->weeks ?? []);
        }
        if (!empty($f['week'])) {
            $q->where('week_start', $f['week']);
        }
        if (!empty($f['status'])) {
            $q->where('status', $f['status']);
        }
        if (!empty($f['store_id'])) {
            $q->where('store_id', $f['store_id']);
        }
        if (!empty($f['metric'])) {
            $q->whereHas('items', fn ($i) => $i->where('metric', $f['metric']));
        }
        if ($request->boolean('pending')) {
            $q->where('status', '!=', 'decided');
        }

        return response()->json(['disputes' => $q->get()]);
    }

    public function recommend(Request $request, Dispute $dispute): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.metric' => ['required', 'string'],
            'items.*.category' => ['nullable', 'string'],
            'items.*.percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.note' => ['nullable', 'string', 'max:1000'],
        ]);

        return response()->json($this->disputes->recommend($dispute->load('items'), $data['items']));
    }

    public function decide(Request $request, DisputeItem $item): JsonResponse
    {
        $data = $request->validate([
            'category' => ['nullable', 'string'],
            'percent' => ['required_with:category', 'nullable', 'numeric', 'min:0', 'max:100'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        return response()->json($this->disputes->decide($item, $data['category'] ?? null, (float) ($data['percent'] ?? 0), $data['note'] ?? null));
    }
}
