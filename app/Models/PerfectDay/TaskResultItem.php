<?php

namespace App\Models\PerfectDay;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One row of an item_list answer. */
class TaskResultItem extends Model
{
    protected $fillable = [
        'result_id', 'step_item_id', 'ref_key', 'label', 'unit', 'expected', 'value', 'second_value', 'second_expected', 'resolved', 'note', 'flagged',
    ];

    protected $casts = [
        'expected' => 'decimal:4',
        'value' => 'decimal:4',
        'second_value' => 'decimal:4',
        'second_expected' => 'decimal:4',
        'resolved' => 'boolean',
        'flagged' => 'boolean',
    ];

    public function result(): BelongsTo
    {
        return $this->belongsTo(TaskStepResult::class, 'result_id');
    }
}
