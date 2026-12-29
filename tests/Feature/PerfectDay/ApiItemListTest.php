<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskResultItem;
use App\Models\PerfectDay\TaskStep;
use App\Models\PerfectDay\TaskStepItem;
use App\Models\PerfectDay\TaskTemplate;
use App\Services\DoughSauce\DoughSaucePlanService;
use Illuminate\Support\Facades\DB;

/** Item lists, date answers, the percent-of-target check and exceptions that stay open. */
class ApiItemListTest extends ApiTestCase
{
    private function uri(TaskInstance $task, string $suffix = ''): string
    {
        return 'stores/'.self::STORE.'/tasks/'.$task->id.$suffix;
    }

    private function exceptionTemplate(): TaskTemplate
    {
        $template = $this->template(['name' => 'Resolve the exception', 'stays_open' => true]);
        $this->step($template, ['title' => 'What did you do?', 'answer_type' => 'text', 'answer_required' => true, 'proof_type' => 'none']);

        return $template;
    }

    private function exceptions(TaskTemplate $template): \Illuminate\Support\Collection
    {
        return TaskInstance::query()->where('template_id', $template->id)->orderBy('id')->get();
    }

    private function listStep(TaskTemplate $template, array $attributes = []): TaskStep
    {
        return $this->step($template, $attributes + [
            'title' => 'Warnings recounted',
            'answer_type' => 'item_list',
            'answer_required' => true,
            'proof_type' => 'none',
            'item_source' => 'fixed',
            'item_value_label' => 'Initial',
            'item_second_label' => 'Recount',
            'item_flag_rule' => 'second_differs',
        ]);
    }

    public function test_a_fixed_list_shows_its_rows_needs_every_value_and_copies_them_on_save(): void
    {
        $template = $this->template(['name' => 'Inventory count']);
        $step = $this->listStep($template);
        $cheese = TaskStepItem::query()->create(['step_id' => $step->id, 'position' => 1, 'label' => 'Cheese', 'unit' => 'lb']);
        $sauce = TaskStepItem::query()->create(['step_id' => $step->id, 'position' => 2, 'label' => 'Sauce', 'unit' => 'can']);
        $task = $this->makeInstance($template);

        $shown = $this->getApi($this->uri($task))->assertOk()->json('steps.0');
        $this->assertSame(['item_list', 'fixed', 'Initial', 'Recount', 'second_differs'], [$shown['answer_type'], $shown['item_source'], $shown['item_value_label'], $shown['item_second_label'], $shown['item_flag_rule']]);
        $this->assertSame([[$cheese->id, 'Cheese', 'lb'], [$sauce->id, 'Sauce', 'can']], array_map(fn ($r) => [$r['step_item_id'], $r['label'], $r['unit']], $shown['items']));

        // Only one of the two rows: not done yet.
        $this->sendApi('POST', $this->uri($task, '/steps/'.$step->id), ['items' => [['step_item_id' => $cheese->id, 'value' => 10, 'second_value' => 10]]])->assertOk();
        $this->sendApi('POST', $this->uri($task, '/complete'))->assertStatus(422)->assertJsonPath('missing.0.needs', ['answer']);

        $saved = $this->sendApi('POST', $this->uri($task, '/steps/'.$step->id), ['items' => [
            ['step_item_id' => $cheese->id, 'value' => 10, 'second_value' => 10],
            ['step_item_id' => $sauce->id, 'value' => 4, 'second_value' => 4, 'note' => 'ok'],
        ]])->assertOk()->json('task.steps.0.result.items');
        $this->assertEquals([['Cheese', 'lb', 10, 10, false], ['Sauce', 'can', 4, 4, false]], array_map(fn ($r) => [$r['label'], $r['unit'], $r['value'], $r['second_value'], $r['flagged']], $saved));

        // A row the step does not ask for, or the same row twice, is refused.
        $this->sendApi('POST', $this->uri($task, '/steps/'.$step->id), ['items' => [['step_item_id' => 999999, 'value' => 1]]])->assertStatus(422);
        $this->sendApi('POST', $this->uri($task, '/steps/'.$step->id), ['items' => [['step_item_id' => $cheese->id, 'value' => 1], ['step_item_id' => $cheese->id, 'value' => 2]]])->assertStatus(422);

        $this->sendApi('POST', $this->uri($task, '/complete'))->assertOk()->assertJsonPath('status', 'done');

        // Renaming the list later does not change what the answer recorded.
        $cheese->update(['label' => 'Mozzarella']);
        $this->assertSame('Cheese', TaskResultItem::query()->where('step_item_id', $cheese->id)->value('label'));
    }

    public function test_saving_the_same_list_again_keeps_the_version_and_a_change_supersedes_it(): void
    {
        $template = $this->template();
        $step = $this->listStep($template, ['item_flag_rule' => null]);
        $row = TaskStepItem::query()->create(['step_id' => $step->id, 'position' => 1, 'label' => 'Cheese']);
        $task = $this->makeInstance($template);
        $send = fn ($value) => $this->sendApi('POST', $this->uri($task, '/steps/'.$step->id), ['items' => [['step_item_id' => $row->id, 'value' => $value]]])->assertOk();

        $first = $send(3)->json('task.steps.0.result.id');
        $this->assertSame($first, $send(3)->json('task.steps.0.result.id'));

        $second = $send(4)->json('task.steps.0.result');
        $this->assertNotSame($first, $second['id']);
        $this->assertEquals(4, $second['items'][0]['value']);
        // The replaced version keeps its own rows.
        $this->assertSame(3.0, (float) TaskResultItem::query()->where('result_id', $first)->value('value'));

        // Saving only a note keeps the rows.
        $noted = $this->sendApi('POST', $this->uri($task, '/steps/'.$step->id), ['note' => 'checked twice'])->assertOk()->json('task.steps.0.result');
        $this->assertEquals(4, $noted['items'][0]['value']);
        $this->assertSame(1, $this->getApi($this->uri($task))->json('steps.0.changes'));
    }

    public function test_a_flagged_row_opens_an_exception_that_stays_open_until_the_row_is_resolved(): void
    {
        $exception = $this->exceptionTemplate();
        $template = $this->template(['name' => 'Inventory count']);
        $step = $this->listStep($template, ['item_source' => 'free', 'exception_template_id' => $exception->id]);
        $task = $this->makeInstance($template);
        $save = fn (array $items) => $this->sendApi('POST', $this->uri($task, '/steps/'.$step->id), ['items' => $items]);

        // A free row needs a name.
        $save([['value' => 3]])->assertStatus(422)->assertJsonValidationErrors('items.0.label');

        $flagged = $save([['label' => 'Pepperoni', 'value' => 12, 'second_value' => 9]])->assertOk()->json('task.steps.0.result.items.0');
        $this->assertTrue($flagged['flagged']);

        $open = $this->exceptions($exception)->sole();
        $this->assertSame(['open', 'follow_up', $task->id], [$open->status, $open->source_type, $open->parent_instance_id]);
        $this->assertSame('Warnings recounted: Pepperoni', $open->note);
        // Overdue from its due time until someone resolves it.
        $this->assertTrue($open->late_at->equalTo($open->due_at));

        // The same flag saved again does not open a second one.
        $save([['label' => 'Pepperoni', 'value' => 12, 'second_value' => 9, 'note' => 'counting again']])->assertOk();
        $this->assertCount(1, $this->exceptions($exception));

        // Confirmed: no flag, the open exception is cancelled.
        $save([['label' => 'Pepperoni', 'value' => 12, 'second_value' => 9, 'resolved' => true]])->assertOk();
        $this->assertSame('cancelled', $this->exceptions($exception)->sole()->status);

        // Flagged again: the same exception comes back.
        $save([['label' => 'Pepperoni', 'value' => 12, 'second_value' => 8]])->assertOk();
        $this->assertSame('open', $this->exceptions($exception)->sole()->status);

        // An exception is never marked missed by the generator.
        $this->exceptions($exception)->sole()->update(['due_at' => now()->subDays(3), 'late_at' => now()->subDays(3)]);
        $this->assertTrue($exception->fresh()->stays_open);
    }

    public function test_a_date_answer_is_stored_checked_and_required(): void
    {
        $template = $this->template();
        $step = $this->step($template, ['title' => 'Received on', 'answer_type' => 'date', 'answer_required' => true, 'proof_type' => 'none']);
        $task = $this->makeInstance($template);

        $this->sendApi('POST', $this->uri($task, '/complete'))->assertStatus(422);
        $this->sendApi('POST', $this->uri($task, '/steps/'.$step->id), ['value' => '2026-13-40'])->assertStatus(422)->assertJsonValidationErrors('value');

        $this->sendApi('POST', $this->uri($task, '/steps/'.$step->id), ['value' => '2026-12-02'])
            ->assertOk()
            ->assertJsonPath('task.steps.0.result.value_date', '2026-12-02');

        $this->sendApi('POST', $this->uri($task, '/complete'))->assertOk();
    }

    // ─── percent of target (pressed dough before noon) ────────────────

    private function pressedDough(?float $eighteens): array
    {
        $this->artisan('migrate', ['--path' => database_path('migrations/2026_10_01_000001_create_dough_sauce_ingredients_table.php'), '--realpath' => true, '--force' => true]);
        DB::table('dough_sauce_ingredients')->insert([
            ['key' => 'dough_10oz', 'name' => '10 oz dough', 'unit' => 'balls', 'divisor' => 1, 'sort_order' => 1, 'active' => true],
            ['key' => 'dough_18oz', 'name' => '18 oz dough', 'unit' => 'balls', 'divisor' => 1, 'sort_order' => 2, 'active' => true],
            ['key' => 'sauce', 'name' => 'Sauce', 'unit' => 'containers', 'divisor' => 80, 'sort_order' => 3, 'active' => true],
        ]);
        $this->mock(DoughSaucePlanService::class, fn ($mock) => $mock->shouldReceive('projectedUsage')->andReturn(['dough_10oz' => 60.0, 'dough_18oz' => $eighteens, 'sauce' => 4.0]));

        $exception = $this->exceptionTemplate();
        $template = $this->template(['name' => 'Pressed dough by noon']);
        $step = $this->step($template, [
            'title' => 'At least 85% of the pressed dough ready?',
            'answer_type' => 'item_list', 'answer_required' => true, 'proof_type' => 'none',
            'item_source' => 'pressed_dough', 'item_value_label' => 'Ready',
            'check_type' => 'percent_of_target', 'check_percent' => 85,
            'exception_template_id' => $exception->id,
        ]);

        return [$this->makeInstance($template), $step, $exception];
    }

    private function ready(TaskInstance $task, TaskStep $step, float $eighteens, ?string $note = null)
    {
        return $this->sendApi('POST', $this->uri($task, '/steps/'.$step->id), array_filter([
            'items' => [['ref_key' => 'dough_18oz', 'value' => $eighteens]],
            'note' => $note,
        ]));
    }

    public function test_85_percent_before_the_deadline_passes_and_84_fails(): void
    {
        [$task, $step, $exception] = $this->pressedDough(100);

        // One row: the 18 oz dough (never the 10 oz), with the projection as the target.
        $rows = $this->getApi($this->uri($task))->assertOk()->json('steps.0.items');
        $this->assertEquals([['dough_18oz', 100]], array_map(fn ($r) => [$r['ref_key'], $r['expected']], $rows));

        // 84 of 100: fails, a note is required, and it opens the exception.
        $this->ready($task, $step, 84)->assertStatus(422)->assertJsonValidationErrors('note');
        $failed = $this->ready($task, $step, 84, 'oven down')->assertOk()->json('task.steps.0.result');
        $this->assertEquals([false, 84, false], [$failed['check_passed'], $failed['percent'], $failed['target_missing']]);
        $this->assertSame('open', $this->exceptions($exception)->sole()->status);

        // 85 of 100: passes, the exception is cancelled.
        $passed = $this->ready($task, $step, 85)->assertOk()->json('task.steps.0.result');
        $this->assertEquals([true, 85], [$passed['check_passed'], $passed['percent']]);
        $this->assertSame('cancelled', $this->exceptions($exception)->sole()->status);
    }

    public function test_enough_dough_after_the_deadline_does_not_pass(): void
    {
        [$task, $step] = $this->pressedDough(100);
        $task->update(['due_at' => now()->subMinute()]);

        $late = $this->ready($task, $step, 100, 'ready but late')->assertOk()->json('task.steps.0.result');
        $this->assertFalse($late['check_passed']);
        $this->assertEquals(100, $late['percent']);
    }

    public function test_a_missing_target_is_flagged_never_zero_or_a_pass(): void
    {
        [$task, $step, $exception] = $this->pressedDough(null);

        $result = $this->ready($task, $step, 40)->assertOk()->json('task.steps.0.result');
        $this->assertSame([null, null, true], [$result['check_passed'], $result['percent'], $result['target_missing']]);

        $open = $this->exceptions($exception)->sole();
        $this->assertSame('open', $open->status);
        $this->assertSame('At least 85% of the pressed dough ready?: no target to compare with', $open->note);
    }

    public function test_pressed_now_is_asked_for_the_18_oz_only_against_80_percent_of_it(): void
    {
        $this->pressedDough(101);
        $template = $this->template(['name' => 'Product Quality checklist']);
        $step = $this->step($template, [
            'title' => 'Is there enough dough and sauce for today?', 'answer_type' => 'item_list', 'answer_required' => true, 'proof_type' => 'none',
            'item_source' => 'dough_sauce', 'item_value_label' => 'You have now', 'item_second_label' => 'Pressed now', 'item_flag_rule' => 'below_expected',
        ]);
        $task = $this->makeInstance($template);

        $rows = $this->getApi($this->uri($task))->assertOk()->json('steps.0.items');
        $this->assertEquals([['dough_10oz', 60, false, null], ['dough_18oz', 101, true, 81], ['sauce', 4, false, null]], array_map(fn ($r) => [$r['ref_key'], $r['expected'], $r['asks_second'], $r['second_expected']], $rows));

        $save = fn (?int $pressed) => $this->sendApi('POST', $this->uri($task, '/steps/'.$step->id), ['items' => [
            ['ref_key' => 'dough_10oz', 'value' => 60, 'second_value' => 5],
            ['ref_key' => 'dough_18oz', 'value' => 120, 'second_value' => $pressed],
            ['ref_key' => 'sauce', 'value' => 4],
        ]])->assertOk()->json('task.steps.0.result');

        // Not done without it.
        $save(null);
        $this->sendApi('POST', $this->uri($task, '/complete'))->assertStatus(422)->assertJsonPath('missing.0.needs', ['answer']);

        // Below the target: flagged. A number sent for another row is not kept.
        $low = $save(80);
        $this->assertEquals([[null, null, false], [80, 81, true], [null, null, false]], array_map(fn ($r) => [$r['second_value'], $r['second_expected'], $r['flagged']], $low['items']));

        $enough = $save(81);
        $this->assertFalse($enough['items'][1]['flagged']);
        // The same answer again is not a change.
        $this->assertSame($enough['id'], $save(81)['id']);
        $this->sendApi('POST', $this->uri($task, '/complete'))->assertOk();
    }

    // ─── head side ─────────────────────────────────────────────────────

    public function test_the_template_api_round_trips_item_lists_and_exceptions(): void
    {
        $exception = $this->exceptionTemplate();
        $body = [
            'name' => 'Receive the order',
            'category' => 'ordering',
            'fill_mode' => 'store_once',
            'roles' => ['Store Manager'],
            'steps' => [
                ['title' => 'Received on', 'answer_type' => 'date', 'answer_required' => true, 'proof_type' => 'none'],
                [
                    'title' => 'Discrepancies', 'answer_type' => 'item_list', 'proof_type' => 'none',
                    'item_source' => 'fixed', 'item_value_label' => 'Ordered', 'item_second_label' => 'Received',
                    'item_flag_rule' => 'second_differs', 'exception_template_id' => $exception->id,
                    'items' => [['label' => 'Cheese', 'unit' => 'case'], ['label' => 'Boxes']],
                ],
            ],
        ];

        $created = $this->sendApi('POST', 'task-templates', $body)->assertCreated()->json();
        $list = $created['steps'][1];
        $this->assertSame(['fixed', 'Ordered', 'Received', 'second_differs', $exception->id], [$list['item_source'], $list['item_value_label'], $list['item_second_label'], $list['item_flag_rule'], $list['exception_template_id']]);
        $this->assertSame([['Cheese', 'case'], ['Boxes', null]], array_map(fn ($r) => [$r['label'], $r['unit']], $list['items']));
        $this->assertFalse($created['stays_open']);

        // Rows are replaced in order; the exception template is a stays_open one.
        $body['steps'][1]['id'] = $list['id'];
        $body['steps'][0]['id'] = $created['steps'][0]['id'];
        $body['steps'][1]['items'] = [['id' => $list['items'][1]['id'], 'label' => 'Pizza boxes'], ['label' => 'Sauce', 'unit' => 'can']];
        $updated = $this->sendApi('PUT', 'task-templates/'.$created['id'], $body)->assertOk()->json('steps.1.items');
        $this->assertSame([['Pizza boxes', 1], ['Sauce', 2]], array_map(fn ($r) => [$r['label'], $r['position']], $updated));
        $this->assertTrue($this->sendApi('GET', 'task-templates/'.$exception->id)->json('stays_open'));

        // An item list needs a source; a check on a percent needs an item list.
        $bad = $body;
        unset($bad['steps'][1]['item_source']);
        $this->sendApi('PUT', 'task-templates/'.$created['id'], $bad)->assertStatus(422)->assertJsonValidationErrors('steps.1.item_source');
        $bad = $body;
        $bad['steps'][0]['check_type'] = 'percent_of_target';
        $bad['steps'][0]['check_percent'] = 85;
        $this->sendApi('PUT', 'task-templates/'.$created['id'], $bad)->assertStatus(422)->assertJsonValidationErrors('steps.0.check_percent');
    }

    public function test_the_exception_links_owner_and_follow_up_state(): void
    {
        $exception = $this->exceptionTemplate();
        $this->step($exception, ['title' => 'Is it resolved?', 'answer_type' => 'boolean', 'answer_required' => true, 'proof_type' => 'none']);
        $template = $this->template(['name' => 'Inventory count']);
        $step = $this->listStep($template, ['item_source' => 'free', 'exception_template_id' => $exception->id]);
        $task = $this->makeInstance($template);

        // The save says which rows are flagged, why, and that an exception opened.
        $saved = $this->sendApi('POST', $this->uri($task, '/steps/'.$step->id), ['items' => [
            ['label' => 'Pepperoni', 'value' => 12, 'second_value' => 9],
            ['label' => 'Cheese', 'value' => 5, 'second_value' => 5],
        ]])->assertOk();
        $rows = $saved->json('task.steps.0.result.items');
        $this->assertEquals([[true, 'second_differs', -3], [false, null, 0]], array_map(fn ($r) => [$r['flagged'], $r['flag_reason'], $r['difference']], $rows));
        $opened = $this->exceptions($exception)->sole();
        $this->assertSame(['id' => $opened->id, 'status' => 'open'], $saved->json('exception'));

        // The parent counts its open exceptions; the exception knows its parent, step, rows and owner.
        $this->assertSame(1, $this->getApi($this->uri($task))->json('open_exceptions'));
        $shown = $this->getApi('stores/'.self::STORE.'/tasks/'.$opened->id)->assertOk()->json();
        $this->assertSame([$task->id, $step->id, 'Warnings recounted', ['Pepperoni']], [
            $shown['exception']['instance_id'], $shown['exception']['step_id'], $shown['exception']['step_title'],
            array_column($shown['exception']['rows'], 'label'),
        ]);
        $this->assertSame(['open', $this->authUser->id], [$shown['exception']['state'], $shown['exception']['owner']['id']]);
        $this->assertSame($opened->id, collect($this->getApi('stores/'.self::STORE.'/tasks?include_upcoming=1')->json('tasks'))->firstWhere('exception.instance_id', $task->id)['id']);

        // "Resolved? No" is following up, and the exception cannot be marked done until it is Yes.
        [$what, $resolved] = $exception->steps()->orderBy('position')->get()->all();
        $this->sendApi('POST', 'stores/'.self::STORE.'/tasks/'.$opened->id.'/steps/'.$what->id, ['value' => 'Called the supplier'])->assertOk();
        $this->sendApi('POST', 'stores/'.self::STORE.'/tasks/'.$opened->id.'/steps/'.$resolved->id, ['value' => 0])->assertOk();
        $this->assertSame('following_up', $this->getApi('stores/'.self::STORE.'/tasks/'.$opened->id)->json('exception.state'));
        $this->sendApi('POST', 'stores/'.self::STORE.'/tasks/'.$opened->id.'/complete')->assertStatus(422)->assertJsonPath('missing.0.needs', ['resolved']);

        $this->sendApi('POST', 'stores/'.self::STORE.'/tasks/'.$opened->id.'/steps/'.$resolved->id, ['value' => 1])->assertOk();
        $this->sendApi('POST', 'stores/'.self::STORE.'/tasks/'.$opened->id.'/complete')->assertOk();
        $this->assertSame('resolved', $this->getApi('stores/'.self::STORE.'/tasks/'.$opened->id)->json('exception.state'));
        $this->assertSame(0, $this->getApi($this->uri($task))->json('open_exceptions'));
    }

    public function test_the_target_totals_are_computed_by_the_server(): void
    {
        [$task, $step] = $this->pressedDough(100);

        $target = $this->ready($task, $step, 85)->assertOk()->json('task.steps.0.result.target');
        $this->assertEquals([100, 85, 85, 85], [$target['total'], $target['required'], $target['actual'], $target['percent_needed']]);
        $this->assertNotNull($target['checked_at']);
    }
}
