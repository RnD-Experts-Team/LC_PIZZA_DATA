<?php

namespace App\Services\DoughSauce;

use App\Models\Dough_SauceIngredient;
use App\Models\Dough_SauceRecipe;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * How much dough and sauce a store's sales used on one day — that day itself.
 *
 * Until 2026-11 this was the same weekday averaged over the last four of them (a
 * forecast); see sourceDates() for why it changed. The notes below on recipes,
 * the two reads and `unmapped` still hold.
 *
 * WHAT THIS REPLACES
 * ------------------
 * A spreadsheet that pulled raw order lines, multiplied each sold item by a
 * recipe table, averaged four matching weekdays and divided by a per-ingredient
 * divisor. Everything above is the same arithmetic; what changes is that the
 * recipe table is a table, the multipliers that were hidden inside formulas are
 * data, and an item the recipe table does not know about is reported instead of
 * being silently counted as zero.
 *
 * WHY IT IS CHEAP
 * ---------------
 * daily_item_summary already exists and is already maintained — order_line_hot ->
 * hourly_item_summary -> daily_item_summary, rebuilt twice a day. So this reads
 * one pre-aggregated, indexed, partitioned table for four specific dates rather
 * than scanning order lines. The four dates are also all at least 7 days old,
 * which puts them at or before the rebuild window's start: they are settled.
 *
 * WHY TWO QUERIES AND NOT A JOIN
 * ------------------------------
 * Sales live in `aggregation`; the recipe tables live in the application
 * database. Those are separate schemas with their own host settings in
 * config/database.php, so a statement joining across them could work on one
 * machine and fail on another. Instead: read the recipes (about 82 rows), read
 * the sales for four dates, multiply in PHP. The recipe side is small and fully
 * indexed, the sales side is one grouped read of a partitioned table, and the
 * multiplication is a few hundred iterations.
 *
 * The date arithmetic that a SQL join used to do is done here instead, by
 * `recipeMap()` building one map per date from the effective-dated rows. Same
 * result: each day is multiplied by the recipe that was in force on that day, not
 * by today's.
 *
 * WHAT IT DOES NOT DO
 * -------------------
 * It does not apply a buffer and it does not produce a plan. The buffer is a
 * store manager's decision and lives in AuditApp. This returns `base`; someone
 * else multiplies.
 */
class DoughSaucePlanService
{
    /** Accounts whose items are expected to consume dough or sauce. */
    private const CONSUMING_ACCOUNTS = ['Pizza', 'HNR', 'Bread'];

    /**
     * Before the A14 tasks: the retired Perfect Day task "Dough and sauce counts" (template
     * `dough-and-sauce-counts`), one step per ingredient whose slug is the ingredient key
     * (old keys 36, 35 and 34). Still read for the days it holds.
     */
    private const MORNING_TEMPLATE = 'dough-and-sauce-counts';

    private const MORNING_STEPS = ['dough_18oz', 'dough_10oz', 'sauce'];

    /**
     * Now: the "On hand (usable)" column of the item list "Is there enough dough and sauce for today?"
     * in the "Dough and sauce checklist" task, one row per ingredient (ref_key = ingredient key).
     */
    private const CHECKLIST_TEMPLATE = 'ds-daily-checklist';

    private const CHECKLIST_STEP = 'dough_sauce_on_hand';

    /**
     * @return array<string, mixed>
     */
    public function dailyPlan(
        string $store,
        CarbonInterface $date,
        int $lookback = 4,
        bool $includeRefunded = false,
    ): array {
        $dates = $this->sourceDates($date, $lookback);

        $sales       = $this->salesByDateAndItem($store, $dates, $includeRefunded);
        $recipes     = $this->recipeMap($dates);
        $ingredients = $this->ingredients();

        $totals    = $this->multiply($sales, $recipes);
        $daysFound = count(array_unique(array_column($sales, 'business_date')));

        $rows = [];

        foreach ($ingredients as $ingredient) {
            $values = [];

            foreach ($dates as $d) {
                if (isset($totals[$d][$ingredient->key])) {
                    $values[$d] = $totals[$d][$ingredient->key];
                }
                // A date with no row for this ingredient contributes nothing. It is
                // reported through days_found rather than being averaged as a zero.
            }

            // No sales rows at all for the day means it has not been aggregated
            // yet: null, not zero. A day that has rows but none for this
            // ingredient genuinely used none of it: 0.
            $average = $values
                ? array_sum($values) / count($values)
                : ($daysFound > 0 ? 0.0 : null);
            $divisor = (float) $ingredient->divisor ?: 1.0;

            $rows[] = [
                'key'      => $ingredient->key,
                'name'     => $ingredient->name,
                'unit'     => $ingredient->unit,
                'divisor'  => $divisor,
                // Keyed by date so a missing day is visibly missing rather than
                // shifting the others along.
                'values'   => array_map(
                    fn ($d) => isset($values[$d]) ? round($values[$d], 4) : null,
                    $dates
                ),
                'average'  => $average === null ? null : round($average, 4),
                // What the store sold that day, in balls / containers.
                'base'     => $average === null ? null : round($average / $divisor, 4),
            ];
        }

        return [
            'store'            => $store,
            'date'             => $date->toDateString(),
            'weekday'          => $date->format('l'),
            'source_dates'     => $dates,
            'days_found'       => $daysFound,
            'lookback'         => $lookback,
            'include_refunded' => $includeRefunded,
            'ingredients'      => $rows,
            'unmapped'         => $this->unmapped($sales, $recipes),
            // What the first-shift manager counted on `date` itself, returned as
            // entered. Not part of `base`; the caller does any comparing.
            'morning_count'    => $this->morningCount([$store], [$date->toDateString()])[$store][$date->toDateString()],
        ];
    }

    /**
     * What the store is expected to use on $date, per ingredient key: the average of the same weekday in
     * the four weeks before it, through the recipes, the way the plan is estimated until the day's sales
     * are built. In the unit managers count in: 18 oz and 10 oz dough in single balls (the plan's base for
     * 10 oz is in units of 12), sauce in containers, to the nearest half. null for an ingredient when none
     * of the four days has sales: a missing projection, never 0. The Perfect Day dough & sauce tasks
     * compare their counts with it.
     *
     * @return array<string, float|null>
     */
    public function projectedUsage(string $store, CarbonInterface $date): array
    {
        $day   = Carbon::parse($date->toDateString());
        $dates = array_map(fn (int $weeks) => $day->copy()->subWeeks($weeks)->toDateString(), [4, 3, 2, 1]);

        $sales  = $this->salesByDateAndItem($store, $dates, false);
        $totals = $this->multiply($sales, $this->recipeMap($dates));

        return $this->ingredients()->mapWithKeys(function ($ingredient) use ($sales, $totals) {
            // A day without sales of this ingredient is left out of the average, not counted as 0.
            $average = collect($totals)->pluck($ingredient->key)->filter(fn ($value) => $value !== null)->avg()
                ?? ($sales === [] ? null : 0.0);

            return [$ingredient->key => match (true) {
                $average === null => null,
                $ingredient->key === 'sauce' => round($average / ((float) $ingredient->divisor ?: 1.0) * 2) / 2,
                default => round($average),
            }];
        })->all();
    }

    /**
     * The first-shift count for every store x date, exactly as entered.
     *
     * One query for the whole request — the batch plan calls this too, once.
     * Only the current answer (is_mistaken = 0); if two current rows exist the
     * newest wins, never a sum. A missing answer is null, not zero.
     *
     * @param  array<int, string>  $stores
     * @param  array<int, string>  $dates  Y-m-d
     * @return array<string, array<string, array<string, float|null>>>  store -> date -> ingredient -> count
     */
    public function morningCount(array $stores, array $dates): array
    {
        $out = [];

        foreach ($stores as $store) {
            foreach ($dates as $date) {
                $out[$store][$date] = array_fill_keys(self::MORNING_STEPS, null);
            }
        }

        if (! $stores || ! $dates) {
            return $out;
        }

        // Current answers only; with several managers' tasks on one day the newest result wins.
        $rows = DB::table('task_step_results as r')
            ->join('task_instances as i', 'i.id', '=', 'r.instance_id')
            ->join('task_steps as s', 's.id', '=', 'r.step_id')
            ->join('task_templates as t', 't.id', '=', 's.template_id')
            ->where('t.slug', self::MORNING_TEMPLATE)
            ->whereIn('s.slug', self::MORNING_STEPS)
            ->whereIn('i.store_id', $stores)
            ->whereIn('i.business_date', $dates)
            ->where('r.is_mistaken', false)
            ->orderBy('r.id')
            ->get(['s.slug as step', 'i.store_id', 'i.business_date', 'r.value_number']);

        foreach ($rows as $row) {
            $store = (string) $row->store_id;
            $date  = Carbon::parse($row->business_date)->toDateString();

            if (isset($out[$store][$date])) {
                $out[$store][$date][$row->step] =
                    $row->value_number === null ? null : (float) $row->value_number;
            }
        }

        // The checklist's on-hand counts, where there are any, win over the old task's.
        $counted = DB::table('task_result_items as ri')
            ->join('task_step_results as r', 'r.id', '=', 'ri.result_id')
            ->join('task_instances as i', 'i.id', '=', 'r.instance_id')
            ->join('task_steps as s', 's.id', '=', 'r.step_id')
            ->join('task_templates as t', 't.id', '=', 's.template_id')
            ->where('t.slug', self::CHECKLIST_TEMPLATE)
            ->where('s.slug', self::CHECKLIST_STEP)
            ->whereIn('ri.ref_key', self::MORNING_STEPS)
            ->whereIn('i.store_id', $stores)
            ->whereIn('i.business_date', $dates)
            ->where('r.is_mistaken', false)
            ->orderBy('r.id')
            ->get(['ri.ref_key', 'i.store_id', 'i.business_date', 'ri.value']);

        foreach ($counted as $row) {
            $store = (string) $row->store_id;
            $date  = Carbon::parse($row->business_date)->toDateString();

            if (isset($out[$store][$date]) && $row->value !== null) {
                $out[$store][$date][$row->ref_key] = (float) $row->value;
            }
        }

        return $out;
    }

    /**
     * The date itself — `base` is what the store actually sold that day.
     *
     * It used to be the same weekday four times back (-7, -14, -21, -28), averaged:
     * a forecast. The client wants the real figure instead, even though it only
     * exists once the day has been aggregated (the next morning's 10:30 rebuild);
     * until then `base` is null.
     *
     * `$lookback` is still accepted so existing callers do not get a 422, and is
     * ignored. The batch plan calls this too, so both endpoints change together.
     *
     * @return array<int, string>
     */
    public function sourceDates(CarbonInterface $date, int $lookback = 4): array
    {
        return [$date->toDateString()];
    }

    /**
     * What sold, per date and item — the only read against `aggregation`.
     *
     * Already grouped by the database, so what comes back is one row per item per
     * day: a few hundred rows for a four-date window, not order lines.
     *
     * @param  array<int, string>  $dates
     * @return array<int, array<string, mixed>>
     */
    private function salesByDateAndItem(string $store, array $dates, bool $includeRefunded): array
    {
        $quantity = $includeRefunded
            ? 's.quantity_sold'
            : '(s.quantity_sold - s.refunded_quantity)';

        return DB::connection('aggregation')
            ->table('daily_item_summary as s')
            ->where('s.franchise_store', $store)
            ->whereIn('s.business_date', $dates)
            ->groupBy('s.business_date', 's.item_id')
            ->orderBy('s.business_date')
            ->get([
                DB::raw('s.business_date as business_date'),
                's.item_id',
                DB::raw('MAX(s.menu_item_name) as menu_item_name'),
                DB::raw('MAX(s.menu_item_account) as menu_item_account'),
                DB::raw("SUM({$quantity}) as quantity"),
                // Kept separate from `quantity`: the unmapped report counts what was
                // sold, which should not move when the caller flips include_refunded.
                DB::raw('SUM(s.quantity_sold) as quantity_sold'),
            ])
            ->map(fn ($r) => [
                'business_date'     => Carbon::parse($r->business_date)->toDateString(),
                'item_id'           => (string) $r->item_id,
                'menu_item_name'    => $r->menu_item_name,
                'menu_item_account' => $r->menu_item_account,
                'quantity'          => (float) $r->quantity,
                'quantity_sold'     => (float) $r->quantity_sold,
            ])
            ->all();
    }

    /**
     * The recipe in force on each date: date -> item_id -> ingredient key -> qty.
     *
     * This is the effective-dating rule the SQL join used to express, moved into
     * PHP because the two sides now live in different databases. One read of the
     * rows that touch the window at all, then a pass per date. ~82 rows.
     *
     * @param  array<int, string>  $dates
     * @return array<string, array<string, array<string, float>>>
     */
    private function recipeMap(array $dates): array
    {
        if (! $dates) {
            return [];
        }

        $rows = Dough_SauceRecipe::query()
            ->effectiveWithin(min($dates), max($dates))
            ->with(['menuItem:id,item_id', 'ingredient:id,key'])
            ->get();

        $map = [];

        foreach ($dates as $date) {
            $map[$date] = [];

            foreach ($rows as $row) {
                $from = $row->effective_from?->toDateString();
                $to   = $row->effective_to?->toDateString();

                if ($from === null || $from > $date) {
                    continue;
                }

                if ($to !== null && $to < $date) {
                    continue;
                }

                $itemId = $row->menuItem?->item_id;
                $key    = $row->ingredient?->key;

                if ($itemId === null || $key === null) {
                    continue;
                }

                $map[$date][$itemId][$key] = (float) $row->qty;
            }
        }

        return $map;
    }

    /**
     * Sales x recipe, summed per date and ingredient.
     *
     * @param  array<int, array<string, mixed>>  $sales
     * @param  array<string, array<string, array<string, float>>>  $recipes
     * @return array<string, array<string, float>>
     */
    private function multiply(array $sales, array $recipes): array
    {
        $totals = [];

        foreach ($sales as $row) {
            $lines = $recipes[$row['business_date']][$row['item_id']] ?? null;

            if (! $lines) {
                continue;
            }

            foreach ($lines as $key => $qty) {
                $totals[$row['business_date']][$key] =
                    ($totals[$row['business_date']][$key] ?? 0.0) + $row['quantity'] * $qty;
            }
        }

        return $totals;
    }

    /**
     * Items that sold, whose account says they consume dough or sauce, and that no
     * recipe covers.
     *
     * THIS IS NOT OPTIONAL. The spreadsheet's lookup was IFERROR(VLOOKUP(...), 0):
     * an item it did not recognise became a zero, indistinguishable from an item
     * that genuinely sold none. On real data that was 17 items and 1,772 units —
     * Webberoni alone was 234 whole pizzas counted as needing no dough — leaving
     * every plan about 1.7% short with nobody informed.
     *
     * Returning these in the same response is the difference between fixing that
     * bug and moving it into a codebase where it is harder to find.
     *
     * The account filter matters as much as the check: a soft drink with no recipe
     * is correct, and warning about it would teach people to ignore the warning
     * that matters.
     *
     * Costs no query of its own — it is the same sales rows the plan was built
     * from, filtered to the ones the recipe map had nothing for.
     *
     * @param  array<int, array<string, mixed>>  $sales
     * @param  array<string, array<string, array<string, float>>>  $recipes
     * @return array<int, array<string, mixed>>
     */
    private function unmapped(array $sales, array $recipes): array
    {
        $out = [];

        foreach ($sales as $row) {
            if (! in_array($row['menu_item_account'], self::CONSUMING_ACCOUNTS, true)) {
                continue;
            }

            if (! empty($recipes[$row['business_date']][$row['item_id']])) {
                continue;
            }

            $id = $row['item_id'];

            if (! isset($out[$id])) {
                $out[$id] = [
                    'item_id'  => $id,
                    'name'     => $row['menu_item_name'],
                    'account'  => $row['menu_item_account'],
                    'quantity' => 0,
                ];
            }

            $out[$id]['quantity'] += (int) $row['quantity_sold'];
        }

        usort($out, fn ($a, $b) => $b['quantity'] <=> $a['quantity']);

        return array_values($out);
    }

    /** @return \Illuminate\Support\Collection<int, \App\Models\Dough_SauceIngredient> */
    private function ingredients()
    {
        return Dough_SauceIngredient::query()
            ->active()
            ->orderBy('sort_order')
            ->get(['key', 'name', 'unit', 'divisor']);
    }
}
