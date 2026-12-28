<?php

namespace Tests\Feature\PerfectDay;

use App\Console\Commands\ImportDataEntryKeys;
use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskStep;
use App\Models\PerfectDay\TaskStepChoice;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\PerfectDay\TaskTemplateRole;
use App\Models\PerfectDay\TaskTrigger;
use App\Models\PerfectDay\TaskTriggerWeekDay;
use App\Models\Store;
use Database\Seeders\PerfectDayCatalogSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\MigratesPerfectDay;

class CatalogSeederTest extends TestCase
{
    use MigratesPerfectDay;

    private const OPENING = ['opening-register-setup', 'opening-safe-verification', 'opening-deposit', 'opening-security-check'];

    private const CLOSING = ['closing-register', 'closing-safe', 'closing-security-check'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->migratePerfectDay();
    }

    private function addStores(string ...$numbers): void
    {
        foreach ($numbers as $i => $number) {
            Store::query()->create(['id' => $i + 1, 'store_number' => $number, 'name' => "Store {$i}", 'is_active' => true]);
        }
    }

    private function runSeeder(): void
    {
        $this->seed(PerfectDayCatalogSeeder::class);
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        return [
            'templates' => TaskTemplate::query()->count(),
            'roles' => TaskTemplateRole::query()->count(),
            'steps' => TaskStep::query()->count(),
            'choices' => TaskStepChoice::query()->count(),
            'triggers' => TaskTrigger::query()->count(),
            'week_days' => TaskTriggerWeekDay::query()->count(),
        ];
    }

    private function template(string $slug): TaskTemplate
    {
        return TaskTemplate::query()->where('slug', $slug)->firstOrFail();
    }

    private function step(string $template, string $slug): TaskStep
    {
        return TaskStep::query()->where('template_id', $this->template($template)->id)->where('slug', $slug)->firstOrFail();
    }

    public function test_the_seeder_runs_twice_with_the_same_counts(): void
    {
        $this->addStores('03795-00001', '03795-00002');

        $this->runSeeder();
        $first = $this->counts();

        $this->assertGreaterThan(20, $first['templates']);
        $this->assertGreaterThan(0, $first['steps']);
        $this->assertGreaterThan(0, $first['choices']);
        $this->assertGreaterThan(0, $first['triggers']);

        $this->runSeeder();

        $this->assertSame($first, $this->counts());
    }

    public function test_the_report_templates_get_an_icon_from_the_list_and_the_head_keeps_a_changed_one(): void
    {
        $this->addStores('03795-00001');
        $this->runSeeder();

        $expected = [
            'report-cash-pull-drop' => 'arrow-down-up',
            'report-money-owed' => 'hand-coins',
            'report-item-turned-off' => 'package-x',
            'report-employee-transfer' => 'arrow-right-left',
            'report-employee-note' => 'user-round-pen',
            'report-sick-hours' => 'heart-pulse',
        ];

        foreach ($expected as $slug => $icon) {
            $this->assertSame($icon, $this->template($slug)->icon);
            $this->assertContains($icon, TaskTemplate::ICONS);
        }

        $this->template('report-money-owed')->update(['icon' => 'wallet']);
        $this->template('report-sick-hours')->update(['icon' => null]);
        $this->runSeeder();

        // Create-only: the head's pick stays, and so does an icon the head cleared.
        $this->assertSame('wallet', $this->template('report-money-owed')->icon);
        $this->assertNull($this->template('report-sick-hours')->icon);
        $this->assertNull($this->template('closing-register')->icon);
    }

    public function test_a_second_run_does_not_rewrite_triggers_or_duplicate_week_days(): void
    {
        $this->addStores('03795-00001');
        $this->runSeeder();

        $friday = TaskTrigger::query()->where('template_id', $this->template('schedule-friday-specialist-check')->id)->firstOrFail();
        $friday->update(['late_after_minutes' => 45]);

        $this->runSeeder();

        $this->assertSame(45, $friday->fresh()->late_after_minutes);
        $this->assertSame([5], $friday->fresh()->load('weekDays')->week_days);
    }

    public function test_every_follow_up_points_at_an_existing_template(): void
    {
        $this->addStores('03795-00001');
        $this->runSeeder();

        $followUps = TaskStepChoice::query()->whereNotNull('follow_up_template_id')->get();

        $this->assertNotEmpty($followUps);

        foreach ($followUps as $choice) {
            $this->assertNotNull(TaskTemplate::query()->find($choice->follow_up_template_id), "choice {$choice->label}");
        }
    }

    public function test_confirm_coming_and_the_call_follow_up(): void
    {
        $this->addStores('03795-00001');
        $this->runSeeder();

        $step = $this->step('confirm-employee-coming', 'chat_confirmation');
        $this->assertSame('choice', $step->answer_type);
        $this->assertSame('camera', $step->proof_type);
        $this->assertSame('any', $step->camera_tile);

        $choices = $step->choices->keyBy('label');
        $this->assertSame(['Confirmed', 'No reply', 'Calling off'], $step->choices->pluck('label')->all());

        $noReply = $choices['No reply'];
        $this->assertSame($this->template('call-the-employee')->id, $noReply->follow_up_template_id);
        $this->assertSame(90, $noReply->follow_up_due_minutes);
        $this->assertNull($noReply->action);

        $this->assertSame('operations_call_off', $choices['Calling off']->action);
        $this->assertNull($choices['Confirmed']->follow_up_template_id);

        $call = $this->step('call-the-employee', 'call_screenshot')->choices->keyBy('label');
        $this->assertSame('operations_call_off', $call['Calling off']->action);

        $this->assertSame('store_once', $this->template('confirm-employee-coming')->fill_mode);
        $this->assertSame(['Store Manager'], $this->template('confirm-employee-coming')->roles->pluck('role_name')->all());
    }

    public function test_arrival_actions_and_late_steps(): void
    {
        $this->addStores('03795-00001');
        $this->runSeeder();

        $choices = $this->step('employee-arrived', 'arrival_status')->choices->keyBy('label');

        $this->assertNull($choices['On time']->action);
        $this->assertNull($choices['Late']->action);
        $this->assertSame('operations_call_off', $choices["Didn't come, called off"]->action);
        $this->assertSame('operations_no_show', $choices["Didn't come, no call no show"]->action);

        $this->assertSame('number', $this->step('employee-arrived', 'late_minutes')->answer_type);
        $this->assertSame('text', $this->step('employee-arrived', 'late_reason')->answer_type);

        $tip = $this->step('employee-arrived', 'arrival_status')->tip;
        $this->assertStringContainsString('shows yourself and the employee', $tip);
    }

    public function test_cash_checks(): void
    {
        $this->addStores('03795-00001');
        $this->runSeeder();

        $float = $this->step('opening-register-setup', 'drawer_count');
        $this->assertSame('equals_setting', $float->check_type);
        $this->assertSame('register_float', $float->check_setting);

        $pos = $this->step('cash-check-vs-pos', 'cash_counted');
        $this->assertSame('within_pos_tolerance', $pos->check_type);

        $this->assertSame('video', $this->step('bank-deposit-day', 'bank_drop_video')->proof_type);
    }

    public function test_the_tips_amount_is_asked_only_after_yes(): void
    {
        $this->runSeeder();

        $this->assertSame($this->step('opening-deposit', 'had_tips')->id, $this->step('opening-deposit', 'tips_amount')->only_if_yes_step_id);
        $this->assertSame(['Done'], TaskStepChoice::query()->where('step_id', $this->step('opening-deposit', 'deposit_created')->id)->pluck('label')->all());
    }

    public function test_the_four_opening_tasks_take_over_from_the_old_one(): void
    {
        $this->addStores('03795-00001', '03795-00002');
        $old = TaskTemplate::factory()->create(['slug' => 'opening-cash', 'name' => 'Opening cash', 'is_active' => true]);
        TaskTemplateRole::query()->create(['template_id' => $old->id, 'role_name' => 'Dough and Sauce']);
        // Only the first store has it, at an hour its head picked.
        TaskTrigger::query()->create(['template_id' => $old->id, 'store_id' => '03795-00001', 'type' => 'store_open', 'offset_minutes' => 45, 'appear_before_minutes' => 10, 'starts_at' => '2026-01-01', 'is_active' => true]);
        TaskTrigger::query()->create(['template_id' => TaskTemplate::factory()->create()->id, 'store_id' => '03795-00002', 'type' => 'store_close', 'starts_at' => '2026-01-01', 'is_active' => true]);
        $task = fn (string $date) => TaskInstance::factory()->create(['due_at' => $date === now()->toDateString() ? now()->subHour() : now()->addDay(), 'template_id' => $old->id, 'store_id' => '03795-00001', 'business_date' => $date, 'status' => 'open', 'occurrence_key' => 'open:'.$date]);
        $today = $task(now()->toDateString());
        $tomorrow = $task(now()->addDay()->toDateString());

        $this->runSeeder();
        $this->runSeeder();

        $this->assertFalse($old->fresh()->is_active);
        $this->assertSame(['open', 'cancelled'], [$today->fresh()->status, $tomorrow->fresh()->status]);

        foreach (self::OPENING as $slug) {
            $template = $this->template($slug);
            $this->assertTrue($template->is_active);
            $this->assertSame(['Dough and Sauce'], $template->roles()->pluck('role_name')->all());
            $trigger = TaskTrigger::query()->where('template_id', $template->id)->sole();
            $this->assertSame(['03795-00001', 45, 10], [$trigger->store_id, $trigger->offset_minutes, $trigger->appear_before_minutes]);
            $this->assertSame(now()->addDay()->toDateString(), $trigger->starts_at->toDateString());
        }
    }

    public function test_the_closing_tasks_start_today_where_the_old_one_is_not_due_or_started(): void
    {
        $stores = ['03795-00001', '03795-00002', '03795-00003', '03795-00004'];
        $this->addStores(...$stores);
        $old = TaskTemplate::factory()->create(['slug' => 'closing-cash', 'name' => 'Closing cash', 'is_active' => true]);
        $step = TaskStep::factory()->create(['template_id' => $old->id]);
        $tasks = [];

        // Still ahead, already due, already started; the last store has none today.
        foreach (['03795-00001' => 3, '03795-00002' => -1, '03795-00003' => 3, '03795-00004' => null] as $store => $hours) {
            $trigger = TaskTrigger::query()->create(['template_id' => $old->id, 'store_id' => $store, 'type' => 'store_close', 'starts_at' => '2026-01-01', 'is_active' => true]);

            if ($hours !== null) {
                $tasks[$store] = TaskInstance::factory()->create(['template_id' => $old->id, 'trigger_id' => $trigger->id, 'store_id' => $store, 'business_date' => now()->toDateString(), 'due_at' => now()->addHours($hours), 'status' => 'open']);
            }
        }

        $tasks['03795-00003']->results()->create(['step_id' => $step->id, 'user_id' => 1, 'value_number' => 5]);

        $this->runSeeder();
        $this->runSeeder();

        $this->assertFalse($old->fresh()->is_active);
        $this->assertSame(['cancelled', 'open', 'open'], array_map(fn (TaskInstance $task) => $task->fresh()->status, array_values($tasks)));

        foreach (self::CLOSING as $slug) {
            $starts = TaskTrigger::query()->where('template_id', $this->template($slug)->id)->orderBy('store_id')->get()->map(fn (TaskTrigger $t) => $t->starts_at->toDateString())->all();
            $tomorrow = now()->addDay()->toDateString();
            $this->assertSame([now()->toDateString(), $tomorrow, $tomorrow, $tomorrow], $starts, $slug);
        }
    }

    public function test_an_evening_run_swaps_tonights_closing(): void
    {
        // 8:30 pm in New York on the 28th; the server is already on the 29th.
        $this->travelTo('2026-12-29 01:30:00');
        $this->addStores('03795-00001');
        $old = TaskTemplate::factory()->create(['slug' => 'closing-cash', 'is_active' => true]);
        $trigger = TaskTrigger::query()->create(['template_id' => $old->id, 'store_id' => '03795-00001', 'type' => 'store_close', 'starts_at' => '2026-01-01', 'is_active' => true]);

        foreach (['2026-12-28' => '2026-12-29 04:00:00', '2026-12-29' => '2026-12-30 04:00:00'] as $date => $due) {
            TaskInstance::factory()->create(['template_id' => $old->id, 'trigger_id' => $trigger->id, 'store_id' => '03795-00001', 'business_date' => $date, 'due_at' => $due, 'status' => 'open', 'occurrence_key' => 'close:'.$date]);
        }

        $this->runSeeder();

        $this->assertSame(['cancelled'], TaskInstance::query()->where('template_id', $old->id)->distinct()->pluck('status')->all());

        foreach (self::CLOSING as $slug) {
            $this->assertSame('2026-12-28', TaskTrigger::query()->where('template_id', $this->template($slug)->id)->sole()->starts_at->toDateString(), $slug);
        }
    }

    public function test_the_closing_amounts_are_asked_only_after_yes(): void
    {
        $this->runSeeder();

        $yes = fn (string $slug) => $this->step('closing-register', $slug)->only_if_yes_step_id;
        $this->assertSame($this->step('closing-register', 'had_tips')->id, $yes('tips_amount'));
        $this->assertSame($this->step('closing-register', 'had_tips')->id, $yes('tip_drop'));
        $this->assertSame($this->step('closing-register', 'cash_pull')->id, $yes('cash_pull_amount'));
    }

    public function test_every_store_gets_the_shared_event_triggers(): void
    {
        $this->addStores('03795-00001', '03795-00002');
        $this->runSeeder();

        foreach (['03795-00001', '03795-00002'] as $store) {
            $trigger = fn (string $slug, array $where = []) => TaskTrigger::query()
                ->where('template_id', $this->template($slug)->id)
                ->where('store_id', $store)
                ->where($where)
                ->get();

            $confirm = $trigger('confirm-employee-coming')->sole();
            $this->assertSame('shift_start', $confirm->type);
            $this->assertSame(-120, $confirm->offset_minutes);
            $this->assertSame('any', $confirm->busy_days);

            $four = $trigger('confirm-coming-busy-4h')->sole();
            $this->assertSame([-240, 'only'], [$four->offset_minutes, $four->busy_days]);
            $one = $trigger('confirm-coming-busy-1h')->sole();
            $this->assertSame([-60, 'only'], [$one->offset_minutes, $one->busy_days]);

            $this->assertSame(0, $trigger('employee-arrived')->sole()->offset_minutes);
            foreach (self::OPENING as $slug) {
                $this->assertSame('store_open', $trigger($slug)->sole()->type, $slug);
            }
            foreach (self::CLOSING as $slug) {
                $this->assertSame('store_close', $trigger($slug)->sole()->type, $slug);
            }
            $this->assertSame('clock_out', $trigger('register-handover-clock-out')->sole()->type);
            $this->assertSame('birthday', $trigger('happy-birthday')->sole()->type);
            $rating = $trigger('shift-rating')->sole();
            $this->assertSame(['shift_end', 60, 60, 120], [$rating->type, $rating->offset_minutes, $rating->appear_before_minutes, $rating->late_after_minutes]);
            // Left by a manager, never generated.
            $this->assertCount(0, $trigger('handover'));
            $this->assertSame('pos_ready', $trigger('cash-check-vs-pos')->sole()->type);
            $this->assertSame('report_it', $trigger('report-sick-hours')->sole()->type);
            $this->assertSame('daily', $trigger('daily-hours-validation')->sole()->frequency_type);

            $friday = $trigger('schedule-friday-specialist-check')->sole()->load('weekDays');
            $this->assertSame([5], $friday->week_days);
            $this->assertSame('03:00:00', $friday->due_time);
            $this->assertSame(1, $friday->due_day_offset);
            $this->assertSame('Asia/Damascus', $friday->due_zone);
            $this->assertSame(now()->toDateString(), $friday->starts_at->toDateString());

            $weekend = $trigger('schedule-weekend-team-changes')->sole()->load('weekDays');
            $this->assertSame([[6], 1, '21:00:00', 179], [$weekend->week_days, $weekend->due_day_offset, $weekend->due_time, $weekend->late_after_minutes]);
            $this->assertSame(60, $friday->late_after_minutes);
            $hours = $trigger('daily-hours-validation')->sole();
            $this->assertSame(['20:00:00', 'Asia/Damascus', 120], [$hours->due_time, $hours->due_zone, $hours->late_after_minutes]);

            $deposit = $trigger('bank-deposit-day')->sole();
            $this->assertSame(['deposit_day', '17:00:00', 120], [$deposit->type, $deposit->due_time, $deposit->late_after_minutes]);

            // Every calendar trigger has a late point, so it shows as late before it is missed.
            $this->assertSame(0, TaskTrigger::query()->where('store_id', $store)->where('type', 'calendar')->whereNull('late_after_minutes')->count());
            $this->assertSame([3], $trigger('schedule-wednesday-prepare')->sole()->load('weekDays')->week_days);
            $this->assertSame([4], $trigger('schedule-thursday-first-draft')->sole()->load('weekDays')->week_days);
        }

        // Store-specific schedules are not seeded: the sensor source, the folded old keys.
        foreach (['sensor-out-of-range', 'scorecard', 'blueline-order', 'labor-and-hours'] as $slug) {
            $this->assertSame(0, TaskTrigger::query()->where('template_id', $this->template($slug)->id)->count(), $slug);
        }
    }

    public function test_it_falls_back_to_the_stores_of_the_old_key_schedules(): void
    {
        Schema::create('key_store_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('key_id');
            $table->string('store_id');
        });
        DB::table('key_store_rules')->insert([
            ['key_id' => 7, 'store_id' => '03795-00009'],
            ['key_id' => 8, 'store_id' => '03795-00009'],
            ['key_id' => 7, 'store_id' => '03795-00003'],
        ]);

        $this->runSeeder();

        $stores = TaskTrigger::query()->distinct()->orderBy('store_id')->pluck('store_id')->all();

        $this->assertSame(['03795-00003', '03795-00009'], $stores);
    }

    public function test_without_any_store_it_still_creates_the_templates(): void
    {
        $this->runSeeder();

        $this->assertGreaterThan(20, TaskTemplate::query()->count());
        $this->assertSame(0, TaskTrigger::query()->count());
    }

    public function test_steps_are_well_formed(): void
    {
        $this->runSeeder();

        $answers = ['none', 'boolean', 'number', 'money', 'decimal', 'rating', 'text', 'choice', 'employee', 'date', 'item_list', 'store', 'shift'];
        $proofs = ['none', 'camera', 'photo', 'video', 'file', 'camera_or_photo'];
        $tiles = ['making', 'landing', 'boh', 'register', 'any', 'all'];
        $categories = ['cash', 'people', 'scheduling', 'store', 'inventory', 'ordering', 'cleaning', 'reporting'];

        foreach (TaskTemplate::query()->with('steps.choices')->get() as $template) {
            $this->assertContains($template->category, $categories, $template->slug);
            $this->assertContains($template->fill_mode, ['store_once', 'each_manager', 'shift_owner'], $template->slug);
            $this->assertMatchesRegularExpression('/^[a-z0-9]+(-[a-z0-9]+)*$/', $template->slug);
            $this->assertNotEmpty($template->steps, $template->slug);

            foreach ($template->steps as $step) {
                $this->assertMatchesRegularExpression('/^[a-z0-9]+(_[a-z0-9]+)*$/', $step->slug);
                $this->assertContains($step->answer_type, $answers, "{$template->slug}/{$step->slug}");
                $this->assertContains($step->proof_type, $proofs, "{$template->slug}/{$step->slug}");

                if (in_array($step->proof_type, ['camera', 'camera_or_photo'], true)) {
                    $this->assertContains($step->camera_tile, $tiles, "{$template->slug}/{$step->slug}");
                } else {
                    $this->assertNull($step->camera_tile, "{$template->slug}/{$step->slug}");
                    $this->assertFalse($step->proof_required && $step->proof_type === 'none');
                }

                $this->assertSame($step->answer_type === 'choice', $step->choices->isNotEmpty(), "{$template->slug}/{$step->slug}");
                $this->assertSame($step->answer_type === 'item_list', $step->item_source !== null, "{$template->slug}/{$step->slug}");

                if ($step->item_source !== null) {
                    $this->assertContains($step->item_source, TaskStep::ITEM_SOURCES);
                    $this->assertSame($step->item_source === 'fixed', $step->items()->exists(), "{$template->slug}/{$step->slug}");
                }
            }
        }
    }

    public function test_every_imported_key_has_its_template_and_step(): void
    {
        $this->runSeeder();

        foreach (ImportDataEntryKeys::KEY_MAP as $keyId => [$template, $step]) {
            // The owner made the weekly scheduling tasks one per store (2026-12-17 and 18).
            $expected = str_starts_with($template, 'schedule-') ? 'store_once' : 'each_manager';
            $this->assertSame($expected, $this->template($template)->fill_mode, "key {$keyId}");
            $this->step($template, $step);
        }

        $this->assertArrayNotHasKey(12, ImportDataEntryKeys::KEY_MAP);
        $this->assertArrayNotHasKey(24, ImportDataEntryKeys::KEY_MAP);
    }

    public function test_a_second_run_never_overwrites_what_the_head_edited(): void
    {
        $this->addStores('03795-00001');
        $this->runSeeder();

        $opening = $this->template('opening-safe-verification');
        $opening->update(['name' => 'Morning cash', 'is_active' => false, 'fill_mode' => 'each_manager']);
        $opening->roles()->delete();
        TaskTemplateRole::query()->create(['template_id' => $opening->id, 'role_name' => 'Dough and Sauce']);
        $step = $this->step('opening-safe-verification', 'safe_counted');
        $step->update(['title' => 'Count it', 'answer_required' => false]);
        $this->step('opening-safe-verification', 'money_back_in_safe')->delete();
        $choice = TaskStepChoice::query()->where('label', 'No reply')->first();
        $choice->update(['follow_up_due_minutes' => 45]);
        $this->template('report-employee-note')->delete();

        $this->runSeeder();

        $opening->refresh();
        $this->assertSame(['Morning cash', false, 'each_manager'], [$opening->name, $opening->is_active, $opening->fill_mode]);
        $this->assertSame(['Dough and Sauce'], $opening->roles()->pluck('role_name')->all());
        $this->assertSame(['Count it', false], [$step->fresh()->title, $step->fresh()->answer_required]);
        $this->assertFalse(TaskStep::query()->where('template_id', $opening->id)->where('slug', 'money_back_in_safe')->exists());
        $this->assertSame(45, $choice->fresh()->follow_up_due_minutes);
        $this->assertSame(1, TaskTemplate::withTrashed()->where('slug', 'report-employee-note')->count());
        $this->assertTrue(TaskTemplate::withTrashed()->where('slug', 'report-employee-note')->first()->trashed());
    }

    public function test_a_store_without_triggers_gets_the_defaults_and_a_removed_trigger_stays_removed(): void
    {
        $this->addStores('03795-00001');
        $this->runSeeder();

        // The head took one store-wide default away at the first store.
        TaskTrigger::query()->where('store_id', '03795-00001')->where('template_id', $this->template('happy-birthday')->id)->delete();
        $before = TaskTrigger::query()->where('store_id', '03795-00001')->count();

        Store::query()->create(['id' => 2, 'store_number' => '03795-00002', 'name' => 'New', 'is_active' => true]);
        $this->runSeeder();

        $this->assertSame($before, TaskTrigger::query()->where('store_id', '03795-00001')->count());
        $this->assertSame($before + 1, TaskTrigger::query()->where('store_id', '03795-00002')->count());

        // seedStore on its own is idempotent.
        (new PerfectDayCatalogSeeder)->seedStore('03795-00002');
        $this->assertSame($before + 1, TaskTrigger::query()->where('store_id', '03795-00002')->count());
    }

    public function test_overseers_and_report_types_are_seeded(): void
    {
        $this->runSeeder();

        foreach (['confirm-employee-coming', 'employee-arrived', 'store-open-key-out', 'store-close-key-in', ...self::OPENING, ...self::CLOSING, 'daily-hours-validation'] as $slug) {
            $this->assertSame(['Store Manager'], $this->template($slug)->overseerRoles()->pluck('role_name')->all(), $slug);
        }

        $types = fn (string $slug) => $this->template($slug)->reportTypes()->orderBy('position')->get()
            ->map(fn ($t) => [$t->position, $t->label, $t->approvalRoles()->pluck('role_name')->all()])->all();

        $this->assertSame([[1, 'Drop', []], [2, 'Pull', ['Upper MGMT']]], $types('report-cash-pull-drop'));
        $this->assertSame([[1, 'Missed tip', ['Upper MGMT']], [2, 'Paid an expense', ['Upper MGMT']], [3, 'Short paycheck', ['Upper MGMT']], [4, 'Other', ['Upper MGMT']]], $types('report-money-owed'));
        $this->assertSame([[1, 'Employee transfer', ['Schedule Specialist']]], $types('report-employee-transfer'));
        $this->assertSame([[1, 'Call off', []], [2, 'No call no show', []], [3, 'Late', []], [4, 'Other', []]], $types('report-employee-note'));
    }

    public function test_one_handover_per_clock_out_and_no_double_questions(): void
    {
        $this->runSeeder();

        $this->assertFalse(TaskTemplate::withTrashed()->where('slug', 'shift-change-handover')->exists());
        $this->assertFalse(TaskStep::query()->where('template_id', $this->template('schedule-wednesday-prepare')->id)->where('slug', 'weather_checked')->exists());

        foreach (['report-money-owed', 'report-employee-transfer', 'report-sick-hours'] as $slug) {
            $this->assertFalse(TaskStep::query()->where('template_id', $this->template($slug)->id)->where('slug', 'ticket_submitted')->exists(), $slug);
        }
    }

    public function test_a_database_seeded_before_the_owners_choices_gets_them_from_the_migration(): void
    {
        $this->runSeeder();
        // As testing had them: seeded as each manager, the orders retired.
        TaskTemplate::query()->whereIn('slug', ['ds-daily-checklist', 'hnr-daily', 'pi-portioning', 'pi-usage-review', 'or-receive-order', 'labor-and-hours'])->update(['fill_mode' => 'each_manager']);
        TaskTemplate::query()->whereIn('slug', ['blueline-order', 'pepsi-order', 'inventory-daily'])->update(['is_active' => false]);

        (require database_path('migrations/2026_12_03_100033_apply_owner_template_modes.php'))->up();

        foreach (['ds-daily-checklist', 'hnr-daily', 'pi-portioning', 'pi-usage-review', 'or-receive-order'] as $slug) {
            $this->assertSame('store_once', $this->template($slug)->fill_mode, $slug);
        }
        $this->assertSame('each_manager', $this->template('labor-and-hours')->fill_mode, 'not one the owner edited');
        $this->assertTrue($this->template('blueline-order')->is_active);
        $this->assertTrue($this->template('pepsi-order')->is_active);
        $this->assertFalse($this->template('inventory-daily')->is_active);
    }

    public function test_the_a14_tasks_replace_the_old_inventory_ordering_and_dough_tasks(): void
    {
        $this->addStores('03795-00001');
        $this->runSeeder();

        foreach (['inventory-daily', 'inventory-weekly', 'dough-and-sauce-counts'] as $slug) {
            $this->assertFalse($this->template($slug)->is_active, $slug);
        }

        // The owner kept the Blue Line and Pepsi orders (their order days come from the old key schedules).
        foreach (['blueline-order', 'pepsi-order'] as $slug) {
            $this->assertTrue($this->template($slug)->is_active, $slug);
        }

        $exception = $this->template('resolve-exception');
        $this->assertTrue($exception->stays_open);

        // Every step that opens an exception points at the shared "Resolve the exception" task.
        $linked = TaskStep::query()->whereNotNull('exception_template_id')->get();
        $this->assertNotEmpty($linked);
        $this->assertSame([$exception->id], $linked->pluck('exception_template_id')->unique()->values()->all());

        $noon = $this->step('ds-pressed-dough-noon', 'pressed_dough_ready');
        $this->assertSame(['item_list', 'pressed_dough', 'percent_of_target', 85], [$noon->answer_type, $noon->item_source, $noon->check_type, $noon->check_percent]);
        $this->assertSame(['Stuffed crust', 'Prepared puffs'], $this->step('ds-daily-checklist', 'stuffed_crust_puffs')->items()->pluck('label')->all());

        $trigger = fn (string $slug) => TaskTrigger::query()->where('template_id', $this->template($slug)->id)->where('store_id', '03795-00001')->sole();
        $this->assertSame(['interval', 30], [$trigger('hnr-waste-check')->type, $trigger('hnr-waste-check')->repeat_minutes]);
        $this->assertSame(['order_delivery'], [$trigger('or-receive-order')->type]);
        $this->assertSame(['supplier_cutoff', 'pepsi', -4320], [$trigger('or-pepsi-check')->type, $trigger('or-pepsi-check')->supplier, $trigger('or-pepsi-check')->offset_minutes]);
        $this->assertSame(['12:00:00', 0], [$trigger('ds-pressed-dough-noon')->due_time, $trigger('ds-pressed-dough-noon')->late_after_minutes]);

        // Submitting the inventory opens the usage review.
        $submitted = TaskStepChoice::query()->where('step_id', $this->step('pi-inventory-count', 'inventory_submitted')->id)->where('label', 'Submitted')->sole();
        $this->assertSame($this->template('pi-usage-review')->id, $submitted->follow_up_template_id);
    }

    public function test_the_reports_and_their_forms(): void
    {
        $this->addStores('03795-00001');
        $this->runSeeder();

        $reports = TaskTemplate::query()->whereHas('triggers', fn ($q) => $q->where('type', 'report_it'))->orderBy('sort_order')->pluck('slug')->all();
        $this->assertSame([
            'debrief', 'report-cash-pull-drop', 'report-free-item', 'report-voided-order', 'report-store-closed', 'report-menu-change', 'report-urgent-blueline', 'report-pay-out', 'report-money-owed', 'report-item-turned-off', 'report-employee-transfer', 'report-call-off',
            'report-employee-note', 'report-sick-hours', 'report-inventory-transfer', 'report-waste', 'report-delivery-problem',
            'report-equipment-problem', 'report-temperature',
        ], $reports);

        // A call-off or no-show is reported on a shift and acts on it through OperationsPizza.
        $this->assertSame(['employee', 'shift', 'choice'], $this->template('report-call-off')->steps()->pluck('answer_type')->all());
        $actions = TaskStepChoice::query()->where('step_id', $this->step('report-call-off', 'what_happened')->id)->pluck('action', 'label')->all();
        $this->assertSame(['Called off' => 'operations_call_off', 'No call, no show' => 'operations_no_show'], $actions);

        $this->assertSame(['employee', 'choice', 'store', 'date', 'decimal'], $this->template('report-employee-transfer')->steps()->pluck('answer_type')->all());
        $this->assertSame('maintenance_ticket', TaskStepChoice::query()->where('step_id', $this->step('report-equipment-problem', 'ticket')->id)->where('label', 'Open a maintenance ticket')->value('action'));

        // An item that is not back yet opens a task that stays open.
        $notYet = TaskStepChoice::query()->where('step_id', $this->step('report-item-turned-off', 'back_on')->id)->where('label', 'Not yet')->sole();
        $this->assertSame($this->template('turn-item-back-on')->id, $notYet->follow_up_template_id);
        $this->assertTrue($this->template('turn-item-back-on')->stays_open);

        $this->assertFalse(TaskTemplate::query()->where('slug', 'report-customer-owes-money')->exists());
    }

    public function test_the_daily_ticket_tasks_are_retired_and_shift_notes_asks_what_was_not_reported(): void
    {
        $this->runSeeder();

        // The reports are the forms: the daily ticket questions (and the daily items-off count) are retired, history kept.
        $this->assertFalse($this->template('money-owed-turned-off')->is_active);
        $this->assertFalse($this->template('transfer-sick-tickets')->is_active);

        $notes = $this->template('shift-notes');
        $this->assertTrue($notes->is_active);
        $this->assertSame(['anything_unreported', 'unreported_details', 'shift_notes'], $notes->steps()->pluck('slug')->all());
        $this->assertSame(['boolean', true], [$notes->steps()->first()->answer_type, $notes->steps()->first()->answer_required]);
    }
}
