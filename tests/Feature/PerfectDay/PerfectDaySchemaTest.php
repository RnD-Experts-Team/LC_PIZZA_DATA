<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskStep;
use App\Models\PerfectDay\TaskStepChoice;
use App\Models\PerfectDay\TaskStepResult;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\PerfectDay\TaskTrigger;
use App\Models\PerfectDay\TaskTriggerWeekDay;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\MigratesPerfectDay;

class PerfectDaySchemaTest extends TestCase
{
    use MigratesPerfectDay;

    private const TABLES = [
        'task_templates', 'task_template_roles', 'task_steps', 'task_step_choices', 'task_help_items',
        'task_triggers', 'task_trigger_week_days', 'busy_days', 'stores', 'store_cash_settings',
        'task_instances', 'task_step_results', 'task_proofs',
        'task_report_types', 'task_template_overseer_roles', 'task_approvals',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->migratePerfectDay();
        DB::statement('PRAGMA foreign_keys = ON');
    }

    public function test_migrations_create_every_table_with_no_json_columns(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "missing table {$table}");

            foreach (Schema::getColumns($table) as $column) {
                $this->assertStringNotContainsString('json', strtolower($column['type_name']), "{$table}.{$column['name']} is json");
            }
        }

        $this->assertTrue(Schema::hasColumn('employees', 'birth_date'));
    }

    public function test_migrations_roll_back_cleanly(): void
    {
        $this->artisan('migrate:rollback', [
            '--path' => glob(database_path('migrations/2026_12_03_1000*.php')),
            '--realpath' => true,
            '--force' => true,
        ])->assertExitCode(0);

        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} survived rollback");
        }
        $this->assertFalse(Schema::hasColumn('employees', 'birth_date'));
    }

    public function test_task_instances_are_unique_per_template_store_occurrence_and_assignee(): void
    {
        $template = TaskTemplate::factory()->create();
        $row = ['template_id' => $template->id, 'store_id' => '03795-00001', 'occurrence_key' => 'cal:2026-12-03'];

        TaskInstance::factory()->create($row + ['assignee_key' => 0]);

        // Same key for another manager, another store and another template are all fine.
        TaskInstance::factory()->create($row + ['assignee_key' => 9]);
        TaskInstance::factory()->create(array_merge($row, ['store_id' => '03795-00002', 'assignee_key' => 0]));
        TaskInstance::factory()->create(array_merge($row, ['template_id' => TaskTemplate::factory()->create()->id, 'assignee_key' => 0]));

        $this->expectException(QueryException::class);
        TaskInstance::factory()->create($row + ['assignee_key' => 0]);
    }

    public function test_template_slug_and_step_slug_per_template_are_unique(): void
    {
        $template = TaskTemplate::factory()->create(['slug' => 'open-safe']);
        TaskStep::factory()->create(['template_id' => $template->id, 'slug' => 'count']);

        // The same step slug under another template is fine.
        TaskStep::factory()->create(['slug' => 'count']);

        try {
            TaskStep::factory()->create(['template_id' => $template->id, 'slug' => 'count']);
            $this->fail('duplicate step slug accepted');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(QueryException::class);
        TaskTemplate::factory()->create(['slug' => 'open-safe']);
    }

    public function test_trigger_week_days_are_unique_per_trigger(): void
    {
        $trigger = TaskTrigger::factory()->create();
        TaskTriggerWeekDay::query()->create(['trigger_id' => $trigger->id, 'iso_day' => 2]);

        $this->expectException(QueryException::class);
        TaskTriggerWeekDay::query()->create(['trigger_id' => $trigger->id, 'iso_day' => 2]);
    }

    public function test_deleting_a_template_cascades_and_follow_up_links_are_nulled(): void
    {
        $template = TaskTemplate::factory()->create();
        $step = TaskStep::factory()->create(['template_id' => $template->id]);
        $followUp = TaskTemplate::factory()->create();
        $choice = TaskStepChoice::query()->create([
            'step_id' => $step->id, 'position' => 1, 'label' => 'Call off',
            'follow_up_template_id' => $followUp->id,
        ]);
        $trigger = TaskTrigger::factory()->weekly([1, 3])->create(['template_id' => $template->id]);
        $instance = TaskInstance::factory()->create(['template_id' => $template->id]);
        $result = TaskStepResult::query()->create(['instance_id' => $instance->id, 'step_id' => $step->id, 'user_id' => 1]);

        // Deleting the follow-up template only unlinks the choice.
        $followUp->forceDelete();
        $this->assertNull($choice->fresh()->follow_up_template_id);

        $template->forceDelete();

        $this->assertSame(0, TaskStep::query()->count());
        $this->assertSame(0, TaskStepChoice::query()->count());
        $this->assertSame(0, TaskTrigger::query()->count());
        $this->assertSame(0, TaskTriggerWeekDay::query()->count());
        $this->assertSame(0, TaskInstance::query()->count());
        $this->assertSame(0, TaskStepResult::query()->count());
        $this->assertNull($result->fresh());
        $this->assertNull($trigger->fresh());
    }

    public function test_deleting_a_trigger_keeps_its_instances(): void
    {
        $trigger = TaskTrigger::factory()->create();
        $instance = TaskInstance::factory()->create([
            'template_id' => $trigger->template_id,
            'trigger_id' => $trigger->id,
        ]);

        $trigger->delete();

        $this->assertNull($instance->fresh()->trigger_id);
    }
}
