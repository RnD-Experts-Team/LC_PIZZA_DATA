<?php

namespace App\Models\PerfectDay;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaskStepChoice extends Model
{
    protected $fillable = [
        'step_id',
        'position',
        'label',
        'follow_up_template_id',
        'follow_up_due_minutes',
        'action',
    ];

    protected $casts = [
        'position' => 'integer',
        'follow_up_due_minutes' => 'integer',
    ];

    public function step(): BelongsTo
    {
        return $this->belongsTo(TaskStep::class, 'step_id');
    }

    public function followUpTemplate(): BelongsTo
    {
        return $this->belongsTo(TaskTemplate::class, 'follow_up_template_id');
    }
}
