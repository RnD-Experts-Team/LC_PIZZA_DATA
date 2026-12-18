<?php

namespace App\Models\PerfectDay;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TaskApproval extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    protected $fillable = [
        'instance_id',
        'status',
        'requested_at',
        'decided_by_user_id',
        'decided_at',
        'reason',
    ];

    protected $casts = [
        'requested_at' => 'datetime',
        'decided_at' => 'datetime',
    ];

    public function instance(): BelongsTo
    {
        return $this->belongsTo(TaskInstance::class, 'instance_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    /** The roles any one of whose holders may decide it, as they were when it was requested. */
    public function roles(): HasMany
    {
        return $this->hasMany(TaskApprovalRole::class, 'approval_id')->orderBy('id');
    }
}
