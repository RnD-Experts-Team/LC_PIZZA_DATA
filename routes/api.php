<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\API\{
    ExportingController,
    ReportsController,
    EmployeeReportController,
    ManualCsvImportController,
    TagController,
    GoalMetricController,
    GoalController,
    GoToCallController,
    InventoryController,
    CleaningReviewController,
    PricingKpiController,
    LcArchiveExportController,
    HnrPlusController,
    DoughSauceController,
    ReportBuilderController,
    ReportDatasetController,
    ReportRunController,
    ReportScheduleController,
    ReportTemplateController,
    Incentives,
};
use App\Http\Controllers\API\PerfectDay\{
    ApprovalController,
    BusyDayController,
    CashSettingsController,
    EmployeeRatingsController,
    HandoverController,
    OversightController,
    StoreTaskController,
    SupplierScheduleController,
    TaskHelpController,
    TaskTemplateController,
    TaskTriggerController,
};
use App\Reports\ReportDatasets;


/**
 * API Routes for Pizza Data System
 * 
 * All routes return JSON
 * Authenticated via API middleware
 *
 * Rate limits (AppServiceProvider): `throttle:api` sits next to every
 * auth.token.store and runs ahead of the pizzasys call. Reports, exports and
 * uploads add their own tier on top. The progress polls REPLACE it with
 * `api-poll`, whose per-token limit is above the general read limit and
 * would otherwise never be reached. auth.secret.key routes are counted per
 * secret + IP, as exports.
 */


// ════════════════════════════════════════════════════════════════════════════════════════════
// EXPORT ROUTES
// ════════════════════════════════════════════════════════════════════════════════════════════

Route::prefix('export')->group(function () {
    Route::get('csv', [ExportingController::class, 'exportCSV'])->name('export.csv')->middleware(['throttle:api', 'throttle:api-export', 'auth.token.store']);
    Route::get('json', [ExportingController::class, 'exportJson'])->name('export.json')->middleware(['throttle:api', 'throttle:api-export', 'auth.token.store']);
    Route::get('csv/excel-reports', [ExportingController::class, 'exportCSV'])->name('export.csv.excel-reports')->middleware(['throttle:service-secret', 'throttle:api-export', 'auth.secret.key']);
});

Route::get('/reports/dashboard/{store}/{date}', [ReportsController::class, 'dashboard'])->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);
// Business Reports: Dashboard V1 for many stores over any range. Body {start_date, end_date, stores: [..] | "all"};
// pizzasys reads the stores from the body. One literal route (and one auth rule) per section.
Route::middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store'])->prefix('reports/business')->group(function () {
    Route::post('sales', [ReportsController::class, 'businessSales']);
    Route::post('operations', [ReportsController::class, 'businessOperations']);
    Route::post('menu', [ReportsController::class, 'businessMenu']);
    Route::post('orders', [ReportsController::class, 'businessOrders']);
    Route::post('quality', [ReportsController::class, 'businessQuality']);
    Route::post('debriefs', [ReportsController::class, 'businessDebriefs']);
    Route::post('money-owed', [ReportsController::class, 'businessMoneyOwed']);
    Route::post('store-score', [ReportsController::class, 'businessStoreScore']);
    Route::post('sales-history', [ReportsController::class, 'businessSalesHistory']);
});
Route::get('/reports/dspr/{store}/{date}', [ReportsController::class, 'dsprLite'])->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);
// Unified calendar feed. Stores are in the query (stores=a,b): the pizzasys rule
// must read store_id_sources.query ["stores"] with policy "all".
Route::get('/calendar/feed', \App\Http\Controllers\API\CalendarFeedController::class)->middleware(['throttle:api', 'auth.token.store']);
Route::get('/reports/customer-count-and-sales/{store}/{date}', [ReportsController::class, 'customerCountAndSales'])->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);
Route::get('/reports/portal-weekly/{store}/{date}', [ReportsController::class, 'portalWeekly'])->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);
Route::get('/reports/channel-sales/{store}/{date}', [ReportsController::class, 'channelSales'])->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);
Route::get('/reports/phone-and-adjusted-sales/{store}/{date}', [ReportsController::class, 'phoneAndAdjustedSales'])->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);
Route::get('/reports/cash-control/{store}/{date}', [ReportsController::class, 'cashControl'])->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);
Route::get('/reports/lto/{store}/{date}', [ReportsController::class, 'ltoReport'])->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);
Route::get('/reports/promo/{store}/{date}', [ReportsController::class, 'promoReport'])->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);
Route::get('/reports/non-negotiable-reports/{store}/{date}', [ReportsController::class, 'nonNegotiableReports'])->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);
Route::get('/reports/go-to/{store}/{date}', [ReportsController::class, 'goToReport'])->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);
Route::get('/reports/cleaning-review/{store}/{date}', [ReportsController::class, 'cleaningReviewReport'])->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);
Route::get('/reports/portioning/{store}/{date}', [ReportsController::class, 'portioningReport'])->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);
Route::get('/reports/customer-service/{store}/{date}', [ReportsController::class, 'customerServiceReport'])->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);
// Promo report of every store at once: ?date=[&stores=a,b], none sent means every store with sales that week.
Route::get('/reports/promo', [ReportsController::class, 'promoReportAllStores'])->middleware(['throttle:service-secret', 'throttle:api-export', 'auth.secret.key']);
// Channel sales / phone and adjusted sales reports of every store at once: ?date=[&stores=a,b].
Route::get('/reports/channel-sales', [ReportsController::class, 'channelSalesAllStores'])->middleware(['throttle:service-secret', 'throttle:api-export', 'auth.secret.key']);
Route::get('/reports/phone-and-adjusted-sales', [ReportsController::class, 'phoneAndAdjustedSalesAllStores'])->middleware(['throttle:service-secret', 'throttle:api-export', 'auth.secret.key']);
// Stores come from ?stores=a,b (or the body); none sent means every store.
Route::get('/reports/upselling', [ReportsController::class, 'upsellingReport'])->middleware(['throttle:service-secret', 'throttle:api-export', 'auth.secret.key']);
// Port of LC_Pizza's /reports/store: ?from=&to=[&franchise_store=][&without_bundle=1], no store = all stores.
Route::get('/reports/store', [ReportsController::class, 'storeReport'])->middleware(['throttle:service-secret', 'throttle:api-export', 'auth.secret.key']);
// LC_Pizza's third_party_marketplace_orders export rebuilt from detail orders: ?start_date=&end_date=[&stores=a,b], no stores = all stores.
Route::get('/reports/third-party-marketplace', [ReportsController::class, 'thirdPartyMarketplaceReport'])->middleware(['throttle:service-secret', 'throttle:api-export', 'auth.secret.key']);
// Port of LC_Pizza's /reports/sold-with-weekly-by-store: ?from=[&to=][&bucket=][&without_bundle=1], all stores, Tuesday weeks.
Route::get('/reports/sold-with-weekly-by-store', [ReportsController::class, 'soldWithWeeklyByStore'])->middleware(['throttle:service-secret', 'throttle:api-export', 'auth.secret.key']);

// Employee report: store-wide roster + debrief activity (counts per debrief
// type) for the business week containing {date}, plus trailing-week trend.
// Override the trend window with ?trend_weeks= (default 6, max 12).
Route::get('/reports/employees/{store}/{date}', [EmployeeReportController::class, 'show'])->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);
Route::get('/reports/scheduling-insights/{store}', [ReportsController::class, 'schedulingInsights'])->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);

Route::get('/reports/pricing-kpi', [PricingKpiController::class, 'export'])->middleware(['throttle:service-secret', 'throttle:api-export', 'auth.secret.key']);
Route::get('/reports/lc-archive-zip/{date}', [LcArchiveExportController::class, 'download'])->middleware(['throttle:api', 'throttle:api-export', 'auth.token.store']);

Route::prefix('engine')->middleware(['throttle:api', 'auth.token.store'])->group(function () {

    // Perfect Day (docs/PERFECT-DAY.md §4). Store side: tasks/range and tasks/report
    // come before tasks/{instance}.
    Route::get('stores/{store_id}/tasks', [StoreTaskController::class, 'index']);
    Route::get('stores/{store_id}/tasks/range', [StoreTaskController::class, 'range']);
    Route::post('stores/{store_id}/tasks/report', [StoreTaskController::class, 'report']);
    Route::get('stores/{store_id}/tasks/{instance}', [StoreTaskController::class, 'show'])->whereNumber('instance');
    Route::get('stores/{store_id}/tasks/{instance}/steps/{step}/history', [StoreTaskController::class, 'history'])->whereNumber(['instance', 'step']);
    Route::post('stores/{store_id}/tasks/{instance}/approve', [ApprovalController::class, 'approve'])->whereNumber('instance');
    Route::post('stores/{store_id}/tasks/{instance}/reject', [ApprovalController::class, 'reject'])->whereNumber('instance');
    Route::post('stores/{store_id}/tasks/{instance}/steps/{step}', [StoreTaskController::class, 'saveStep'])->whereNumber(['instance', 'step']);
    Route::post('stores/{store_id}/tasks/{instance}/complete', [StoreTaskController::class, 'complete'])->whereNumber('instance');
    Route::post('stores/{store_id}/tasks/{instance}/skip', [StoreTaskController::class, 'skip'])->whereNumber('instance');
    Route::post('stores/{store_id}/tasks/{instance}/reopen', [StoreTaskController::class, 'reopen'])->whereNumber('instance');
    Route::post('stores/{store_id}/tasks/{instance}/cancel', [StoreTaskController::class, 'cancel'])->whereNumber('instance');
    Route::post('stores/{store_id}/tasks/{instance}/snooze', [StoreTaskController::class, 'snooze'])->whereNumber('instance');
    // Leave a task: a manager leaves one for the next person, the whole store or one manager.
    Route::get('stores/{store_id}/handovers', [HandoverController::class, 'index']);
    Route::post('stores/{store_id}/handovers', [HandoverController::class, 'store'])->middleware('throttle:api-upload');
    Route::patch('stores/{store_id}/handovers/{instance}', [HandoverController::class, 'update'])->whereNumber('instance');
    Route::delete('stores/{store_id}/handovers/{instance}', [HandoverController::class, 'destroy'])->whereNumber('instance');
    // An employee's shift ratings and employee notes, for their profile.
    Route::get('stores/{store_id}/employees/{employee}/ratings', [EmployeeRatingsController::class, 'index'])->whereNumber('employee');
    Route::get('stores/{store_id}/cash-settings', [CashSettingsController::class, 'show']);
    Route::get('stores/{store_id}/supplier-schedules', [SupplierScheduleController::class, 'show']);

    // Reports waiting for an OK across stores, and Task review (counts, then the tasks behind them).
    Route::get('approvals', [ApprovalController::class, 'index']);
    Route::get('oversight', [OversightController::class, 'counts']);
    Route::get('oversight/tasks', [OversightController::class, 'tasks']);
    Route::get('oversight/all', [OversightController::class, 'countsAll']);
    Route::get('oversight/all/tasks', [OversightController::class, 'tasksAll']);

    // Perfect Day, head side.
    Route::get('task-templates', [TaskTemplateController::class, 'index']);
    Route::post('task-templates', [TaskTemplateController::class, 'store']);
    Route::get('task-templates/{id}', [TaskTemplateController::class, 'show'])->whereNumber('id');
    Route::put('task-templates/{id}', [TaskTemplateController::class, 'update'])->whereNumber('id');
    Route::delete('task-templates/{id}', [TaskTemplateController::class, 'destroy'])->whereNumber('id');
    Route::patch('task-templates/{id}/restore', [TaskTemplateController::class, 'restore'])->whereNumber('id');
    Route::post('task-templates/{id}/help', [TaskHelpController::class, 'store'])->whereNumber('id')->middleware('throttle:api-upload');
    Route::delete('task-help/{id}', [TaskHelpController::class, 'destroy'])->whereNumber('id');
    Route::get('task-templates/{id}/triggers', [TaskTriggerController::class, 'index'])->whereNumber('id');
    Route::put('task-templates/{id}/triggers', [TaskTriggerController::class, 'replace'])->whereNumber('id');
    Route::post('task-templates/{id}/triggers/preview', [TaskTriggerController::class, 'preview'])->whereNumber('id');
    Route::get('trigger-metrics', [TaskTriggerController::class, 'metrics']);
    Route::get('busy-days', [BusyDayController::class, 'index']);
    Route::post('busy-days', [BusyDayController::class, 'store']);
    Route::delete('busy-days/{id}', [BusyDayController::class, 'destroy'])->whereNumber('id');
    Route::get('cash-settings', [CashSettingsController::class, 'index']);
    Route::put('cash-settings/{store_id}', [CashSettingsController::class, 'update']);
    Route::get('supplier-schedules', [SupplierScheduleController::class, 'index']);
    Route::put('supplier-schedules/{store_id}', [SupplierScheduleController::class, 'update']);
});


Route::prefix('manual-import')
    ->middleware(['throttle:api', 'auth.token.store'])
    ->group(function () {

        // UI page (NO secret key middleware, accessible for API requests)
        Route::get('/', [ManualCsvImportController::class, 'index']);
        Route::post('/inspect-zip', [ManualCsvImportController::class, 'inspectZip'])->middleware('throttle:api-upload');

        Route::post('/upload', [ManualCsvImportController::class, 'upload'])->middleware('throttle:api-upload');

        Route::get('/progress/{uploadId}', [ManualCsvImportController::class, 'progress'])->withoutMiddleware('throttle:api')->middleware('throttle:api-poll');

        Route::post('/reaggregate', [ManualCsvImportController::class, 'reaggregate']);

        Route::get('/aggregation-progress/{aggregationId}', [ManualCsvImportController::class, 'aggregationProgress'])->withoutMiddleware('throttle:api')->middleware('throttle:api-poll');
    });


Route::prefix('tags')->middleware(['throttle:api', 'auth.token.store'])->group(function () {
    Route::get('/', [TagController::class, 'index']);
    Route::post('/', [TagController::class, 'store']);
    Route::delete('/bulk', [TagController::class, 'bulkDelete']);
    Route::delete('/{tag}', [TagController::class, 'destroy']);
});


// ════════════════════════════════════════════════════════════════════════════════════════════
// GOALS ROUTES
// ════════════════════════════════════════════════════════════════════════════════════════════

Route::prefix('goal-metrics')->middleware(['throttle:api', 'auth.token.store'])->group(function () {
    Route::get('/', [GoalMetricController::class, 'index']);
    Route::post('/', [GoalMetricController::class, 'store']);
    Route::delete('/{goalMetric}', [GoalMetricController::class, 'destroy']);
});

Route::prefix('stores/{store_id}/goals')->middleware(['throttle:api', 'auth.token.store'])->group(function () {
    Route::get('/', [GoalController::class, 'index']);
    Route::post('/', [GoalController::class, 'store']);
    Route::put('/{goal}', [GoalController::class, 'update']);
    Route::delete('/{goal}', [GoalController::class, 'destroy']);
});

// ════════════════════════════════════════════════════════════════════════════════════════════
// STORE-MANAGER INCENTIVES (BACKEND_DESIGN.md). One route per action: pizzasys decides by
// method + path, so each permission gets its own path. Weeks are their Tuesday (Y-m-d),
// months are Y-m.
// ════════════════════════════════════════════════════════════════════════════════════════════

Route::prefix('goals')->middleware(['throttle:api', 'auth.token.store'])->name('goals.')->group(function () {
    Route::get('week', [Incentives\GoalWeekController::class, 'show'])->name('week.show');
    Route::put('week', [Incentives\GoalWeekController::class, 'update'])->name('week.update');
    Route::post('copy', [Incentives\GoalWeekController::class, 'copy'])->name('copy');
    Route::get('changes', [Incentives\GoalWeekController::class, 'changes'])->name('changes');
    Route::get('template.csv', [Incentives\GoalWeekController::class, 'template'])->name('template');
    Route::post('import', [Incentives\GoalWeekController::class, 'import'])->name('import');
});

Route::get('stores/{store_id}/incentives/weeks/{week}', [Incentives\WeekController::class, 'storeCard'])
    ->middleware(['throttle:api', 'auth.token.store'])->name('incentives.store-card');

Route::prefix('incentives')->middleware(['throttle:api', 'auth.token.store'])->name('incentives.')->group(function () {
    Route::get('config', [Incentives\WeekController::class, 'config'])->name('config');

    // Weekly scorecard
    Route::get('weeks/{week}/preview', [Incentives\WeekController::class, 'preview'])->name('weeks.preview');
    Route::put('weeks/{week}/manual', [Incentives\WeekController::class, 'manual'])->name('weeks.manual');
    Route::post('weeks/{week}/overrides', [Incentives\WeekController::class, 'override'])->name('weeks.overrides.store');
    Route::get('weeks/{week}/overrides', [Incentives\WeekController::class, 'overrides'])->name('weeks.overrides.index');
    Route::post('weeks/{week}/publish', [Incentives\WeekController::class, 'publish'])->name('weeks.publish');
    Route::post('weeks/{week}/labor/refresh', [Incentives\WeekController::class, 'laborRefresh'])->name('weeks.labor.refresh');
    Route::get('weeks/{week}', [Incentives\WeekController::class, 'show'])->name('weeks.show');

    // Disputes (submitted in the Toolbox)
    Route::get('disputes', [Incentives\DisputeController::class, 'index'])->name('disputes.index');
    Route::post('disputes/{dispute}/recommend', [Incentives\DisputeController::class, 'recommend'])->name('disputes.recommend');
    Route::post('dispute-items/{item}/decide', [Incentives\DisputeController::class, 'decide'])->name('dispute-items.decide');

    // People and "who worked where"
    Route::get('people', [Incentives\PeopleController::class, 'people'])->name('people.index');
    Route::put('people/{userId}', [Incentives\PeopleController::class, 'updatePerson'])->whereNumber('userId')->name('people.update');
    Route::get('assignments', [Incentives\PeopleController::class, 'assignments'])->name('assignments.index');
    Route::get('assignments/template.csv', [Incentives\PeopleController::class, 'template'])->name('assignments.template');
    Route::post('assignments/import', [Incentives\PeopleController::class, 'import'])->name('assignments.import');
    Route::get('pending-people', [Incentives\PeopleController::class, 'pending'])->name('pending-people.index');
    Route::post('pending-people/{pendingPerson}/link', [Incentives\PeopleController::class, 'linkPending'])->name('pending-people.link');
    Route::delete('pending-people/{pendingPerson}', [Incentives\PeopleController::class, 'removePending'])->name('pending-people.destroy');
    Route::put('assignments/{assignment}', [Incentives\PeopleController::class, 'updateAssignment'])->name('assignments.update');
    Route::get('coverages', [Incentives\PeopleController::class, 'coverages'])->name('coverages.index');

    // Month and KPI
    Route::get('months/{month}/setup', [Incentives\MonthController::class, 'setup'])->name('months.setup');
    Route::put('months/{month}/weeks', [Incentives\MonthController::class, 'weeks'])->name('months.weeks');
    Route::put('months/{month}/lc-audit', [Incentives\MonthController::class, 'lcAudit'])->name('months.lc-audit');
    Route::put('months/{month}/store-of-month', [Incentives\MonthController::class, 'storeOfMonth'])->name('months.store-of-month');
    Route::put('months/{month}/store-of-month/people', [Incentives\MonthController::class, 'storeOfMonthPeople'])->name('months.store-of-month.people');
    Route::post('months/{month}/lock', [Incentives\MonthController::class, 'lock'])->name('months.lock');
    Route::get('months/{month}/kpi/preview', [Incentives\MonthController::class, 'kpiPreview'])->name('months.kpi.preview');
    Route::post('months/{month}/finalize', [Incentives\MonthController::class, 'finalize'])->name('months.finalize');
    Route::get('months/{month}/kpi', [Incentives\MonthController::class, 'results'])->name('months.kpi');
    Route::get('kpi/people/{userId}', [Incentives\MonthController::class, 'person'])->whereNumber('userId')->name('kpi.person');
    Route::get('my-kpi', [Incentives\MonthController::class, 'mine'])->name('kpi.mine');
    Route::get('months/{month}/export.csv', [Incentives\MonthController::class, 'export'])->name('months.export');
    Route::post('kpi/{result}/corrections', [Incentives\MonthController::class, 'requestCorrection'])->name('kpi.corrections.store');
    if (config('incentives.dev_tools') && !app()->environment('production')) {
        Route::post('dev/event', [Incentives\DevEventController::class, '__invoke'])->name('dev.event');
    }
    Route::post('kpi-corrections/{correction}/approve', [Incentives\MonthController::class, 'approveCorrection'])->name('kpi.corrections.approve');
});


// ════════════════════════════════════════════════════════════════════════════════════════════
// GO TO CALL ROUTES
// ════════════════════════════════════════════════════════════════════════════════════════════

Route::post('/go-to-calls/upload-csv', [GoToCallController::class, 'uploadCsv'])->middleware(['throttle:api', 'throttle:api-upload', 'auth.token.store']);
Route::get('/reports/transfer-in-out/{store}/{date}', [ReportsController::class, 'transferInOutReport'])->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);
Route::get('/reports/orders-vs-sales/{store}/{date}', [ReportsController::class, 'ordersVsSalesReport'])->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);
Route::get('/reports/hnr-plus/{store}/{date}', [ReportsController::class, 'hnrPlusReport'])->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);


// ════════════════════════════════════════════════════════════════════════════════════════════
// INVENTORY ROUTES
// ════════════════════════════════════════════════════════════════════════════════════════════

Route::post('/transfer-in-out/upload-csv', [InventoryController::class, 'uploadTransferInOutCsv'])->middleware(['throttle:api', 'throttle:api-upload', 'auth.token.store']);
Route::post('/inventory-orders/upload-csv', [InventoryController::class, 'uploadInventoryOrderCsv'])->middleware(['throttle:api', 'throttle:api-upload', 'auth.token.store']);


// ════════════════════════════════════════════════════════════════════════════════════════════
// HNR+ ROUTES
// ════════════════════════════════════════════════════════════════════════════════════════════

Route::post('/hnr-plus/upload-csv', [HnrPlusController::class, 'uploadCsv'])->middleware(['throttle:api', 'throttle:api-upload', 'auth.token.store']);


// ════════════════════════════════════════════════════════════════════════════════════════════
// CLEANING REVIEW ROUTES
// ════════════════════════════════════════════════════════════════════════════════════════════

Route::post('/cleaning-review/upload-csv', [CleaningReviewController::class, 'uploadCsv'])->middleware(['throttle:api', 'throttle:api-upload', 'auth.token.store']);
Route::post('/customer-service/upload-csv', [CleaningReviewController::class, 'uploadCustomerServiceCsv'])->middleware(['throttle:api', 'throttle:api-upload', 'auth.token.store']);


// ════════════════════════════════════════════════════════════════════════════════════════════
// DOUGH & SAUCE ROUTES
// ════════════════════════════════════════════════════════════════════════════════════════════
// Consumed by the Dough & Sauce module in AuditApp, whose browser calls these
// directly. Read-only against daily_item_summary plus three small reference
// tables of our own (dough_sauce_ingredients / _menu_items / _recipes); nothing
// in the aggregation pipeline is written or altered.

// Ingredient units the four previous same-weekdays needed, averaged and divided —
// plus the items that sold with no recipe, which the workbook this replaces
// counted as zero without telling anyone.
//
// Store-scoped, so the path opens with stores/{store_id} and the module name comes
// after it — never in front. That is the shape pizzasys' auth_rules are written
// against (store_id_sources.path): the store is always in the same place, so the
// rule for this route is the ordinary one rather than a special case.
Route::prefix('stores/{store_id}/dough-sauce')->middleware(['throttle:api', 'auth.token.store'])->group(function () {

    Route::get('daily-plan', [DoughSauceController::class, 'dailyPlan'])->name('dough-sauce.store.daily-plan');
});

// Recipe maintenance. The screen is in AuditApp — when the specialist sees an
// item with no recipe there, these are what the fix button calls. No store_id:
// a recipe is the same for all 44 stores, so there is no store segment to lead
// with and the module name starts the path.
Route::prefix('dough-sauce')->middleware(['throttle:api', 'auth.token.store'])->group(function () {

    Route::get('ingredients', [DoughSauceController::class, 'ingredients'])->name('dough-sauce.ingredients');
    Route::get('recipes', [DoughSauceController::class, 'recipes'])->name('dough-sauce.recipes.index');
    Route::post('recipes', [DoughSauceController::class, 'storeRecipe'])->name('dough-sauce.recipes.store');
    // Dates the change, never overwrites — so a past week still computes the way
    // it was planned.
    Route::put('recipes/{recipe}', [DoughSauceController::class, 'updateRecipe'])->name('dough-sauce.recipes.update');
    Route::delete('recipes/{recipe}', [DoughSauceController::class, 'destroyRecipe'])->name('dough-sauce.recipes.destroy');

    // daily-plan for many stores x many dates in one call:
    //   ?store_ids=03795-00044,03795-00042&dates=2026-10-13,2026-10-14
    // The weekly report's unplanned-day check uses this — one request instead of
    // one per store per day. Not under stores/{store_id} because it spans many;
    // pizzasys authorizes each store in `store_ids` (scoped, policy all).
    Route::get('daily-plans', [DoughSauceController::class, 'dailyPlans'])->name('dough-sauce.daily-plans');
});


// ════════════════════════════════════════════════════════════════════════════════════════════
// REPORT BUILDER ROUTES
// ════════════════════════════════════════════════════════════════════════════════════════════

// The report dataset contract, the same in every service: the catalog, and one
// literal query route per dataset (never a {key} parameter), so each dataset
// has its own pizzasys auth rule. The body's `stores` are store codes.
Route::get('/report-datasets', [ReportDatasetController::class, 'catalog'])->middleware(['throttle:api', 'auth.token.store']);
foreach (ReportDatasets::DATASETS as $dataset) {
    Route::post('/report-datasets/'.$dataset::KEY.'/query', [ReportDatasetController::class, 'query'])->defaults('dataset', $dataset::KEY)->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);
}

// The engine: every service's catalog merged, and a live preview of a definition.
// Its dataset queries go back through the contract routes above with the caller's token.
Route::get('/report-builder/catalog', [ReportBuilderController::class, 'catalog'])->middleware(['throttle:api', 'auth.token.store']);
Route::post('/report-builder/preview', [ReportBuilderController::class, 'preview'])->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);

// Saved templates (index = the caller's own and every org-wide one; only the owner
// updates or deletes), runs of them in the background, and a run's rows and files.
// A run is readable by its requester and by the recipients of its schedule.
Route::get('/report-builder/templates', [ReportTemplateController::class, 'index'])->middleware(['throttle:api', 'auth.token.store']);
Route::post('/report-builder/templates', [ReportTemplateController::class, 'store'])->middleware(['throttle:api', 'auth.token.store']);
Route::get('/report-builder/templates/{template}', [ReportTemplateController::class, 'show'])->whereNumber('template')->middleware(['throttle:api', 'auth.token.store']);
Route::put('/report-builder/templates/{template}', [ReportTemplateController::class, 'update'])->whereNumber('template')->middleware(['throttle:api', 'auth.token.store']);
Route::delete('/report-builder/templates/{template}', [ReportTemplateController::class, 'destroy'])->whereNumber('template')->middleware(['throttle:api', 'auth.token.store']);
Route::post('/report-builder/run', [ReportBuilderController::class, 'run'])->middleware(['throttle:api', 'throttle:api-export', 'auth.token.store']);
Route::get('/report-builder/runs', [ReportRunController::class, 'index'])->middleware(['throttle:api', 'auth.token.store']);
Route::get('/report-builder/runs/{run}', [ReportRunController::class, 'show'])->middleware(['throttle:api', 'auth.token.store']);
Route::get('/report-builder/runs/{run}/rows', [ReportRunController::class, 'rows'])->middleware(['throttle:api', 'auth.token.store']);
Route::get('/report-builder/runs/{run}/download', [ReportRunController::class, 'download'])->middleware(['throttle:api', 'auth.token.store']);

// Schedules: the caller's own (only the owner sees, changes or deletes one). Each
// holds a pizzasys token minted with the caller's bearer on save, revoked on delete.
Route::get('/report-builder/schedules', [ReportScheduleController::class, 'index'])->middleware(['throttle:api', 'auth.token.store']);
Route::post('/report-builder/schedules', [ReportScheduleController::class, 'store'])->middleware(['throttle:api', 'auth.token.store']);
Route::get('/report-builder/schedules/{schedule}', [ReportScheduleController::class, 'show'])->whereNumber('schedule')->middleware(['throttle:api', 'auth.token.store']);
Route::put('/report-builder/schedules/{schedule}', [ReportScheduleController::class, 'update'])->whereNumber('schedule')->middleware(['throttle:api', 'auth.token.store']);
Route::delete('/report-builder/schedules/{schedule}', [ReportScheduleController::class, 'destroy'])->whereNumber('schedule')->middleware(['throttle:api', 'auth.token.store']);

// A run's file for a server-to-server fetch (Notifications attaching it to an email):
// a temporary signed URL (24 h) is the only credential. The signature covers the path
// only (URL::temporarySignedRoute(..., absolute: false)), so it still validates behind
// a proxy that changes the host or scheme.
Route::get('/report-builder/files/{run}', [ReportRunController::class, 'file'])->middleware('signed:relative')->name('report-builder.files');
