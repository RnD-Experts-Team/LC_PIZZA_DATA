<?php

namespace App\Services\PerfectDay;

use Carbon\CarbonInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** The OperationsPizza feeds the Perfect Day generator reads, and its one absence import (shared secret). */
class OperationsExportClient
{
    /** @return array<int, array<string, mixed>> */
    public function shifts(CarbonInterface $from, CarbonInterface $to): array
    {
        return $this->get('/api/v1/perfect-day/shifts', [
            'from' => $this->iso($from),
            'to' => $this->iso($to),
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    public function clockOuts(CarbonInterface $since): array
    {
        return $this->get('/api/v1/perfect-day/clock-outs', ['since' => $this->iso($since)]);
    }

    /**
     * Old call-off and no-call-no-show debriefs, for Operations to turn into absences of the shifts they match.
     * Throws when the call fails.
     *
     * @param  array<int, array{debrief_id: int, store_number: string, employee_id: int, date: string, type: string, note: string, created_at: string}>  $rows
     * @return array<int, array{debrief_id: int, matched: bool, assignment_id?: int}>
     */
    public function importAbsences(array $rows): array
    {
        $results = $this->http()
            ->timeout(60)
            ->post($this->base().'/api/v1/perfect-day/absences/import', ['rows' => $rows])
            ->throw()
            ->json('results');

        if (! is_array($results)) {
            throw new RuntimeException('Operations absences/import returned no results array');
        }

        return $results;
    }

    private function get(string $path, array $query): array
    {
        $data = $this->http()
            ->timeout(15)
            ->get($this->base().$path, $query)
            ->throw()
            ->json('data');

        if (! is_array($data)) {
            throw new RuntimeException("Operations {$path} returned no data array");
        }

        return $data;
    }

    private function http(): PendingRequest
    {
        return Http::withHeaders(['X-Secret-Key' => config('services.operations.secret_key')])->acceptJson();
    }

    private function base(): string
    {
        $base = rtrim((string) config('services.operations.base_url'), '/');

        if ($base === '') {
            throw new RuntimeException('OPERATIONS_API_URL is not set');
        }

        return $base;
    }

    /** UTC with a trailing Z: a +00:00 offset breaks in a query string. */
    private function iso(CarbonInterface $time): string
    {
        return $time->copy()->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
