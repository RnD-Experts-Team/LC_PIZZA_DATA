<?php

namespace App\Models\PerfectDay;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaskProof extends Model
{
    /** `kind` of a file attached to a note: stored here, but not a proof. */
    public const KIND_ATTACHMENT = 'attachment';

    protected $fillable = [
        'result_id',
        'kind',
        'camera_tile',
        'disk',
        'file_path',
        'original_name',
        'mime_type',
        'size',
        'captured_at',
    ];

    protected $casts = [
        'size' => 'integer',
        'captured_at' => 'datetime',
    ];

    public function result(): BelongsTo
    {
        return $this->belongsTo(TaskStepResult::class, 'result_id');
    }
}
