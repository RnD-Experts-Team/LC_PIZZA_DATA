<?php

namespace App\Http\Controllers\API\PerfectDay;

use App\Http\Controllers\Controller;
use App\Http\Requests\PerfectDay\EmployeeRatingsRequest;
use App\Services\Analytics\EmployeeReportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

/**
 * An employee's shift ratings and Employee notes at a store, for their profile.
 */
class EmployeeRatingsController extends Controller
{
    /** GET /engine/stores/{store_id}/employees/{employee}/ratings?from&to: newest first. */
    public function index(EmployeeRatingsRequest $request, string $store_id, int $employee, EmployeeReportService $report): JsonResponse
    {
        $v = $request->validated();

        return response()->json($report->getEmployeeRatings(
            $store_id,
            $employee,
            isset($v['from']) ? CarbonImmutable::parse($v['from'])->startOfDay() : null,
            isset($v['to']) ? CarbonImmutable::parse($v['to'])->startOfDay() : null,
        ));
    }
}
