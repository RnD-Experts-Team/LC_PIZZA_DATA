<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\TaskStep;
use App\Models\PerfectDay\TaskStepChoice;
use App\Models\PerfectDay\TaskStepResult;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\PerfectDay\TaskTrigger;

class ApiTemplatesTest extends ApiTestCase
{
    private function body(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Count the register',
            'category' => 'cash',
            'description' => 'Morning count',
            'tip' => 'Two people',
            'fill_mode' => 'each_manager',
            'roles' => ['Store Manager', 'Shift Leader', 'Store Manager'],
            'steps' => [
                [
                    'title' => 'Count the float',
                    'answer_type' => 'money',
                    'answer_required' => true,
                    'proof_type' => 'camera',
                    'proof_required' => true,
                    'camera_tile' => 'register',
                    'check_type' => 'equals_setting',
                    'check_setting' => 'register_float',
                ],
                [
                    'slug' => 'who-called',
                    'title' => 'Who called?',
                    'answer_type' => 'choice',
                    'proof_type' => 'none',
                    'choices' => [
                        ['label' => 'Call off', 'action' => 'operations_call_off'],
                        ['label' => 'No show', 'action' => 'operations_no_show', 'follow_up_template_id' => null, 'follow_up_due_minutes' => 30],
                    ],
                ],
            ],
        ];
    }

    public function test_create_with_nested_steps_and_choices_returns_the_detail_shape(): void
    {
        $response = $this->sendApi('POST', 'task-templates', $this->body())->assertCreated();

        $json = $response->json();
        $this->assertSame('count-the-register', $json['slug']);
        $this->assertSame(['Store Manager', 'Shift Leader'], $json['roles']);
        $this->assertTrue($json['is_active']);
        $this->assertNull($json['deleted_at']);
        $this->assertSame([], $json['help']);
        $this->assertSame([1, 2], array_column($json['steps'], 'position'));
        $this->assertSame(['count-the-float', 'who-called'], array_column($json['steps'], 'slug'));
        $this->assertSame('register_float', $json['steps'][0]['check_setting']);
        $this->assertTrue($json['steps'][0]['proof_required']);
        $this->assertSame([], $json['steps'][0]['help']);
        $this->assertSame(['Call off', 'No show'], array_column($json['steps'][1]['choices'], 'label'));
        $this->assertSame(30, $json['steps'][1]['choices'][1]['follow_up_due_minutes']);
        $this->assertSame([1, 2], array_column($json['steps'][1]['choices'], 'position'));

        $this->getApi('task-templates/'.$json['id'])->assertOk()->assertJson($json);
    }

    public function test_create_validates_the_enum_like_values(): void
    {
        $bad = $this->body(['category' => 'nope', 'fill_mode' => 'everyone']);
        $bad['steps'][0]['answer_type'] = 'file';
        $bad['steps'][0]['proof_type'] = 'drone';
        $bad['steps'][0]['camera_tile'] = 'roof';
        $bad['steps'][1]['choices'][0]['action'] = 'fire_them';

        $this->sendApi('POST', 'task-templates', $bad)->assertStatus(422)->assertJsonValidationErrors([
            'category', 'fill_mode', 'steps.0.answer_type', 'steps.0.proof_type', 'steps.0.camera_tile', 'steps.1.choices.0.action',
        ]);

        $noSetting = $this->body();
        unset($noSetting['steps'][0]['check_setting']);
        $this->sendApi('POST', 'task-templates', $noSetting)->assertStatus(422)->assertJsonValidationErrors('steps.0.check_setting');

        $this->assertSame(0, TaskTemplate::count());
    }

    public function test_slugs_are_unique_and_generated_when_missing(): void
    {
        $this->sendApi('POST', 'task-templates', $this->body())->assertCreated()->assertJsonPath('slug', 'count-the-register');
        $this->sendApi('POST', 'task-templates', $this->body())->assertCreated()->assertJsonPath('slug', 'count-the-register-2');
        $this->sendApi('POST', 'task-templates', $this->body(['slug' => 'count-the-register']))
            ->assertStatus(422)->assertJsonValidationErrors('slug');
    }

    public function test_two_steps_with_the_same_title_get_different_slugs(): void
    {
        $body = $this->body();
        $body['steps'] = [
            ['title' => 'Check', 'answer_type' => 'boolean', 'proof_type' => 'none'],
            ['title' => 'Check', 'answer_type' => 'boolean', 'proof_type' => 'none'],
        ];

        $json = $this->sendApi('POST', 'task-templates', $body)->assertCreated()->json();

        $this->assertSame(['check', 'check-2'], array_column($json['steps'], 'slug'));
    }

    public function test_update_syncs_steps_and_choices_by_id_and_deletes_what_is_not_sent(): void
    {
        $id = $this->sendApi('POST', 'task-templates', $this->body())->json('id');
        $created = $this->getApi('task-templates/'.$id)->json();
        [$float, $who] = $created['steps'];
        [$callOff] = $who['choices'];

        $update = $this->body([
            'name' => 'Count the till',
            'is_active' => false,
            'roles' => ['Store Manager'],
            'steps' => [
                // reordered: the new step first, then the choice step with one choice kept, one renamed in place
                ['title' => 'Open the safe', 'answer_type' => 'boolean', 'proof_type' => 'none'],
                [
                    'id' => $who['id'], 'title' => 'Who called in?', 'answer_type' => 'choice', 'proof_type' => 'none',
                    'choices' => [
                        ['id' => $callOff['id'], 'label' => 'Called off', 'action' => 'operations_call_off'],
                        ['label' => 'Late'],
                    ],
                ],
            ],
        ]);

        $json = $this->sendApi('PUT', 'task-templates/'.$id, $update)->assertOk()->json();

        $this->assertSame('Count the till', $json['name']);
        $this->assertSame('count-the-register', $json['slug']);
        $this->assertFalse($json['is_active']);
        $this->assertSame(['Store Manager'], $json['roles']);
        $this->assertSame(['Open the safe', 'Who called in?'], array_column($json['steps'], 'title'));
        $this->assertSame([1, 2], array_column($json['steps'], 'position'));
        $this->assertSame($who['id'], $json['steps'][1]['id']);
        $this->assertSame('who-called', $json['steps'][1]['slug']);
        $this->assertSame(['Called off', 'Late'], array_column($json['steps'][1]['choices'], 'label'));
        $this->assertSame($callOff['id'], $json['steps'][1]['choices'][0]['id']);
        $this->assertNull(TaskStep::find($float['id']));
        $this->assertSame(2, TaskStep::where('template_id', $id)->count());
        $this->assertSame(2, TaskStepChoice::where('step_id', $who['id'])->count());
    }

    public function test_update_without_the_steps_or_roles_keys_leaves_them_alone(): void
    {
        $id = $this->sendApi('POST', 'task-templates', $this->body())->json('id');
        $body = $this->body(['name' => 'Renamed']);
        unset($body['steps'], $body['roles']);

        $json = $this->sendApi('PUT', 'task-templates/'.$id, $body)->assertOk()->json();

        $this->assertSame('Renamed', $json['name']);
        $this->assertCount(2, $json['steps']);
        $this->assertSame(['Store Manager', 'Shift Leader'], $json['roles']);

        $this->sendApi('PUT', 'task-templates/'.$id, $this->body(['steps' => [], 'roles' => []]))->assertOk()
            ->assertJsonPath('steps', [])->assertJsonPath('roles', []);
    }

    public function test_a_step_with_results_cannot_be_deleted_and_nothing_changes(): void
    {
        $id = $this->sendApi('POST', 'task-templates', $this->body())->json('id');
        $created = $this->getApi('task-templates/'.$id)->json();
        [$float, $who] = $created['steps'];
        $instance = $this->makeInstance(TaskTemplate::findOrFail($id));
        TaskStepResult::create(['instance_id' => $instance->id, 'step_id' => $float['id'], 'user_id' => 9, 'value_number' => 50]);

        $update = $this->body([
            'name' => 'Should not stick',
            'steps' => [['id' => $who['id'], 'title' => $who['title'], 'answer_type' => 'choice', 'proof_type' => 'none']],
        ]);

        $this->sendApi('PUT', 'task-templates/'.$id, $update)
            ->assertStatus(422)->assertJsonValidationErrors('steps');

        $this->assertSame('Count the register', TaskTemplate::find($id)->name);
        $this->assertNotNull(TaskStep::find($float['id']));
        $this->assertSame(2, TaskStep::where('template_id', $id)->count());
        // The step that has results can still be edited when it is kept.
        $keep = $this->body([
            'steps' => [
                ['id' => $float['id'], 'title' => 'Count the float again', 'answer_type' => 'money', 'proof_type' => 'camera'],
                ['id' => $who['id'], 'title' => $who['title'], 'answer_type' => 'choice', 'proof_type' => 'none'],
            ],
        ]);
        $this->sendApi('PUT', 'task-templates/'.$id, $keep)->assertOk()->assertJsonPath('steps.0.title', 'Count the float again');
    }

    public function test_a_choice_that_was_answered_cannot_be_deleted(): void
    {
        $id = $this->sendApi('POST', 'task-templates', $this->body())->json('id');
        [, $who] = $this->getApi('task-templates/'.$id)->json('steps');
        $instance = $this->makeInstance(TaskTemplate::findOrFail($id));
        TaskStepResult::create(['instance_id' => $instance->id, 'step_id' => $who['id'], 'user_id' => 9, 'choice_id' => $who['choices'][0]['id']]);

        $update = $this->body([
            'steps' => [
                ['id' => $who['id'] - 1, 'title' => 'Count the float', 'answer_type' => 'money', 'proof_type' => 'none'],
                ['id' => $who['id'], 'title' => $who['title'], 'answer_type' => 'choice', 'proof_type' => 'none', 'choices' => [['id' => $who['choices'][1]['id'], 'label' => 'No show']]],
            ],
        ]);

        $this->sendApi('PUT', 'task-templates/'.$id, $update)->assertStatus(422)->assertJsonValidationErrors('steps.1.choices');
        $this->assertSame(2, TaskStepChoice::where('step_id', $who['id'])->count());
    }

    public function test_a_step_or_choice_of_another_template_cannot_be_claimed(): void
    {
        $a = $this->sendApi('POST', 'task-templates', $this->body())->json();
        $b = $this->sendApi('POST', 'task-templates', $this->body())->json();

        $update = $this->body(['steps' => [['id' => $b['steps'][0]['id'], 'title' => 'x', 'answer_type' => 'none', 'proof_type' => 'none']]]);

        $this->sendApi('PUT', 'task-templates/'.$a['id'], $update)->assertStatus(422)->assertJsonValidationErrors('steps.0.id');
    }

    public function test_follow_up_template_of_a_choice_must_exist(): void
    {
        $body = $this->body();
        $body['steps'][1]['choices'][0]['follow_up_template_id'] = 9999;

        $this->sendApi('POST', 'task-templates', $body)->assertStatus(422)->assertJsonValidationErrors('steps.1.choices.0.follow_up_template_id');

        $other = $this->template();
        $body['steps'][1]['choices'][0]['follow_up_template_id'] = $other->id;
        $this->sendApi('POST', 'task-templates', $body)->assertCreated()
            ->assertJsonPath('steps.1.choices.0.follow_up_template_id', $other->id);
    }

    public function test_index_lists_templates_with_counts_in_a_data_envelope(): void
    {
        $a = $this->sendApi('POST', 'task-templates', $this->body(['name' => 'A first', 'category' => 'store']))->json('id');
        $b = $this->template(['name' => 'B second', 'sort_order' => 5]);
        $gone = $this->template(['name' => 'C archived', 'sort_order' => 9]);
        $gone->delete();

        foreach ([self::STORE, self::OTHER_STORE] as $store) {
            TaskTrigger::factory()->create(['template_id' => $a, 'store_id' => $store]);
        }
        // Two triggers at one store count once; inactive ones and other templates' do not count.
        TaskTrigger::factory()->create(['template_id' => $a, 'store_id' => self::STORE, 'type' => 'store_open']);
        TaskTrigger::factory()->create(['template_id' => $a, 'store_id' => '03795-00500', 'is_active' => false]);
        TaskTrigger::factory()->create(['template_id' => $b->id, 'store_id' => self::STORE]);

        $json = $this->getApi('task-templates')->assertOk()->json();

        $this->assertSame(['data'], array_keys($json));
        $this->assertSame(['A first', 'B second'], array_column($json['data'], 'name'));
        $first = $json['data'][0];
        $this->assertSame(['Store Manager', 'Shift Leader'], $first['roles']);
        $this->assertSame(2, $first['steps_count']);
        $this->assertSame(2, $first['stores_count']);
        $this->assertNull($first['deleted_at']);
        $this->assertSame(0, $json['data'][1]['steps_count']);
        $this->assertSame(1, $json['data'][1]['stores_count']);
        foreach (['id', 'name', 'slug', 'category', 'description', 'tip', 'fill_mode', 'is_active', 'sort_order'] as $field) {
            $this->assertArrayHasKey($field, $first);
        }
        $this->assertArrayNotHasKey('steps', $first);

        $with = $this->getApi('task-templates?with_trashed=1')->assertOk()->json('data');
        $this->assertSame(['A first', 'B second', 'C archived'], array_column($with, 'name'));
        $this->assertNotNull($with[2]['deleted_at']);
    }

    public function test_delete_archives_and_restore_brings_it_back_without_touching_instances(): void
    {
        $template = $this->template();
        $task = $this->makeInstance($template);

        $this->sendApi('DELETE', 'task-templates/'.$template->id)->assertOk();
        $this->assertSoftDeleted($template);
        $this->assertNotNull($task->fresh());
        $this->sendApi('PUT', 'task-templates/'.$template->id, $this->body())->assertNotFound();

        // An archived template is still readable, and its task still shows in the store list.
        $this->getApi('task-templates/'.$template->id)->assertOk()->assertJsonPath('deleted_at', '2026-12-04T03:00:00Z');
        $this->getApi('stores/'.self::STORE.'/tasks')->assertOk()->assertJsonCount(1, 'tasks');

        $this->sendApi('PATCH', 'task-templates/'.$template->id.'/restore')->assertOk()->assertJsonPath('deleted_at', null);
        $this->assertNotSoftDeleted($template);

        $this->sendApi('PATCH', 'task-templates/'.$template->id.'/restore')->assertNotFound();
        $this->getApi('task-templates/9999')->assertNotFound();
    }

    public function test_create_needs_at_least_one_role_when_roles_are_sent(): void
    {
        $this->sendApi('POST', 'task-templates', $this->body(['roles' => []]))
            ->assertStatus(422)->assertJsonValidationErrors('roles');

        $body = $this->body();
        unset($body['roles']);
        $this->sendApi('POST', 'task-templates', $body)->assertCreated();
    }

    public function test_update_does_not_accept_a_null_or_empty_slug_but_may_leave_it_out(): void
    {
        $id = $this->sendApi('POST', 'task-templates', $this->body())->json('id');

        $this->sendApi('PUT', 'task-templates/'.$id, $this->body(['slug' => null]))->assertStatus(422)->assertJsonValidationErrors('slug');
        $this->sendApi('PUT', 'task-templates/'.$id, $this->body(['slug' => '']))->assertStatus(422)->assertJsonValidationErrors('slug');

        $this->sendApi('PUT', 'task-templates/'.$id, $this->body())->assertOk()->assertJsonPath('slug', 'count-the-register');
        $this->sendApi('PUT', 'task-templates/'.$id, $this->body(['slug' => 'the-register']))->assertOk()->assertJsonPath('slug', 'the-register');
    }

    public function test_swapping_step_slugs_in_one_save_works(): void
    {
        $id = $this->sendApi('POST', 'task-templates', $this->body())->json('id');
        [$float, $who] = $this->getApi('task-templates/'.$id)->json('steps');

        $swapped = $this->sendApi('PUT', 'task-templates/'.$id, $this->body(['steps' => [
            ['id' => $float['id'], 'slug' => $who['slug'], 'title' => $float['title'], 'answer_type' => 'money', 'proof_type' => 'none'],
            ['id' => $who['id'], 'slug' => $float['slug'], 'title' => $who['title'], 'answer_type' => 'text', 'proof_type' => 'none'],
            // A new step may take a slug the save frees up.
            ['slug' => 'brand-new', 'title' => 'New', 'answer_type' => 'none', 'proof_type' => 'none'],
        ]]))->assertOk();

        $this->assertSame([$who['slug'], $float['slug'], 'brand-new'], array_column($swapped->json('steps'), 'slug'));
        $this->assertSame($float['id'], $swapped->json('steps.0.id'));
        $this->assertSame(0, TaskStep::where('slug', 'like', '~tmp%')->count());
    }

    public function test_the_icon_is_one_of_the_known_names_or_null_and_comes_back_everywhere(): void
    {
        $this->assertCount(32, TaskTemplate::ICONS);

        $created = $this->sendApi('POST', 'task-templates', $this->body(['icon' => 'wrench']))->assertCreated()->assertJsonPath('icon', 'wrench');
        $id = $created->json('id');

        $this->getApi('task-templates/'.$id)->assertOk()->assertJsonPath('icon', 'wrench');
        $this->assertSame('wrench', $this->getApi('task-templates')->json('data.0.icon'));

        $this->sendApi('PUT', 'task-templates/'.$id, $this->body(['icon' => 'camera']))->assertOk()->assertJsonPath('icon', 'camera');
        // Left out on an update keeps it; null clears it.
        $this->sendApi('PUT', 'task-templates/'.$id, collect($this->body())->except('icon')->all())->assertOk()->assertJsonPath('icon', 'camera');
        $this->sendApi('PUT', 'task-templates/'.$id, $this->body(['icon' => null]))->assertOk()->assertJsonPath('icon', null);

        foreach (['smiley', 'Wrench'] as $bad) {
            $this->sendApi('POST', 'task-templates', $this->body(['name' => 'Other', 'icon' => $bad]))->assertStatus(422)->assertJsonValidationErrors('icon');
        }
        $this->sendApi('PUT', 'task-templates/'.$id, $this->body(['icon' => 'smiley']))->assertStatus(422)->assertJsonValidationErrors('icon');
        $this->assertNull(TaskTemplate::find($id)->icon);
    }
}
