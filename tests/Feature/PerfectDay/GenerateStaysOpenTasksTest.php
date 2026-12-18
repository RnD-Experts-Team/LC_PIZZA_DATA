<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\TaskInstance;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\TestCase;
use Tests\Concerns\SetsUpPerfectDayCommands;

class GenerateStaysOpenTasksTest extends TestCase
{
    use SetsUpPerfectDayCommands;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPerfectDayCommands();
        $this->store();
    }

    public function test_an_instance_of_a_template_that_stays_open_is_never_marked_missed(): void
    {
        $stays = $this->template(['stays_open' => true]);
        $normal = $this->template();
        $a = TaskInstance::factory()->create(['template_id' => $stays->id, 'due_at' => '2026-11-20 10:00:00']);
        $b = TaskInstance::factory()->create(['template_id' => $normal->id, 'due_at' => '2026-11-20 10:00:00']);

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->artisan('tasks:generate')->assertSuccessful();

        $this->assertSame('open', $a->fresh()->status);
        $this->assertSame('missed', $b->fresh()->status);
    }

    public function test_it_stays_open_even_when_the_template_is_archived(): void
    {
        $stays = $this->template(['stays_open' => true]);
        $a = TaskInstance::factory()->create(['template_id' => $stays->id, 'due_at' => '2026-11-20 10:00:00']);
        $stays->delete();

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->artisan('tasks:generate')->assertSuccessful();

        $this->assertSame('open', $a->fresh()->status);
    }
}
