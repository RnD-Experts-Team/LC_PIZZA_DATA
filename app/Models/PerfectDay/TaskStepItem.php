<?php

namespace App\Models\PerfectDay;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A fixed row of an item_list step. */
class TaskStepItem extends Model
{
    protected $fillable = ['step_id', 'position', 'label', 'unit'];

    protected $casts = ['position' => 'integer'];

    public function step(): BelongsTo
    {
        return $this->belongsTo(TaskStep::class, 'step_id');
    }
}
