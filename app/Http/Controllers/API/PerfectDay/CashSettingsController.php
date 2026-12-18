<?php

namespace App\Http\Controllers\API\PerfectDay;

use App\Http\Controllers\Controller;
use App\Http\Requests\PerfectDay\SaveCashSettingsRequest;
use App\Models\PerfectDay\StoreCashSetting;
use App\Models\Store;
use App\Services\PerfectDay\TaskInstanceService;
use Illuminate\Http\JsonResponse;

/**
 * Safe fund, register float, tolerance and bank details per store.
 */
class CashSettingsController extends Controller
{
    public function __construct(private readonly TaskInstanceService $tasks)
    {
    }

    /** GET /engine/cash-settings: every store, with defaults where none is saved. */
    public function index(): JsonResponse
    {
        $rows = StoreCashSetting::query()->get()->keyBy('store_id');

        return response()->json(
            Store::query()->orderBy('store_number')->get()->map(
                fn (Store $s) => $this->tasks->cashSettingsFrom($s->store_number, $rows->get($s->store_number)) + ['store_name' => $s->name]
            )->all()
        );
    }

    /** GET /engine/stores/{store_id}/cash-settings */
    public function show(string $store_id): JsonResponse
    {
        return response()->json($this->tasks->cashSettings($store_id));
    }

    /** PUT /engine/cash-settings/{store_id} */
    public function update(SaveCashSettingsRequest $request, string $store_id): JsonResponse
    {
        $store = Store::query()->where('store_number', $store_id)->firstOrFail();

        StoreCashSetting::query()->updateOrCreate(['store_id' => $store->store_number], $request->validated());

        return response()->json($this->tasks->cashSettings($store->store_number) + ['store_name' => $store->name]);
    }
}
