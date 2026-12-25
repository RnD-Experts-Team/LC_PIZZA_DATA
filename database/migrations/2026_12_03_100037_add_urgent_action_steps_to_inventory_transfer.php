<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The inventory transfer report takes over from the old "Urgent Action Record" form, which also asked why, which
 * manager was consulted and for a proof. The catalog seeder never changes a task that exists, so its steps are
 * added here; on a new database there is no task yet and the seeder creates it with them.
 */
return new class extends Migration
{
    private const STEPS = [
        ['slug' => 'why', 'title' => 'Why?', 'tip' => null, 'answer_type' => 'text', 'answer_required' => true, 'proof_type' => 'none', 'proof_multiple' => false, 'camera_tile' => null],
        ['slug' => 'manager_consulted', 'title' => 'Which manager did you consult?', 'tip' => 'First and last name.', 'answer_type' => 'text', 'answer_required' => true, 'proof_type' => 'none', 'proof_multiple' => false, 'camera_tile' => null],
        ['slug' => 'proof', 'title' => 'Proof', 'tip' => 'A photo or a screenshot, if there is one.', 'answer_type' => 'none', 'answer_required' => false, 'proof_type' => 'camera_or_photo', 'proof_multiple' => true, 'camera_tile' => 'any'],
    ];

    public function up(): void
    {
        $template = DB::table('task_templates')->where('slug', 'report-inventory-transfer')->value('id');

        if ($template === null) {
            return;
        }

        $position = (int) DB::table('task_steps')->where('template_id', $template)->max('position');

        foreach (self::STEPS as $step) {
            if (DB::table('task_steps')->where('template_id', $template)->where('slug', $step['slug'])->exists()) {
                continue;
            }

            DB::table('task_steps')->insert($step + [
                'template_id' => $template,
                'position' => ++$position,
                'proof_required' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // The answers given on these steps are kept.
    }
};
