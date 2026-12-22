<?php

namespace Tests\Feature\PerfectDay;

/** The `rating` answer: a whole number from 1 to 5, required on "Rate the shift". */
class ApiShiftRatingTest extends ApiTestCase
{
    public function test_a_rating_is_a_whole_number_from_1_to_5(): void
    {
        $template = $this->template(['slug' => 'shift-rating', 'name' => 'Rate the shift']);
        $rating = $this->step($template, ['position' => 1, 'slug' => 'rating', 'title' => 'How was the employee\'s shift?', 'answer_type' => 'rating', 'answer_required' => true, 'proof_type' => 'none']);
        $note = $this->step($template, ['position' => 2, 'slug' => 'note', 'title' => 'Notes about this shift', 'answer_type' => 'text', 'proof_type' => 'none']);
        $task = $this->makeInstance($template, ['subject_employee_id' => 7, 'subject_name' => 'Ana Ruiz']);
        $save = fn ($step, array $body) => $this->sendApi('POST', 'stores/'.self::STORE.'/tasks/'.$task->id.'/steps/'.$step->id, $body);

        // Required: the task cannot be finished without one.
        $this->sendApi('POST', 'stores/'.self::STORE.'/tasks/'.$task->id.'/complete')->assertStatus(422);

        foreach ([0, 6, -1, 3.5, '2.5', 'great'] as $bad) {
            $save($rating, ['value' => $bad])->assertStatus(422)->assertJsonValidationErrors('value');
        }

        $save($rating, ['value' => 4])->assertOk()->assertJsonPath('task.steps.0.answer_type', 'rating')->assertJsonPath('task.steps.0.result.value_number', 4);
        $save($rating, ['value' => '5'])->assertOk()->assertJsonPath('task.steps.0.result.value_number', 5);
        $save($note, ['value' => 'Fast on the make line.'])->assertOk();
        $this->sendApi('POST', 'stores/'.self::STORE.'/tasks/'.$task->id.'/complete')->assertOk()->assertJsonPath('status', 'done');
    }

    public function test_the_template_editor_takes_the_rating_answer_type(): void
    {
        $this->giveRole('Super Admin', null);

        $this->sendApi('POST', 'task-templates', [
            'name' => 'Rate the shift', 'category' => 'people', 'fill_mode' => 'store_once', 'roles' => ['Store Manager'],
            'steps' => [['title' => 'How was it?', 'answer_type' => 'rating', 'answer_required' => true, 'proof_type' => 'none']],
        ])->assertCreated()->assertJsonPath('steps.0.answer_type', 'rating');
    }
}
