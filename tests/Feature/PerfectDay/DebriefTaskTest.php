<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\PerfectDay\TaskTrigger;
use App\Models\Store;
use Database\Seeders\PerfectDayCatalogSeeder;
use Illuminate\Support\Carbon;

/** The catalog's Debrief: two a day for the store, one more at any time, and who wrote each. */
class DebriefTaskTest extends ApiTestCase
{
    private const HOURS = ['open_utc' => '16:00:00', 'close_utc' => '04:00:00'];

    protected function setUp(): void
    {
        parent::setUp();

        // 11:00 in Chicago.
        $this->travelTo(Carbon::parse('2026-12-01 17:00:00', 'UTC'));
        Store::query()->where('store_number', self::STORE)->firstOrFail()->update(self::HOURS);
        $this->seed(PerfectDayCatalogSeeder::class);
        // Only this template, so the run makes nothing else.
        TaskTrigger::query()->where('template_id', '!=', $this->debrief()->id)->update(['is_active' => false]);
        $this->artisan('tasks:generate')->assertExitCode(0);
    }

    private function debrief(): TaskTemplate
    {
        return TaskTemplate::query()->where('slug', 'debrief')->firstOrFail();
    }

    private function uri(string $suffix = ''): string
    {
        return 'stores/'.self::STORE.'/tasks'.$suffix;
    }

    private function fill(int $id, string $text): void
    {
        $step = $this->debrief()->steps()->sole();
        $this->sendApi('POST', $this->uri("/{$id}/steps/{$step->id}"), ['value' => $text])->assertOk();
    }

    public function test_a_store_gets_two_a_day(): void
    {
        $this->artisan('tasks:generate')->assertExitCode(0);

        $tasks = TaskInstance::query()->where('template_id', $this->debrief()->id)->whereDate('business_date', '2026-12-01')->orderBy('due_at')->get();
        $this->assertSame(['calendar', 'store_close'], $tasks->pluck('source_type')->all());
        // 16:00 in Chicago, and the store's own close.
        [, $close] = Store::query()->where('store_number', self::STORE)->sole()->hoursOn(Carbon::parse('2026-12-01', 'America/Chicago'));
        $this->assertSame(['2026-12-01 22:00', $close->format('Y-m-d H:i')], $tasks->map(fn ($t) => $t->due_at->format('Y-m-d H:i'))->all());
        // The first shows from the start of its own day, never the evening before.
        $this->assertSame('2026-12-01 06:00', $tasks[0]->appears_at->format('Y-m-d H:i'));
    }

    public function test_the_text_is_needed_and_the_writer_is_saved(): void
    {
        $task = TaskInstance::query()->where('template_id', $this->debrief()->id)->orderBy('due_at')->firstOrFail();

        // Before it appears: a debrief can be written at any time.
        $this->sendApi('POST', $this->uri("/{$task->id}/complete"))->assertStatus(422);
        $long = str_repeat('Busy lunch. ', 1600);
        $this->fill($task->id, $long);
        $done = $this->sendApi('POST', $this->uri("/{$task->id}/complete"))->assertOk();

        $done->assertJsonPath('completed_by.id', auth()->id())->assertJsonPath('steps.0.result.value_text', trim($long));
        $this->assertNotNull($done->json('completed_at'));
    }

    public function test_one_more_can_be_written_at_any_time(): void
    {
        $listed = collect($this->getApi($this->uri())->assertOk()->json('report_it'))->firstWhere('slug', 'debrief');

        $id = $this->sendApi('POST', $this->uri('/report'), ['template_id' => $listed['id']])->assertCreated()->json('id');
        $this->fill($id, 'Left early, all good.');
        $this->sendApi('POST', $this->uri("/{$id}/complete"))->assertOk()->assertJsonPath('status', 'done');
        $this->assertSame(1, TaskInstance::query()->where('template_id', $this->debrief()->id)->where('status', 'done')->count());
    }
}
