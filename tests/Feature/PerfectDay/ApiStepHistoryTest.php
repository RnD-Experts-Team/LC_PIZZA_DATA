<?php

namespace Tests\Feature\PerfectDay;

/** Every saved version of a step's answer, and the `changes` count on each step. */
class ApiStepHistoryTest extends ApiTestCase
{
    private function uri(int $instance, string $suffix = ''): string
    {
        return 'stores/'.self::STORE."/tasks/{$instance}".$suffix;
    }

    public function test_history_lists_the_versions_newest_first_and_steps_count_their_changes(): void
    {
        $t = $this->template();
        $money = $this->step($t, ['position' => 1, 'answer_type' => 'money', 'proof_type' => 'photo']);
        $other = $this->step($t, ['position' => 2, 'answer_type' => 'text']);
        $task = $this->makeInstance($t);

        $this->uploadApi($this->uri($task->id, "/steps/{$money->id}"), ['value' => '100', 'proofs' => [$this->proofFile()]])->assertOk();
        $this->uploadApi($this->uri($task->id, "/steps/{$money->id}"), ['value' => '120', 'keep_proof_ids' => []])->assertOk();
        $saved = $this->uploadApi($this->uri($task->id, "/steps/{$money->id}"), ['value' => '125'])->assertOk();
        $this->uploadApi($this->uri($task->id, "/steps/{$other->id}"), ['value' => 'fine'])->assertOk();

        $steps = $saved->json('task.steps');
        $this->assertSame(2, $steps[0]['changes']);
        $this->assertSame(0, $this->getApi($this->uri($task->id))->json('steps.1.changes'));

        $versions = $this->getApi($this->uri($task->id, "/steps/{$money->id}/history"))->assertOk()->json('versions');

        $this->assertCount(3, $versions);
        $this->assertEquals([125.0, 120.0, 100.0], array_column($versions, 'value_number'));
        $this->assertSame([false, true, true], array_column($versions, 'is_mistaken'));
        $this->assertNull($versions[0]['superseded_at']);
        $this->assertSame('2026-12-04T03:00:00Z', $versions[1]['superseded_at']);
        $this->assertSame([$versions[1]['id'], $versions[2]['id'], null], array_column($versions, 'corrected_from_id'));
        $this->assertSame('Dana Whitfield', $versions[0]['user']['name']);

        // The oldest version keeps its proof, the newest has none (it was not carried over).
        $this->assertCount(1, $versions[2]['proofs']);
        $this->assertSame([], $versions[0]['proofs']);
        $this->assertArrayHasKey('attachments', $versions[0]);
    }

    public function test_a_step_never_saved_has_no_versions_and_saving_the_same_answer_adds_none(): void
    {
        $t = $this->template();
        $step = $this->step($t, ['answer_type' => 'text']);
        $task = $this->makeInstance($t);

        $this->getApi($this->uri($task->id, "/steps/{$step->id}/history"))->assertOk()->assertExactJson(['versions' => []]);

        $this->uploadApi($this->uri($task->id, "/steps/{$step->id}"), ['value' => 'same'])->assertOk();
        $this->uploadApi($this->uri($task->id, "/steps/{$step->id}"), ['value' => 'same'])->assertOk()->assertJsonPath('task.steps.0.changes', 0);

        $this->assertCount(1, $this->getApi($this->uri($task->id, "/steps/{$step->id}/history"))->json('versions'));
    }

    public function test_history_of_a_step_of_another_template_or_another_managers_task_is_a_404(): void
    {
        $t = $this->template(['fill_mode' => 'each_manager']);
        $foreign = $this->step($this->template(), ['answer_type' => 'text']);
        $own = $this->step($t, ['answer_type' => 'text']);
        $mine = $this->makeInstance($t, ['occurrence_key' => 'a', 'assignee_key' => 9, 'assigned_user_id' => 9]);
        $theirs = $this->makeInstance($t, ['occurrence_key' => 'b', 'assignee_key' => 10, 'assigned_user_id' => 10]);
        $this->otherUser();

        $this->getApi($this->uri($mine->id, "/steps/{$foreign->id}/history"))->assertNotFound();
        $this->getApi($this->uri($theirs->id, "/steps/{$own->id}/history"))->assertNotFound();
        $this->getApi($this->uri($mine->id, "/steps/{$own->id}/history"))->assertOk();
    }

    public function test_an_overseer_or_a_review_all_holder_reads_another_managers_history(): void
    {
        $t = $this->template(['fill_mode' => 'each_manager']);
        $step = $this->step($t, ['answer_type' => 'text']);
        $theirs = $this->makeInstance($t, ['occurrence_key' => 'b', 'assignee_key' => 10, 'assigned_user_id' => 10]);
        $this->otherUser();
        \App\Models\PerfectDay\TaskTemplateOverseerRole::create(['template_id' => $t->id, 'role_name' => 'Area Coach']);
        $uri = $this->uri($theirs->id, "/steps/{$step->id}/history");

        $this->getApi($uri)->assertNotFound();

        $this->giveRole('Area Coach');
        $this->getApi($uri)->assertOk();
        $this->getApi($this->uri($theirs->id))->assertOk();

        // A role held at another store does not reach this one.
        \Illuminate\Support\Facades\DB::table('user_store_roles')->delete();
        $this->giveRole('Area Coach', self::OTHER_STORE);
        $this->getApi($uri)->assertNotFound();

        $this->tokenPermissions = ['review all tasks'];
        $this->getApi($uri)->assertOk();
    }

    public function test_adding_only_a_photo_or_a_note_to_the_same_answer_is_not_a_change(): void
    {
        $t = $this->template();
        $money = $this->step($t, ['answer_type' => 'money', 'proof_type' => 'photo']);
        $task = $this->makeInstance($t);
        $uri = $this->uri($task->id, "/steps/{$money->id}");

        $this->uploadApi($uri, ['value' => '100'])->assertOk()->assertJsonPath('task.steps.0.changes', 0);

        // The same answer with a photo added: a new saved version, but not a "Changed".
        $withPhoto = $this->uploadApi($uri, ['value' => '100', 'proofs' => [$this->proofFile()]])->assertOk();
        $withPhoto->assertJsonPath('task.steps.0.changes', 0);
        $proofId = $withPhoto->json('task.steps.0.result.proofs.0.id');

        // The same answer with a note added, the photo kept.
        $this->uploadApi($uri, ['value' => '100', 'note' => 'counted twice', 'keep_proof_ids' => [$proofId]])->assertOk()->assertJsonPath('task.steps.0.changes', 0);

        $this->assertCount(3, $this->getApi($this->uri($task->id, "/steps/{$money->id}/history"))->json('versions'));

        // A different answer is a change, however many photos and notes came before.
        $this->uploadApi($uri, ['value' => '90', 'note' => 'counted twice', 'keep_proof_ids' => [$proofId]])->assertOk()->assertJsonPath('task.steps.0.changes', 1);
        $this->getApi($this->uri($task->id))->assertJsonPath('steps.0.changes', 1);
    }
}
