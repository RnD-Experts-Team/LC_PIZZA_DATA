<?php

namespace App\Http\Controllers\API\PerfectDay;

use App\Http\Controllers\Controller;
use App\Http\Requests\PerfectDay\BusyDayRangeRequest;
use App\Http\Requests\PerfectDay\StoreBusyDayRequest;
use App\Models\PerfectDay\BusyDay;
use Illuminate\Http\JsonResponse;

/**
 * Head side: days the stores are busy; triggers may fire only on them or never on them.
 */
class BusyDayController extends Controller
{
    /** GET /engine/busy-days?from&to */
    public function index(BusyDayRangeRequest $request): JsonResponse
    {
        $v = $request->validated();

        $days = BusyDay::query()
            ->when(isset($v['from']), fn ($q) => $q->whereDate('date', '>=', $v['from']))
            ->when(isset($v['to']), fn ($q) => $q->whereDate('date', '<=', $v['to']))
            ->orderBy('date')
            ->orderBy('id')
            ->get();

        return response()->json($days->map(fn (BusyDay $d) => $this->payload($d))->all());
    }

    /** POST /engine/busy-days: store_id null = every store. */
    public function store(StoreBusyDayRequest $request): JsonResponse
    {
        return response()->json($this->payload(BusyDay::create($request->validated())), 201);
    }

    /** DELETE /engine/busy-days/{id} */
    public function destroy(int $id): JsonResponse
    {
        BusyDay::query()->findOrFail($id)->delete();

        return response()->json(['message' => 'Busy day removed.']);
    }

    /** @return array<string, mixed> */
    private function payload(BusyDay $day): array
    {
        return [
            'id' => $day->id,
            'store_id' => $day->store_id,
            'date' => $day->date->toDateString(),
            'label' => $day->label,
        ];
    }
}
