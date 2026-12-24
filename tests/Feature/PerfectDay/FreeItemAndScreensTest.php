<?php

namespace Tests\Feature\PerfectDay;

use App\Models\Employee;
use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskTemplate;
use Database\Seeders\PerfectDayCatalogSeeder;
use Illuminate\Support\Facades\Http;

/** The catalog's "Gave employees a free item", "Voided an order" and "Check that all screens are on". */
class FreeItemAndScreensTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.screens.base_url' => 'https://screens.test']);
        Http::fake(['screens.test/*' => Http::response([
            ['name' => 'Making', 'room_name' => 'store-12-making', 'type' => 'standard'],
            ['name' => 'Register', 'room_name' => 'store-12-register', 'type' => 'standard'],
            ['name' => 'Drive Thru', 'room_name' => 'store-12-drive', 'type' => 'drive_through'],
        ])]);
        $this->seed(PerfectDayCatalogSeeder::class);
    }

    private function uri(TaskInstance|int $task, string $suffix = ''): string
    {
        return 'stores/'.self::STORE.'/tasks/'.($task instanceof TaskInstance ? $task->id : $task).$suffix;
    }

    private function open(string $slug): TaskInstance
    {
        return $this->makeInstance(TaskTemplate::query()->where('slug', $slug)->sole());
    }

    /** @return array<string, int> step slug => id */
    private function steps(TaskInstance $task): array
    {
        return $task->template->steps()->pluck('id', 'slug')->all();
    }

    public function test_a_free_item_can_name_several_employees_or_none(): void
    {
        $ana = Employee::query()->create(['id' => 7, 'first_name' => 'Ana', 'last_name' => 'Lee', 'store_id' => self::STORE, 'active' => true]);
        $task = $this->open('report-free-item');
        $steps = $this->steps($task);

        $this->sendApi('POST', $this->uri($task, "/steps/{$steps['item']}"), ['value' => '2 pepperoni'])->assertOk();
        $this->sendApi('POST', $this->uri($task, "/steps/{$steps['cost']}"), ['value' => '15.98'])->assertOk();
        // The why is needed, the employees are not.
        $this->assertSame([$steps['why']], array_column($this->sendApi('POST', $this->uri($task, '/complete'))->assertStatus(422)->json('missing'), 'step_id'));

        $employees = $this->uri($task, "/steps/{$steps['employees']}");
        $this->sendApi('POST', $employees, ['items' => [['ref_key' => (string) $ana->id], ['label' => 'New Guy']]])->assertOk();
        $rows = $task->results()->current()->where('step_id', $steps['employees'])->sole()->items;
        $this->assertSame([['Ana Lee', (string) $ana->id], ['New Guy', null]], $rows->map(fn ($r) => [$r->label, $r->ref_key])->all());

        $this->sendApi('POST', $employees, ['items' => [['ref_key' => (string) $ana->id], ['ref_key' => (string) $ana->id]]])->assertStatus(422);

        // Everyone taken off again: a form sends an empty list as a blank field.
        $this->uploadApi($employees, ['items' => ''])->assertOk();
        $this->assertCount(0, $task->results()->current()->where('step_id', $steps['employees'])->sole()->items);

        $this->sendApi('POST', $this->uri($task, "/steps/{$steps['why']}"), ['value' => 'Long shift'])->assertOk();
        $this->sendApi('POST', $this->uri($task, '/complete'))->assertOk();
    }

    public function test_a_voided_order_needs_its_id_and_why(): void
    {
        $task = $this->open('report-voided-order');
        $steps = $this->steps($task);

        $this->assertCount(2, $this->sendApi('POST', $this->uri($task, '/complete'))->assertStatus(422)->json('missing'));
        $this->sendApi('POST', $this->uri($task, "/steps/{$steps['order_id']}"), ['value' => '00123'])->assertOk()->assertJsonPath('task.steps.0.result.value_text', '00123');
        $this->sendApi('POST', $this->uri($task, "/steps/{$steps['why']}"), ['value' => 'Wrong order'])->assertOk();
        $this->sendApi('POST', $this->uri($task, '/complete'))->assertOk();
    }

    public function test_every_screen_but_the_drive_through_needs_a_screenshot_or_a_note(): void
    {
        $task = $this->open('opening-screens-check');
        $step = $this->steps($task)['all_screens'];
        $uri = $this->uri($task, "/steps/{$step}");

        $this->getApi($this->uri($task))->assertOk()->assertJsonPath('steps.0.screens', [
            ['room' => 'store-12-making', 'name' => 'Making'], ['room' => 'store-12-register', 'name' => 'Register'],
        ]);
        $this->assertSame(['proof'], $this->sendApi('POST', $this->uri($task, '/complete'))->assertStatus(422)->json('missing.0.needs'));

        $this->uploadApi($uri, ['proofs' => [$this->proofFile()], 'proof_kinds' => ['camera'], 'proof_tiles' => ['store-12-making']])->assertOk();
        $this->assertSame(['note'], $this->sendApi('POST', $this->uri($task, '/complete'))->assertStatus(422)->json('missing.0.needs'));

        $this->uploadApi($uri, ['note' => 'Register monitor is broken'])->assertOk();
        $this->sendApi('POST', $this->uri($task, '/complete'))->assertOk();
    }

    public function test_all_screenshots_need_no_note(): void
    {
        $task = $this->open('opening-screens-check');
        $step = $this->steps($task)['all_screens'];

        $this->uploadApi($this->uri($task, "/steps/{$step}"), [
            'proofs' => [$this->proofFile('a.png'), $this->proofFile('b.png')],
            'proof_kinds' => ['camera', 'camera'],
            'proof_tiles' => ['store-12-making', 'store-12-register'],
        ])->assertOk();
        $this->sendApi('POST', $this->uri($task, '/complete'))->assertOk();
    }

    public function test_one_screenshot_is_enough_when_the_screens_cannot_be_read(): void
    {
        config(['services.screens.base_url' => '']);
        $task = $this->open('opening-screens-check');
        $step = $this->steps($task)['all_screens'];

        $this->uploadApi($this->uri($task, "/steps/{$step}"), ['proofs' => [$this->proofFile()], 'proof_kinds' => ['camera'], 'proof_tiles' => ['any']])->assertOk();
        $this->sendApi('POST', $this->uri($task, '/complete'))->assertOk();
    }
}
