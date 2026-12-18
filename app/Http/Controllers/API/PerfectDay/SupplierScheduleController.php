<?php

namespace App\Http\Controllers\API\PerfectDay;

use App\Http\Controllers\Controller;
use App\Http\Requests\PerfectDay\SaveSupplierSchedulesRequest;
use App\Models\PerfectDay\StoreSupplierSchedule;
use App\Models\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Order cutoffs and delivery days per store and supplier (docs/PERFECT-DAY.md §4).
 */
class SupplierScheduleController extends Controller
{
    /** GET /engine/supplier-schedules: every row, with the store's name. */
    public function index(): JsonResponse
    {
        $names = Store::query()->pluck('name', 'store_number');

        return response()->json(
            StoreSupplierSchedule::query()->orderBy('store_id')->orderBy('supplier')->get()
                ->map(fn (StoreSupplierSchedule $row) => $this->row($row) + ['store_name' => $names->get($row->store_id)])
                ->all()
        );
    }

    /** GET /engine/stores/{store_id}/supplier-schedules */
    public function show(string $store_id): JsonResponse
    {
        return response()->json($this->forStore($store_id));
    }

    /** PUT /engine/supplier-schedules/{store_id}: replaces the store's rows. */
    public function update(SaveSupplierSchedulesRequest $request, string $store_id): JsonResponse
    {
        $store = Store::query()->where('store_number', $store_id)->firstOrFail();

        DB::transaction(function () use ($request, $store) {
            StoreSupplierSchedule::query()->where('store_id', $store->store_number)->delete();

            foreach ($request->validated('schedules') as $data) {
                StoreSupplierSchedule::query()->create($data + ['store_id' => $store->store_number]);
            }
        });

        return response()->json($this->forStore($store->store_number, $store->name));
    }

    /** @return array<int, array<string, mixed>> */
    private function forStore(string $storeNumber, ?string $name = null): array
    {
        $name ??= Store::query()->where('store_number', $storeNumber)->value('name');

        return StoreSupplierSchedule::query()->where('store_id', $storeNumber)->orderBy('supplier')->get()
            ->map(fn (StoreSupplierSchedule $row) => $this->row($row) + ['store_name' => $name])
            ->all();
    }

    /** @return array<string, mixed> */
    private function row(StoreSupplierSchedule $row): array
    {
        return [
            'store_id' => $row->store_id,
            'supplier' => $row->supplier,
            'supplier_label' => $row->label(),
            'cutoff_weekday' => $row->cutoff_weekday,
            'cutoff_time' => substr($row->cutoff_time, 0, 5),
            'delivery_weekday' => $row->delivery_weekday,
            'next_cutoff_on' => $row->next_cutoff_on?->toDateString(),
        ];
    }
}
