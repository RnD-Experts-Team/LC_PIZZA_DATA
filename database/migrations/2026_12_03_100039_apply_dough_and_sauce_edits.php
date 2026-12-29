<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The owner's edits of the dough and sauce tasks (2026-12-29) for databases that already have them; the
 * create-only catalog seeder never rewrites a task. Open tasks read their steps live, so today's change too.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $this->counts();
            $this->checklist();
            $this->pressedDough();
        });
    }

    /** "Dough and sauce counts": no picture on each count, one picture at the end. */
    private function counts(): void
    {
        $template = $this->template('dough-and-sauce-counts');

        if ($template === null || $this->step($template, 'picture') !== null) {
            return;
        }

        DB::table('task_steps')->where('template_id', $template)->whereIn('slug', ['sauce', 'dough_10oz', 'dough_18oz'])
            ->update(['proof_type' => 'none', 'proof_required' => false, 'proof_multiple' => false, 'camera_tile' => null, 'updated_at' => now()]);

        DB::table('task_steps')->insert([
            'template_id' => $template,
            'position' => (int) DB::table('task_steps')->where('template_id', $template)->max('position') + 1,
            'slug' => 'picture',
            'title' => 'Take one picture of the dough and sauce you have left',
            'answer_type' => 'none',
            'answer_required' => false,
            'proof_type' => 'photo',
            'proof_required' => true,
            'proof_multiple' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** "Product Quality checklist": its new name, "Pressed now" in place of "Prep needed", no "Sticker exceptions" step. */
    private function checklist(): void
    {
        $template = $this->template('ds-daily-checklist');

        if ($template === null) {
            return;
        }

        DB::table('task_templates')->where('id', $template)->where('name', 'Dough and sauce checklist')
            ->update(['name' => 'Product Quality checklist', 'updated_at' => now()]);

        $onHand = $this->step($template, 'dough_sauce_on_hand');

        if ($onHand !== null && $onHand->item_second_label === 'Prep needed') {
            // What was entered as prep needed is not a pressed count: it moves to the row's note.
            DB::table('task_result_items')
                ->whereIn('result_id', DB::table('task_step_results')->where('step_id', $onHand->id)->select('id'))
                ->whereNotNull('second_value')->orderBy('id')->get(['id', 'second_value', 'note'])
                ->each(fn ($row) => DB::table('task_result_items')->where('id', $row->id)->update([
                    'second_value' => null,
                    'note' => $this->joined($row->note, 'Prep needed: '.(float) $row->second_value, 500),
                ]));

            DB::table('task_steps')->where('id', $onHand->id)->update([
                'tip' => 'Enter how many usable ones you have now. The expected amount is the average of the same weekday in the last 4 weeks. For the 18 oz, also enter how many are pressed now: the target is 80% of that average.',
                'item_value_label' => 'You have now',
                'item_second_label' => 'Pressed now',
                'updated_at' => now(),
            ]);
        }

        $stickers = $this->step($template, 'stickers_correct');
        $exceptions = $this->step($template, 'sticker_exceptions');

        if ($exceptions === null) {
            return;
        }

        if ($stickers !== null) {
            $this->keepExceptions($exceptions->id, $stickers->id);
            DB::table('task_steps')->where('id', $stickers->id)->update([
                'tip' => 'Check every ingredient against the labeling standard. Fix anything wrong and write it in the note.',
                'updated_at' => now(),
            ]);
        }

        DB::table('task_steps')->where('id', $exceptions->id)->delete();
        DB::table('task_steps')->where('template_id', $template)->where('position', '>', $exceptions->position)->decrement('position');
    }

    /** Deleting a step deletes its answers, so what was listed goes to the note of the sticker question. */
    private function keepExceptions(int $from, int $to): void
    {
        $listed = DB::table('task_result_items as i')
            ->join('task_step_results as r', 'r.id', '=', 'i.result_id')
            ->where('r.step_id', $from)->where('r.is_mistaken', false)
            ->orderBy('i.id')->get(['r.instance_id', 'i.label', 'i.note'])->groupBy('instance_id');

        foreach ($listed as $instance => $rows) {
            $answer = DB::table('task_step_results')->where('instance_id', $instance)->where('step_id', $to)
                ->where('is_mistaken', false)->orderByDesc('id')->first(['id', 'note']);
            $text = 'Sticker exceptions: '.$rows->map(fn ($row) => $row->label.(filled($row->note) ? " ({$row->note})" : ''))->implode(', ');

            if ($answer === null) {
                $result = DB::table('task_step_results')->where('instance_id', $instance)->where('step_id', $from)->where('is_mistaken', false)->orderByDesc('id')->first(['user_id']);
                DB::table('task_step_results')->insert([
                    'instance_id' => $instance, 'step_id' => $to, 'user_id' => $result->user_id, 'note' => $text,
                    'is_mistaken' => false, 'created_at' => now(), 'updated_at' => now(),
                ]);

                continue;
            }

            DB::table('task_step_results')->where('id', $answer->id)->update(['note' => $this->joined($answer->note, $text)]);
        }
    }

    /** "Pressed dough ready by noon": the rows come from the code (18 oz only); these are its texts. */
    private function pressedDough(): void
    {
        DB::table('task_templates')->where('slug', 'ds-pressed-dough-noon')
            ->where('description', 'At least 85% of the projected pressed dough must be ready before 12:00.')
            ->update([
                'description' => 'At least 85% of the pressed 18 oz dough expected today must be ready before 12:00.',
                'tip' => 'The expected amount is the average of 18 oz dough balls used on the same weekday in the last 4 weeks. 85% of it, saved before 12:00, passes; 84% does not. Without past sales the task is flagged.',
                'updated_at' => now(),
            ]);
    }

    private function template(string $slug): ?int
    {
        return DB::table('task_templates')->where('slug', $slug)->value('id');
    }

    private function step(int $template, string $slug): ?object
    {
        return DB::table('task_steps')->where('template_id', $template)->where('slug', $slug)->first();
    }

    private function joined(?string $note, string $text, ?int $max = null): string
    {
        $all = filled($note) ? "$note. $text" : $text;

        return $max === null ? $all : mb_substr($all, 0, $max);
    }

    public function down(): void
    {
        // A data choice: nothing to put back.
    }
};
