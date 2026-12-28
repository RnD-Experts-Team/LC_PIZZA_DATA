<?php

namespace App\Http\Controllers\API\Kpi;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kpi\SaveDoublersRequest;
use App\Http\Requests\Kpi\SaveLcAuditAmountsRequest;
use App\Http\Requests\Kpi\SaveManagersRequest;
use App\Http\Requests\Kpi\SavePeriodWeeksRequest;
use App\Http\Requests\Kpi\SaveStoreOfMonthRequest;
use App\Http\Requests\Kpi\StoreFlexDayRequest;
use App\Models\Kpi\KpiFlexDay;
use App\Models\Kpi\KpiStoreOfMonth;
use App\Models\User;
use App\Services\Kpi\FlexSuggestionService;
use App\Services\Kpi\KpiPaymentService;
use App\Services\Kpi\KpiPeriodService;
use App\Services\Kpi\KpiService;
use Illuminate\Http\JsonResponse;

/** The store and manager KPI of a fiscal period, and everything picked by hand for it. */
class KpiPeriodController extends Controller
{
    public function __construct(private readonly KpiService $kpi, private readonly KpiPeriodService $periods)
    {
    }

    /** GET /stores/{store_id}/kpi/{year}/{period} */
    public function store(string $store_id, int $year, int $period): JsonResponse
    {
        return response()->json($this->kpi->store($store_id, $year, $period));
    }

    /** GET /kpi/people: everyone who can be picked as a manager, a Doubler or in a flex day */
    public function people(): JsonResponse
    {
        return response()->json(['data' => User::query()->toBase()->orderBy('name')->orderBy('id')->get(['id', 'name'])]);
    }

    /** GET /kpi/{year}/{period}: every store and every manager */
    public function show(int $year, int $period): JsonResponse
    {
        return response()->json($this->kpi->period($year, $period));
    }

    /** PUT /kpi/{year}/{period}/weeks {weeks: [Tuesday, ...]} */
    public function weeks(SavePeriodWeeksRequest $request, int $year, int $period): JsonResponse
    {
        $this->periods->setWeeks($year, $period, $request->validated('weeks'));

        return response()->json(['weeks' => $this->periods->weeks($year, $period)]);
    }

    /** PUT /kpi/{year}/{period}/store-of-month {store: number | null} */
    public function storeOfMonth(SaveStoreOfMonthRequest $request, int $year, int $period): JsonResponse
    {
        $store = $request->validated('store');
        $key = ['year' => $year, 'period' => $period];

        $store === null
            ? KpiStoreOfMonth::query()->where($key)->delete()
            : KpiStoreOfMonth::query()->updateOrCreate($key, ['store_id' => $store]);

        return response()->json(['store_of_month' => $store]);
    }

    /** PUT /kpi/{year}/{period}/doublers {user_ids: [...]} */
    public function doublers(SaveDoublersRequest $request, int $year, int $period): JsonResponse
    {
        $this->periods->setDoublers($year, $period, $request->validated('user_ids'));

        return response()->json(['user_ids' => $request->validated('user_ids')]);
    }

    /** PUT /kpi/{year}/{period}/lc-audit-amounts {amounts: [{user_id, amount}, ...]}: only the people sent */
    public function lcAuditAmounts(SaveLcAuditAmountsRequest $request, int $year, int $period): JsonResponse
    {
        $this->periods->setLcAuditAmounts($year, $period, $request->validated('amounts'));

        return response()->json(['amounts' => $request->validated('amounts')]);
    }

    /** PUT /kpi/weeks/{week_start}/stores/{store_id}/managers {user_ids: [...]} */
    public function managers(SaveManagersRequest $request, string $week_start, string $store_id): JsonResponse
    {
        $this->periods->setManagers($week_start, $store_id, $request->validated('user_ids'));

        return response()->json(['user_ids' => $request->validated('user_ids')]);
    }

    /** GET /kpi/{year}/{period}/flex-suggestions: extra days off by Screens, to add as flex days or ignore */
    public function flexSuggestions(FlexSuggestionService $suggestions, int $year, int $period): JsonResponse
    {
        return response()->json(['data' => $suggestions->period($year, $period)]);
    }

    /** GET /kpi/{year}/{period}/payments: what was paid on, every version, newest first */
    public function payments(KpiPaymentService $payments, int $year, int $period): JsonResponse
    {
        return response()->json(['data' => $payments->versions($year, $period)]);
    }

    /** POST /kpi/{year}/{period}/payments: record everyone's KPI as it is now */
    public function savePayment(KpiPaymentService $payments, int $year, int $period): JsonResponse
    {
        return response()->json(['version' => $payments->save($year, $period, (int) auth()->id())], 201);
    }

    /** POST /kpi/flex-days {date, absent_user_id, covering_user_id} */
    public function addFlexDay(StoreFlexDayRequest $request): JsonResponse
    {
        return response()->json(KpiFlexDay::query()->create($request->validated() + ['created_by_user_id' => auth()->id()]), 201);
    }

    /** DELETE /kpi/flex-days/{flexDay} */
    public function removeFlexDay(int $flexDay): JsonResponse
    {
        KpiFlexDay::query()->findOrFail($flexDay)->delete();

        return response()->json(['message' => 'Flex day removed.']);
    }
}
