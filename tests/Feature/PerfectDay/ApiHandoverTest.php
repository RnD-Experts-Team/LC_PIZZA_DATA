<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskTemplate;
use Illuminate\Support\Facades\Storage;

/**
 * "Leave a task": a manager leaves a task for the store or one manager; only they change or withdraw it.
 * The frozen now is 2026-12-04 03:00 UTC = 2026-12-03 21:00 in the store (America/Chicago, no hours set).
 */
class ApiHandoverTest extends ApiTestCase
{
    private TaskTemplate $handover;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->handover = $this->template(['slug' => 'handover', 'name' => 'Task left for you', 'category' => 'store', 'fill_mode' => 'store_once']);
        $this->step($this->handover, ['position' => 1, 'slug' => 'done_note', 'title' => 'Anything to tell them back?', 'answer_type' => 'text', 'proof_type' => 'none']);
        $this->step($this->handover, ['position' => 2, 'slug' => 'photo', 'title' => 'Photo', 'answer_type' => 'none', 'proof_type' => 'camera_or_photo']);
    }

    private function leave(array $body = [])
    {
        return $this->uploadApi('stores/'.self::STORE.'/handovers', $body + ['title' => 'Count the safe twice', 'appears_at' => '2026-12-04T03:10:00Z']);
    }

    public function test_a_task_left_for_the_store_shows_with_its_title_details_and_picture_and_is_due_at_the_end_of_the_day(): void
    {
        $response = $this->leave(['details' => 'The bank bag was short yesterday.', 'files' => [$this->proofFile('bag.png')]])
            ->assertCreated()
            ->assertJsonPath('title', 'Count the safe twice')
            ->assertJsonPath('details', 'The bank bag was short yesterday.')
            ->assertJsonPath('left_by.id', $this->authUser->id)
            ->assertJsonPath('left_for', null)
            ->assertJsonPath('template.slug', 'handover')
            ->assertJsonPath('business_date', '2026-12-03')
            ->assertJsonPath('files.0.label', 'bag.png');

        $task = TaskInstance::query()->findOrFail($response->json('id'));
        $this->assertSame(0, $task->assignee_key);
        $this->assertSame('handover', $task->source_type);
        // Due when the store day ends (no hours: local midnight), late 30 minutes after.
        $this->assertSame('2026-12-04 05:59:00', $task->due_at->toDateTimeString());
        $this->assertSame('2026-12-04 06:29:00', $task->late_at->toDateTimeString());
        Storage::disk('public')->assertExists($task->files()->first()->file_path);

        // Everyone at the store sees it once it appears.
        $this->travelTo('2026-12-04 03:15:00');
        $this->actAs($this->otherUser());
        $this->assertSame([$task->id], array_column($this->getApi('stores/'.self::STORE.'/tasks')->assertOk()->json('tasks'), 'id'));
    }

    public function test_a_task_left_for_one_manager_is_theirs_only_and_must_be_someone_at_the_store(): void
    {
        $other = $this->otherUser();
        $this->giveRole('Store Manager', self::OTHER_STORE, $other->id);
        $this->leave(['for_user_id' => $other->id])->assertStatus(422)->assertJsonValidationErrors('for_user_id');

        $this->giveRole('Store Manager', self::STORE, $other->id);
        $id = $this->leave(['for_user_id' => $other->id])->assertCreated()->assertJsonPath('left_for.id', $other->id)->json('id');
        $this->travelTo('2026-12-04 03:15:00');

        $this->assertSame([], $this->getApi('stores/'.self::STORE.'/tasks')->json('tasks'), 'not the leaver\'s to do');
        $this->actAs($other);
        $this->assertSame([$id], array_column($this->getApi('stores/'.self::STORE.'/tasks')->json('tasks'), 'id'));
    }

    public function test_appears_at_must_not_be_in_the_past_and_due_not_before_it(): void
    {
        $this->leave(['appears_at' => '2026-12-04T02:50:00Z'])->assertStatus(422)->assertJsonValidationErrors('appears_at');
        $this->leave(['appears_at' => '2026-12-04T02:57:00Z'])->assertCreated();
        $this->leave(['due_at' => '2026-12-04T03:05:00Z'])->assertStatus(422)->assertJsonValidationErrors('due_at');
        $this->leave(['title' => ''])->assertStatus(422)->assertJsonValidationErrors('title');
        $this->leave(['title' => str_repeat('x', 201)])->assertStatus(422)->assertJsonValidationErrors('title');
    }

    public function test_only_the_one_who_left_it_edits_it_while_it_is_open(): void
    {
        $id = $this->leave()->assertCreated()->json('id');
        $uri = 'stores/'.self::STORE.'/handovers/'.$id;

        $this->sendApi('PATCH', $uri, ['title' => 'Count the safe three times', 'appears_at' => '2026-12-05T15:00:00Z'])
            ->assertOk()
            ->assertJsonPath('title', 'Count the safe three times')
            ->assertJsonPath('business_date', '2026-12-05')
            ->assertJsonPath('appears_at', '2026-12-05T15:00:00Z');

        $this->actAs($this->otherUser());
        $this->sendApi('PATCH', $uri, ['title' => 'Mine now'])->assertForbidden();
        $this->sendApi('DELETE', $uri)->assertForbidden();
        $this->assertSame('Count the safe three times', TaskInstance::query()->find($id)->title);
    }

    public function test_withdrawing_cancels_it_with_the_name_and_a_done_task_cannot_be_withdrawn(): void
    {
        $id = $this->leave()->assertCreated()->json('id');
        $uri = 'stores/'.self::STORE.'/handovers/'.$id;

        $this->sendApi('DELETE', $uri)->assertOk()->assertJsonPath('status', 'cancelled')->assertJsonPath('cancel_reason', 'Withdrawn by '.$this->authUser->name);
        $this->sendApi('PATCH', $uri, ['title' => 'Again'])->assertStatus(409);

        $done = $this->leave()->json('id');
        TaskInstance::query()->whereKey($done)->update(['status' => 'done', 'completed_at' => now()]);
        $this->sendApi('DELETE', 'stores/'.self::STORE.'/handovers/'.$done)->assertStatus(409);
    }

    public function test_mine_lists_the_open_tasks_i_left_upcoming_first(): void
    {
        $later = $this->leave(['title' => 'Later', 'appears_at' => '2026-12-05T15:00:00Z'])->json('id');
        $sooner = $this->leave(['title' => 'Sooner'])->json('id');
        $withdrawn = $this->leave(['title' => 'Gone'])->json('id');
        $this->sendApi('DELETE', 'stores/'.self::STORE.'/handovers/'.$withdrawn)->assertOk();
        $this->actAs($this->otherUser());
        $this->leave(['title' => 'Someone else\'s']);
        $this->actAs(\App\Models\User::query()->findOrFail(TaskInstance::query()->find($later)->left_by_user_id));

        $this->assertSame([$sooner, $later], array_column($this->getApi('stores/'.self::STORE.'/handovers?mine=1')->assertOk()->json('handovers'), 'id'));
    }

    public function test_mine_also_gives_the_store_times_and_its_managers(): void
    {
        // 10:00 to 23:00 in the store (America/Chicago), written as summer UTC; now is 21:00 on 2026-12-03.
        \App\Models\Store::query()->where('store_number', self::STORE)->update(['open_utc' => '15:00:00', 'close_utc' => '04:00:00']);
        $other = $this->otherUser();
        $this->giveRole('Store Manager', self::STORE);
        $this->giveRole('Store Manager', self::STORE, $other->id);
        $this->giveRole('Hiring Manager', self::STORE, $other->id);
        $outsider = \App\Models\User::query()->create(['id' => 11, 'name' => 'Al Out', 'email' => 'al@example.com']);
        $this->giveRole('Store Manager', self::OTHER_STORE, $outsider->id);

        $response = $this->getApi('stores/'.self::STORE.'/handovers?mine=1')->assertOk()
            ->assertJsonPath('store.timezone', 'America/Chicago')
            ->assertJsonPath('store.now', '2026-12-04T03:00:00Z')
            ->assertJsonPath('store.tonight_close', '2026-12-04T05:00:00Z')
            ->assertJsonPath('store.next_opening', '2026-12-04T16:00:00Z')
            ->assertJsonPath('store.tomorrow_opening', '2026-12-04T16:00:00Z');

        $names = array_column($response->json('managers'), 'name');
        $this->assertSame(collect([$this->authUser->name, $other->name])->sort()->values()->all(), $names);

        // After the close, before midnight: no close tonight, the next opening is tomorrow's.
        $this->travelTo('2026-12-04 05:30:00');
        $this->getApi('stores/'.self::STORE.'/handovers?mine=1')
            ->assertJsonPath('store.tonight_close', null)
            ->assertJsonPath('store.next_opening', '2026-12-04T16:00:00Z');

        // No hours: no times.
        \App\Models\Store::query()->where('store_number', self::STORE)->update(['open_utc' => null, 'close_utc' => null]);
        $this->getApi('stores/'.self::STORE.'/handovers?mine=1')
            ->assertJsonPath('store.next_opening', null)
            ->assertJsonPath('store.tonight_close', null)
            ->assertJsonPath('store.tomorrow_opening', null);
    }
}
