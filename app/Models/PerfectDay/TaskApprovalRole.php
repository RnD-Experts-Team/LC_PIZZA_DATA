<?php

namespace App\Models\PerfectDay;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaskApprovalRole extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'approval_id',
        'role_name',
    ];

    public function approval(): BelongsTo
    {
        return $this->belongsTo(TaskApproval::class, 'approval_id');
    }
}
