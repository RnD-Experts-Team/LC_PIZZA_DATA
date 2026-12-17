<?php

/*
|--------------------------------------------------------------------------
| Store-manager incentives
|--------------------------------------------------------------------------
| Fixed business rules decided by the client. Everything here is read by the
| services in app/Services/Incentives. A week is Tuesday..Monday and is
| always identified by its Tuesday ('Y-m-d'); a month by 'Y-m'.
*/

return [

    /*
     | Where the weekly goal/actual/points per metric come from.
     |   reports : the existing store score in ReportsController (production).
     |   fixture : storage/app/incentives/fixture-lines.json, written by
     |             IncentivesDemoSeeder. Local testing only.
     */
    'score_source' => env('INCENTIVES_SCORE_SOURCE', 'reports'),

    /*
     | LOCAL TESTING ONLY. Adds POST /api/incentives/dev/event, which runs a
     | Toolbox event through its handler, for machines without NATS. Never on
     | in production (also refused there in code).
     */
    /*
     | LOCAL TESTING: limit the module to these stores (comma list), so demo
     | data is not mixed with real stores that have goals. Empty = all stores.
     */
    'only_stores' => array_values(array_filter(array_map('trim', explode(',', (string) env('INCENTIVES_ONLY_STORES', ''))))),

    'dev_tools' => (bool) env('INCENTIVES_DEV_TOOLS', false),

    /*
     | The seven scored metrics, in display order, with their maximum points
     | (sum = 100). `source_keys` are the `key` values the existing store
     | score uses for the same category.
     */
    'metrics' => [
        'labor' => ['label' => 'Labor', 'max' => 30, 'source_keys' => ['labor', 'normal_hours']],
        'hnr' => ['label' => 'HNR+', 'max' => 20, 'source_keys' => ['hnr_plus', 'hnr']],
        'orders_vs_sales' => ['label' => 'Orders vs Sales', 'max' => 15, 'source_keys' => ['orders_vs_sales']],
        'overtime_hours' => ['label' => 'Overtime', 'max' => 10, 'source_keys' => ['overtime_hours']],
        'portal' => ['label' => 'Portal', 'max' => 10, 'source_keys' => ['portal']],
        'transfer_in' => ['label' => 'Transfer In', 'max' => 7.5, 'source_keys' => ['transfer_in']],
        'items_turned_off' => ['label' => 'Items Turned Off', 'max' => 7.5, 'source_keys' => ['items_turned_off']],
    ],

    /* Closing deductions from the whole score, per closing. */
    'closing' => [
        'online_penalty' => 25,
        'store_penalty' => 35,
    ],

    /* entered_keys labels created by IncentiveKeysSeeder (no key_store_rules on purpose). */
    'keys' => [
        'closing_online' => 'Closing Online',
        'closing_store' => 'Closing Store',
        'lc_audit' => 'LC Audit %',
        'labor_hr' => 'Weekly Labor % (HR)',
        'overtime_hr' => 'Weekly OT (HR)',
    ],

    /*
     | Where Labor % and Overtime hours come from.
     |   reports : the existing store score (default until week 46 is compared).
     |   hr      : the HR project's weekly numbers, pulled by incentives:pull-labor
     |             into the two keys above; the points then use the same
     |             formulas as the store score (ReportsController::laborScore /
     |             overtimeHoursScoreNew) on the full week.
     */
    'labor_source' => env('INCENTIVES_LABOR_SOURCE', 'reports'),

    /* HR project endpoint GET {base_url}/api/v1/labor/weekly?week_start= (secret header). */
    'hr' => [
        'base_url' => rtrim((string) env('HR_LABOR_BASE_URL', ''), '/'),
        'secret' => env('HR_LABOR_SECRET', ''),
        'secret_header' => env('HR_LABOR_SECRET_HEADER', 'X-Secret-Key'),
        'timeout' => (int) env('HR_LABOR_TIMEOUT', 20),
    ],

    /*
     | Who gets the specialist's notifications (new dispute, targets missing).
     | pizzasys has no specialist role yet, so: user ids, comma list.
     */
    'specialist_user_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('INCENTIVES_SPECIALIST_USER_IDS', ''))))),

    /* Role (user_store_roles.role_name) told when their store's targets are saved. */
    'store_manager_role' => env('INCENTIVES_STORE_MANAGER_ROLE', 'store_manager'),

    /* Goal metrics (goal_metrics.name) every store needs each week; remind-targets checks these. */
    'required_goal_metrics' => ['Labor Floor %', 'Labor Ceil %', 'Overtime Hours', 'Portal %', 'HNR+ %', 'Orders vs Sales %'],

    /* score >= threshold => label (descending). Same bands as the store score. */
    'labels' => [
        80 => 'Fantastic +',
        70 => 'Fantastic',
        60 => 'Good',
        50 => 'Fair',
        0 => 'Poor',
    ],

    /* Dispute categories and the highest approval % each allows. */
    'dispute_categories' => [
        'upper_mgmt' => ['label' => 'Upper MGMT Approval', 'cap' => 100],
        'unexpected_non_pne' => ['label' => 'Unexpected Issues (Non-PNE)', 'cap' => 100],
        'sales_increase' => ['label' => 'Unexpected Sales Increase', 'cap' => 100],
        'blueline_shortage' => ['label' => 'Blueline Shortage', 'cap' => 70],
        'pne_maintenance' => ['label' => 'PNE Related / Maintenance', 'cap' => 50],
    ],

    'positions' => ['Store Manager', 'Doubler', 'Senior'],

    /* Monthly KPI. */
    'kpi' => [
        'absence_percent' => 15,      // − per day absent, of own average
        'coverage_percent' => 15,     // + per coverage, of the absent person's average
        'store_of_month_bonus' => [   // + points to the final %
            'Store Manager' => 50,
            'Doubler' => 25,
        ],
        'lc_audit' => [
            'amount_by_shift' => [3 => 30, 2 => 20],  // $
            'pass_at' => 80,                           // >= => +amount
        ],
    ],
];
