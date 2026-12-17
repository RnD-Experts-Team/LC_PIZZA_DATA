<?php

namespace App\Http\Controllers\API\Incentives;

use App\Http\Controllers\Controller;
use App\Models\Incentives\IncKpiCorrection;
use App\Models\Incentives\IncKpiResult;
use App\Services\Incentives\MonthlyKpiCalculator;
use App\Services\Incentives\MonthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The month: weeks, LC audit, store of the month, lock, KPI, finalize, export, corrections. */
class MonthController extends Controller
{
    public function __construct(private readonly MonthService $months)
    {
    }

    public function setup(string $month): JsonResponse
    {
        return response()->json($this->months->setup($month));
    }

    public function weeks(Request $request, string $month): JsonResponse
    {
        $data = $request->validate(['weeks' => ['required', 'array'], 'weeks.*' => ['string']]);

        return response()->json($this->months->setWeeks($month, $data['weeks']));
    }

    public function lcAudit(Request $request, string $month): JsonResponse
    {
        $data = $request->validate([
            'stores' => ['required', 'array', 'min:1'],
            'stores.*.store_id' => ['required', 'string'],
            'stores.*.percent' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        return response()->json($this->months->saveLcAudit($month, $data['stores']));
    }

    public function storeOfMonth(Request $request, string $month): JsonResponse
    {
        $data = $request->validate(['store_id' => ['required', 'string']]);

        return response()->json($this->months->pickStoreOfMonth($month, $data['store_id']));
    }

    public function storeOfMonthPeople(Request $request, string $month): JsonResponse
    {
        $data = $request->validate(['user_ids' => ['present', 'nullable', 'array'], 'user_ids.*' => ['integer'], 'reason' => ['required', 'string', 'min:3']]);

        return response()->json($this->months->storeOfMonthPeople($month, $data['user_ids'], $data['reason']));
    }

    public function lock(string $month): JsonResponse
    {
        return response()->json($this->months->lock($month));
    }

    public function kpiPreview(string $month, MonthlyKpiCalculator $kpi): JsonResponse
    {
        return response()->json($kpi->compute($month));
    }

    public function finalize(string $month, MonthlyKpiCalculator $kpi): JsonResponse
    {
        return response()->json($this->months->finalize($month, $kpi));
    }

    /**
     * One person's month ("مؤشري"): the finalized result when the month is
     * finalized, otherwise the running calculation (is_final = false).
     */
    public function person(Request $request, int $userId, MonthlyKpiCalculator $kpi): JsonResponse
    {
        $month = (string) $request->validate(['month' => ['required', 'date_format:Y-m']])['month'];
        $person = \App\Models\Incentives\IncPerson::query()->where('user_id', $userId)->first();
        abort_unless($person, 404, 'This user is not part of the incentives KPI.');

        $row = $this->months->row($month);
        $final = IncKpiResult::query()->where(['month' => $month, 'user_id' => $userId])->with('corrections')->first();
        $result = $final?->toArray() ?? collect($kpi->compute($month)['people'])->firstWhere('user_id', $userId);

        return response()->json([
            'month' => $month,
            'status' => $row->status,
            'is_final' => $final !== null,
            'person' => $person->only(['user_id', 'name', 'position', 'shift', 'start_date']),
            'result' => $result,
        ]);
    }

    /** The signed-in user's own month. */
    public function mine(Request $request, MonthlyKpiCalculator $kpi): JsonResponse
    {
        return $this->person($request, (int) \Illuminate\Support\Facades\Auth::id(), $kpi);
    }

    public function results(string $month): JsonResponse
    {
        return response()->json($this->months->results($month));
    }

    /** CSV (opens in Excel). An .xlsx export needs phpoffice/phpspreadsheet, not installed yet. */
    public function export(string $month): StreamedResponse
    {
        $rows = IncKpiResult::query()->where('month', $month)->orderBy('user_id')->get();
        $names = \App\Models\Incentives\IncPerson::query()->pluck('name', 'user_id');

        return response()->streamDownload(function () use ($rows, $names) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['User ID', 'Name', 'Average', 'Absence', 'Coverage', 'Store of month', 'Final %', 'LC $', 'Excluded']);
            foreach ($rows as $r) {
                fputcsv($out, [$r->user_id, $names[$r->user_id] ?? '', $r->average, $r->absence, $r->coverage, $r->store_of_month, $r->final_percent, $r->lc_amount, $r->excluded_reason]);
            }
            fclose($out);
        }, "incentives-{$month}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function requestCorrection(Request $request, IncKpiResult $result): JsonResponse
    {
        $data = $request->validate([
            'field' => ['required', 'in:final_percent,lc_amount'],
            'value' => ['required', 'numeric'],
            'reason' => ['required', 'string', 'min:3'],
        ]);

        return response()->json($this->months->requestCorrection($result, $data['field'], (float) $data['value'], $data['reason']), 201);
    }

    public function approveCorrection(IncKpiCorrection $correction): JsonResponse
    {
        return response()->json($this->months->approveCorrection($correction));
    }
}
