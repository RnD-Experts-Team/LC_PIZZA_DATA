<?php

namespace App\Models\PerfectDay;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaskTriggerWeekDay extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'trigger_id',
        'iso_day',
    ];

    protected $casts = [
        'iso_day' => 'integer',
    ];

    public function trigger(): BelongsTo
    {
        return $this->belongsTo(TaskTrigger::class, 'trigger_id');
    }
}
