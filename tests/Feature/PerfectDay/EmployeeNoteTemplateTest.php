<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\TaskReportType;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\PerfectDay\TaskTrigger;
use App\Models\Store;
use Database\Seeders\PerfectDayCatalogSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\MigratesPerfectDay;

/** The "Employee note" report the old debriefs live on as. */
class EmployeeNoteTemplateTest extends TestCase
{
    use MigratesPerfectDay;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migratePerfectDay();
        Store::query()->create(['id' => 1, 'store_number' => '03795-00001', 'name' => 'A', 'is_active' => true]);
        Store::query()->create(['id' => 2, 'store_number' => '03795-00002', 'name' => 'B', 'is_active' => true]);
    }

    private function note(): TaskTemplate
    {
        return TaskTemplate::where('slug', 'report-employee-note')->firstOrFail();
    }

    public function test_it_is_a_people_report_with_an_employee_step_and_a_required_note_for_every_store(): void
    {
        $this->seed(PerfectDayCatalogSeeder::class);
        $template = $this->note();

        $this->assertSame('Employee note', $template->name);
        $this->assertSame('people', $template->category);
        $this->assertSame('store_once', $template->fill_mode);
        $this->assertSame(['Store Manager'], $template->roles()->pluck('role_name')->all());

        $steps = $template->steps;
        $this->assertSame(['employee', 'minutes_late', 'note'], $steps->pluck('slug')->all());
        $this->assertSame(['employee', 'number', 'text'], $steps->pluck('answer_type')->all());
        $this->assertSame([true, false, true], $steps->pluck('answer_required')->all());

        $triggers = TaskTrigger::where('template_id', $template->id)->get();
        $this->assertEqualsCanonicalizing(['03795-00001', '03795-00002'], $triggers->pluck('store_id')->all());
        $this->assertSame(['report_it'], $triggers->pluck('type')->unique()->all());
    }

    public function test_without_the_old_types_it_has_the_usual_ones_other_last_and_call_offs_switched_off(): void
    {
        $this->seed(PerfectDayCatalogSeeder::class);

        $types = $this->note()->reportTypes;

        $this->assertSame(['Call off', 'No call no show', 'Late', 'Other'], $types->pluck('label')->all());
        $this->assertSame([1, 2, 3, 4], $types->pluck('position')->all());
        $this->assertSame([0, 0, 0, 0], $types->map(fn ($t) => $t->approvalRoles()->count())->all());
        // Call-offs and no-shows are recorded on the shift (OperationsPizza); the two types stay for the imported debriefs.
        $this->assertSame([false, false, true, true], $types->pluck('is_active')->all());
    }

    public function test_the_old_debrief_types_give_their_labels_and_the_extra_ones_come_before_other(): void
    {
        Schema::create('employee_debrief_types', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('label');
            $table->timestamps();
        });
        foreach ([['call_off', 'Call Off'], ['no_call_no_show', 'No Call No Show'], ['sick', 'Sick'], ['other', 'Other']] as [$slug, $label]) {
            DB::table('employee_debrief_types')->insert(['slug' => $slug, 'label' => $label, 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->seed(PerfectDayCatalogSeeder::class);

        $this->assertSame(['Call Off', 'No Call No Show', 'Late', 'Sick', 'Other'], $this->note()->reportTypes->pluck('label')->all());
    }

    public function test_seeding_again_changes_nothing_and_keeps_what_the_head_edited(): void
    {
        $this->seed(PerfectDayCatalogSeeder::class);
        $late = $this->note()->reportTypes->firstWhere('label', 'Late');
        $late->update(['is_active' => false, 'label' => 'Late arrival']);
        $late->approvalRoles()->create(['role_name' => 'Store Manager']);
        $count = TaskReportType::count();

        $this->seed(PerfectDayCatalogSeeder::class);

        // The head owns the types once they exist: nothing is added back or rewritten.
        $this->assertSame(['Store Manager'], TaskReportType::findOrFail($late->id)->approvalRoles()->pluck('role_name')->all());
        $this->assertFalse(TaskReportType::findOrFail($late->id)->is_active);
        $this->assertSame('Late arrival', TaskReportType::findOrFail($late->id)->label);
        $this->assertSame($count, TaskReportType::count());
    }
}
