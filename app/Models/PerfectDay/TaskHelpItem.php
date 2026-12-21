<?php

namespace App\Models\PerfectDay;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaskHelpItem extends Model
{
    protected $fillable = [
        'template_id',
        'step_id',
        'instance_id',
        'position',
        'kind',
        'label',
        'url',
        'disk',
        'file_path',
        'mime_type',
        'size',
    ];

    protected $casts = [
        'position' => 'integer',
        'size' => 'integer',
    ];

    public function template(): BelongsTo
    {
        return $this->belongsTo(TaskTemplate::class, 'template_id');
    }

    public function step(): BelongsTo
    {
        return $this->belongsTo(TaskStep::class, 'step_id');
    }
}
