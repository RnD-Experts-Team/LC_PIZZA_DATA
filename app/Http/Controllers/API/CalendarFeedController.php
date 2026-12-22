<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * GET /api/calendar/feed?stores=03795-00001[,…]&from=YYYY-MM-DD&to=YYYY-MM-DD[&group=day]
 *
 * `group=day` (year view, all-stores grid): instead of `events`, `days` — each
 * store's Perfect Day tasks per day as done / pending / overdue / missed — for up to 371 days.
 * Sales and goals are `info`, so they are not counted (and not read).
 *
 * Data's part of the unified calendar (calendar-feed/v1):
 *   entry_day_summary  per store and day — the Perfect Day tasks of that day, as counts
 *   weekly_goal        per goal and week
 *   daily_sales        per store and day — sales and customers against the
 *                      SAME WEEKDAY 364 days earlier (as DSPR compares), future
 *                      days included so the manager sees last year's number
 *
 * The tasks are the `task_instances` rows of the store-local business date (the
 * generator makes them for today and tomorrow, so a later day has none yet), read
 * in one grouped query for all stores and days. An each_manager task counts once
 * per manager, whoever is looking. done = done; open = pending, or overdue once
 * its due time has passed; missed = missed; skipped and cancelled are not counted.
 * Sales are `royalty_obligation`, the number DSPR shows as "Sales".
 *
 * Who may see which stores is pizzasys's decision: the auth middleware forwards
 * the query string and the rule for this route reads `stores` from it (policy
 * "all"). Stores here are plain strings with no table to check against, so an
 * unknown number simply returns nothing.
 *
 * Times are UTC. Never sent: the answers themselves, proofs.
 */
class CalendarFeedController extends Controller
{
    private const MAX_STORES = 50;

    private const MAX_DAYS = 62;

    /** With group=day: a year — a 53-week fiscal year is 371 days. */
    private const MAX_DAYS_GROUPED = 371;

    /** The statuses a day counts; `info` and cancelled are not counted. */
    private const COUNTED = ['done' => 1, 'pending' => 1, 'overdue' => 1, 'missed' => 1, 'in_progress' => 1, 'scheduled' => 1];

    /** 52 weeks: the same weekday last year. */
    private const LAST_YEAR_DAYS = 364;

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'stores' => ['required', 'string'],
            'from'   => ['required', 'date_format:Y-m-d'],
            'to'     => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'group'  => ['nullable', 'in:day'],
        ]);
        $grouped = ($data['group'] ?? null) === 'day';
        $maxDays = $grouped ? self::MAX_DAYS_GROUPED : self::MAX_DAYS;

        $stores = array_values(array_unique(array_filter(array_map('trim', explode(',', $data['stores'])))));
        if ($stores === [] || count($stores) > self::MAX_STORES) {
            throw ValidationException::withMessages(['stores' => 'Send 1 to ' . self::MAX_STORES . ' store numbers.']);
        }
        if (Carbon::parse($data['from'])->diffInDays(Carbon::parse($data['to'])) > $maxDays) {
            throw ValidationException::withMessages(['to' => "Date range may not exceed {$maxDays} days."]);
        }

        $from = Carbon::parse($data['from'], 'UTC')->startOfDay();
        $to = Carbon::parse($data['to'], 'UTC')->startOfDay();

        $events = $this->entries($stores, $from, $to);
        if (! $grouped) { // goals and sales are `info`: nothing for a day to count
            array_push($events, ...$this->goals($stores, $from, $to));
            array_push($events, ...$this->sales($stores, $from, $to));
        }

        usort($events, fn ($a, $b) => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);

        $body = $grouped
            ? ['group' => 'day', 'days' => $this->days($events)]
            : ['events' => $events];

        return response()->json([
            'contract'     => 'calendar-feed/v1',
            'source'       => 'data',
            'generated_at' => $this->utc(now()),
            'range'        => ['from' => $data['from'], 'to' => $data['to']],
            'stores'       => array_map(fn ($n) => ['number' => $n, 'timezone' => 'UTC'], $stores),
            ...$body,
            'meta'         => ['count' => count($body['days'] ?? $body['events']), 'truncated' => false],
        ]);
    }

    /**
     * group=day: per store and day, how many things there are in each status.
     * A summary event adds its own counts; `info`, cancelled and store-less
     * events are not counted; days with nothing are left out.
     *
     * @return list<array{store: string, date: string, counts: array<string, int>}>
     */
    private function days(array $events): array
    {
        $days = [];
        foreach ($events as $e) {
            $add = isset($e['counts'])
                ? array_intersect_key($e['counts'], self::COUNTED)
                : (isset(self::COUNTED[$e['status']]) ? [$e['status'] => 1] : []);
            if ($e['store'] === null || array_sum($add) === 0) {
                continue;
            }
            $day = &$days[$e['date'] . '|' . $e['store']];
            $day ??= ['store' => $e['store'], 'date' => $e['date'], 'counts' => []];
            foreach (array_filter($add) as $status => $n) {
                $day['counts'][$status] = ($day['counts'][$status] ?? 0) + $n;
            }
            unset($day);
        }
        ksort($days);

        foreach ($days as &$day) {
            $day['counts']['total'] = array_sum($day['counts']);
        }
        unset($day);

        return array_values($days);
    }

    /** @return array<int, array<string, mixed>> */
    private function entries(array $stores, Carbon $from, Carbon $to): array
    {
        // Tasks per store, day and status. An open task is overdue once its due time
        // (UTC) has passed; skipped and cancelled ones are not counted.
        $now = Carbon::now('UTC')->format('Y-m-d H:i:s');
        $counts = [];

        foreach (DB::table('task_instances')
            ->whereIn('store_id', $stores)
            ->whereBetween('business_date', [$from->toDateString(), $to->toDateString()])
            ->whereIn('status', ['open', 'done', 'missed'])
            ->groupBy('store_id', 'business_date', 'status')
            ->selectRaw('store_id, business_date, status, COUNT(*) as n, SUM(CASE WHEN due_at <= ? THEN 1 ELSE 0 END) as late', [$now])
            ->get() as $row) {
            $day = &$counts[$row->store_id][substr((string) $row->business_date, 0, 10)];
            $day ??= ['done' => 0, 'pending' => 0, 'overdue' => 0, 'missed' => 0];

            if ($row->status === 'open') {
                $day['overdue'] += (int) $row->late;
                $day['pending'] += (int) $row->n - (int) $row->late;
            } else {
                $day[$row->status] += (int) $row->n;
            }
            unset($day);
        }

        $events = [];

        foreach ($stores as $store) {
            for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
                $date = $day->toDateString();
                $dayCounts = $counts[$store][$date] ?? null;
                $total = $dayCounts === null ? 0 : array_sum($dayCounts);
                if ($total === 0) {
                    continue;
                }

                $events[] = $this->event(
                    id: "data:entry_day_summary:{$store}:{$date}",
                    type: 'entry_day_summary',
                    layer: 'data',
                    store: $store,
                    title: "Your Perfect Day {$dayCounts['done']}/{$total}"
                        . ($dayCounts['overdue'] ? " · {$dayCounts['overdue']} overdue" : '')
                        . ($dayCounts['missed'] ? " · {$dayCounts['missed']} missed" : ''),
                    date: $date,
                    dateEnd: null,
                    status: $dayCounts['overdue'] ? 'overdue' : ($dayCounts['missed'] ? 'missed' : ($dayCounts['pending'] ? 'pending' : 'done')),
                    link: '/dashboard/perfect-day?' . http_build_query(['store' => $store, 'date' => $date]),
                    extra: [],
                    counts: $dayCounts + ['total' => $total],
                );
            }
        }

        return $events;
    }

    /** @return array<int, array<string, mixed>> */
    private function goals(array $stores, Carbon $from, Carbon $to): array
    {
        return DB::table('goals as g')
            ->join('goal_metrics as m', 'm.id', '=', 'g.goal_metric_id')
            ->whereIn('g.store_id', $stores)
            ->where('g.week_start_date', '<=', $to->toDateString())
            ->where('g.week_end_date', '>=', $from->toDateString())
            ->orderBy('g.week_start_date')->orderBy('m.name')
            ->get(['g.id', 'g.store_id', 'g.week_start_date', 'g.week_end_date', 'g.goal', 'g.updated_at', 'm.name'])
            ->map(fn ($g) => $this->event(
                id: "data:weekly_goal:{$g->id}",
                type: 'weekly_goal',
                layer: 'company',
                store: $g->store_id,
                title: "Goal: {$g->name} " . rtrim(rtrim(number_format((float) $g->goal, 2, '.', ','), '0'), '.'),
                date: Carbon::parse($g->week_start_date)->toDateString(),
                dateEnd: Carbon::parse($g->week_end_date)->toDateString(),
                status: 'info',
                link: '/goals?' . http_build_query(['store' => $g->store_id, 'week_start' => Carbon::parse($g->week_start_date)->toDateString()]),
                extra: ['metric' => $g->name, 'goal' => (float) $g->goal],
                updatedAt: $g->updated_at,
            ))
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function sales(array $stores, Carbon $from, Carbon $to): array
    {
        $lyFrom = $from->copy()->subDays(self::LAST_YEAR_DAYS);
        $lyTo = $to->copy()->subDays(self::LAST_YEAR_DAYS);

        // "store|date" => row, for this year's range and last year's together.
        $rows = DB::connection('aggregation')->table('daily_store_summary')
            ->whereIn('franchise_store', $stores)
            ->where(fn ($q) => $q
                ->whereBetween('business_date', [$from->toDateString(), $to->toDateString()])
                ->orWhereBetween('business_date', [$lyFrom->toDateString(), $lyTo->toDateString()]))
            ->get(['franchise_store', 'business_date', 'royalty_obligation', 'customer_count'])
            ->keyBy(fn ($r) => $r->franchise_store . '|' . Carbon::parse($r->business_date)->toDateString());

        $events = [];

        foreach ($stores as $store) {
            for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
                $date = $day->toDateString();
                $lyDate = $day->copy()->subDays(self::LAST_YEAR_DAYS)->toDateString();
                $now = $rows->get("{$store}|{$date}");
                $ly = $rows->get("{$store}|{$lyDate}");

                // A store with no sales history at all gets no sales events.
                if ($now === null && $ly === null) {
                    continue;
                }

                $sales = $now ? round((float) $now->royalty_obligation, 2) : null;
                $lySales = $ly ? round((float) $ly->royalty_obligation, 2) : null;
                $change = ($sales !== null && $lySales) ? round(($sales - $lySales) / $lySales * 100, 1) : null;

                $title = $sales !== null
                    ? 'Sales $' . number_format($sales) . ($change !== null ? ' (' . ($change > 0 ? '+' : ($change < 0 ? '-' : '')) . abs($change) . '%)' : '')
                    : 'LY $' . number_format((float) $lySales);

                $events[] = $this->event(
                    id: "data:daily_sales:{$store}:{$date}",
                    type: 'daily_sales',
                    layer: 'sales',
                    store: $store,
                    title: $title,
                    date: $date,
                    dateEnd: null,
                    status: 'info',
                    link: '/reports/dspr?' . http_build_query(['store' => $store, 'date' => $date]),
                    extra: [
                        'sales'        => $sales,
                        'customers'    => $now ? (int) $now->customer_count : null,
                        'ly_date'      => $lyDate,
                        'ly_sales'     => $lySales,
                        'ly_customers' => $ly ? (int) $ly->customer_count : null,
                        'change_pct'   => $change,
                        'final'        => $now !== null,
                        'currency'     => 'USD',
                    ],
                );
            }
        }

        return $events;
    }

    /** @return array<string, mixed> */
    private function event(
        string $id,
        string $type,
        string $layer,
        string $store,
        string $title,
        string $date,
        ?string $dateEnd,
        string $status,
        string $link,
        array $extra,
        ?array $counts = null,
        $updatedAt = null,
    ): array {
        $event = [
            'id'         => $id,
            'type'       => $type,
            'layer'      => $layer,
            'store'      => $store,
            'title'      => mb_substr($title, 0, 120),
            'all_day'    => true,
            'date'       => $date,
            'date_end'   => $dateEnd,
            'start'      => null,
            'end'        => null,
            'status'     => $status,
            'people'     => [],
            'link'       => $link,
            'updated_at' => $this->utc($updatedAt ?? now()),
        ];

        // Left out when empty: PHP would send [] where the contract expects an object.
        if ($extra !== []) {
            $event['extra'] = $extra;
        }

        if ($counts !== null) {
            $event['counts'] = $counts;
        }

        return $event;
    }

    private function utc($at): ?string
    {
        return $at ? Carbon::parse($at, 'UTC')->utc()->format('Y-m-d\TH:i:s\Z') : null;
    }
}
