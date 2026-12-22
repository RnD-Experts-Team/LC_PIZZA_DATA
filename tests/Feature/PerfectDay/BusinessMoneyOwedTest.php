<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\TaskApproval;
use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskReportType;
use App\Models\PerfectDay\TaskStepResult;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PerfectDayCatalogSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/** POST /reports/business/money-owed: the Business Reports "Money owed" card. */
class BusinessMoneyOwedTest extends ApiTestCase
{
    private TaskTemplate $owedTemplate;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Store::create(['id' => 2, 'store_number' => self::OTHER_STORE, 'name' => 'Uptown', 'timezone' => 'America/Chicago', 'is_active' => true]);
        Store::create(['id' => 3, 'store_number' => '03795-00500', 'name' => 'Quiet', 'timezone' => 'America/Chicago', 'is_active' => true]);

        $this->seed(PerfectDayCatalogSeeder::class);
        $this->owedTemplate = TaskTemplate::where('slug', 'report-money-owed')->firstOrFail();
    }

    /** A money owed report with its current answers. */
    private function owed(string $store, string $date, array $answers = [], array $over = []): TaskInstance
    {
        static $n = 0;
        $n++;
        $answers += ['employee' => ['value_text' => 'Pat Lee'], 'amount' => ['value_number' => 12.5], 'why' => ['value_text' => 'Missed tip'], 'happened_on' => ['value_date' => $date]];

        $instance = TaskInstance::unguarded(fn () => TaskInstance::query()->create($over + [
            'template_id' => $this->owedTemplate->id, 'store_id' => $store, 'business_date' => $date, 'source_type' => 'report_it',
            'occurrence_key' => "owed-{$n}", 'assignee_key' => 0, 'appears_at' => now(), 'due_at' => now(), 'status' => 'done',
            'subject_name' => 'Pat Lee', 'created_by_user_id' => 9,
        ]));

        foreach ($answers as $slug => $values) {
            TaskStepResult::query()->create($values + [
                'instance_id' => $instance->id, 'step_id' => $this->owedTemplate->steps()->where('slug', $slug)->value('id'),
                'user_id' => 9, 'is_mistaken' => false,
            ]);
        }

        return $instance;
    }

    private function read(array $stores, string $start = '2026-11-01', string $end = '2026-12-03'): TestResponse
    {
        return $this->postJson('/api/reports/business/money-owed', ['start_date' => $start, 'end_date' => $end, 'stores' => $stores], $this->headers());
    }

    public function test_it_returns_each_asked_store_with_its_reports_newest_first_in_the_old_cards_shape(): void
    {
        $upper = TaskReportType::query()->where('template_id', $this->owedTemplate->id)->where('label', 'Missed tip')->firstOrFail();
        $this->giveRole('Upper MGMT');
        $boss = $this->otherUser();

        // Made after $new in the table, but created earlier: created_at orders, not the id.
        $new = $this->owed(self::STORE, '2026-11-20', [
            'employee' => ['employee_id' => 77],
            'amount' => ['value_number' => '23.4900'],
            'why' => ['value_text' => 'Paid for gas'],
        ], [
            'created_at' => '2026-11-20 12:00:00', 'report_type_id' => $upper->id, 'status' => 'rejected', 'note' => 'Kept the receipt',
            'subject_name' => 'Kim Ray', 'subject_employee_id' => 77,
        ]);
        $this->approval($new, 'Upper MGMT', [
            'status' => 'rejected', 'requested_at' => '2026-11-20 12:00:00',
            'decided_by_user_id' => $boss->id, 'decided_at' => '2026-11-21 08:00:00', 'reason' => 'Not company policy',
        ]);
        $old = $this->owed(self::STORE, '2026-11-10', [], ['created_at' => '2026-11-10 12:00:00']);
        $imported = $this->owed(self::OTHER_STORE, '2026-11-15', ['happened_on' => ['value_date' => null]], [
            'created_at' => '2026-11-16 09:00:00', 'source_ref' => 'F123', 'created_by_user_id' => null, 'status' => 'waiting_approval',
        ]);

        $response = $this->read([self::STORE, self::OTHER_STORE, '03795-00500'])->assertOk();
        $response->assertJsonPath('meta.stores', ['03795-00012', '03795-00099', '03795-00500']);

        $stores = $response->json('stores');
        $this->assertSame([self::STORE, self::OTHER_STORE, '03795-00500'], array_column($stores, 'store_number'));
        $this->assertSame(['Downtown', 'Uptown', 'Quiet'], array_column($stores, 'store_name'));
        $this->assertSame([], $stores[2]['money_owed']);

        // Newest first.
        $this->assertSame([$new->id, $old->id], array_column($stores[0]['money_owed'], 'id'));

        $this->assertSame([
            'id' => $new->id,
            'form_id' => null,
            'store_number' => self::STORE,
            'expense_date' => '2026-11-20',
            'expense_description' => 'Paid for gas',
            'expenses_amount' => 23.49,
            'employee_full_name' => 'Kim Ray',
            'employee_id' => 77,
            'type' => 'Missed tip',
            'status' => 'rejected',
            'approval' => [
                'status' => 'rejected',
                'roles' => ['Upper MGMT'],
                'decided_by' => 'Sam Rowe',
                'decided_at' => '2026-11-21T08:00:00+00:00',
                'reason' => 'Not company policy',
            ],
            'reported_by' => 'Dana Whitfield',
            'note' => 'Kept the receipt',
            'created_at' => '2026-11-20T12:00:00+00:00',
        ], $stores[0]['money_owed'][0]);

        // No type, no approval, a typed name: nulls, not missing keys.
        $plain = $stores[0]['money_owed'][1];
        $this->assertNull($plain['type']);
        $this->assertNull($plain['approval']);
        $this->assertNull($plain['employee_id']);
        $this->assertSame('Pat Lee', $plain['employee_full_name']);
        $this->assertSame(12.5, $plain['expenses_amount']);

        // An imported one: the old form id, no date answer, nobody reported it.
        $row = $stores[1]['money_owed'][0];
        $this->assertSame($imported->id, $row['id']);
        $this->assertSame('F123', $row['form_id']);
        $this->assertNull($row['expense_date']);
        $this->assertNull($row['reported_by']);
        $this->assertSame('waiting_approval', $row['status']);
    }

    public function test_only_asked_stores_dates_and_uncancelled_reports_are_returned(): void
    {
        $this->owed(self::STORE, '2026-11-10');
        $this->owed(self::STORE, '2026-12-02');
        $this->owed(self::STORE, '2026-10-31');
        $this->owed(self::STORE, '2026-12-04');
        $this->owed(self::STORE, '2026-11-12', [], ['status' => 'cancelled', 'cancelled_at' => now()]);
        $this->owed(self::OTHER_STORE, '2026-11-12');
        // Another template's report is not money owed.
        TaskInstance::query()->create([
            'template_id' => TaskTemplate::where('slug', 'report-item-turned-off')->value('id'), 'store_id' => self::STORE, 'business_date' => '2026-11-12',
            'source_type' => 'report_it', 'occurrence_key' => 'other', 'assignee_key' => 0, 'appears_at' => now(), 'due_at' => now(), 'status' => 'done',
        ]);

        $stores = $this->read([self::STORE])->assertOk()->json('stores');

        $this->assertCount(1, $stores);
        $this->assertSame(['2026-12-02', '2026-11-10'], array_map(fn ($r) => $r['expense_date'], $stores[0]['money_owed']));
    }

    public function test_the_current_answer_is_read_not_a_mistaken_one(): void
    {
        $instance = $this->owed(self::STORE, '2026-11-10');
        $amount = $instance->results()->where('step_id', $this->owedTemplate->steps()->where('slug', 'amount')->value('id'))->first();
        $amount->update(['is_mistaken' => true]);
        TaskStepResult::query()->create([
            'instance_id' => $instance->id, 'step_id' => $amount->step_id, 'user_id' => 9, 'value_number' => 40, 'is_mistaken' => false, 'corrected_from_id' => $amount->id,
        ]);

        $this->assertEquals(40, $this->read([self::STORE])->json('stores.0.money_owed.0.expenses_amount'));
    }

    public function test_the_number_of_queries_does_not_grow_with_the_reports(): void
    {
        $count = function (array $stores) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->read($stores)->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $withApproval = function (string $store, string $date) {
            $instance = $this->owed($store, $date, [], ['report_type_id' => TaskReportType::where('template_id', $this->owedTemplate->id)->value('id')]);
            $this->approval($instance, 'Upper MGMT', ['status' => 'approved', 'decided_by_user_id' => 9, 'decided_at' => now()]);
        };

        $withApproval(self::OTHER_STORE, '2026-11-10');
        $few = $count([self::OTHER_STORE]);

        foreach (range(1, 8) as $i) {
            $withApproval(self::STORE, '2026-11-1'.($i % 9));
        }

        $this->assertSame($few, $count([self::STORE]));
    }

    public function test_the_body_is_validated_and_a_token_is_needed(): void
    {
        $this->postJson('/api/reports/business/money-owed', ['start_date' => '2026-11-01'], $this->headers())->assertStatus(422);
        $this->postJson('/api/reports/business/money-owed', ['start_date' => '2026-11-01', 'end_date' => '2026-12-01', 'stores' => [self::STORE]])->assertStatus(401);
    }
}
