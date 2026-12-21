<?php

namespace App\Models\PerfectDay;

use App\Models\User;
use Database\Factories\TaskInstanceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class TaskInstance extends Model
{
    use HasFactory;

    protected $fillable = [
        'template_id',
        'store_id',
        'business_date',
        'trigger_id',
        'report_type_id',
        'source_type',
        'source_ref',
        'note',
        'title',
        'details',
        'left_by_user_id',
        'limit_metric',
        'limit_comparison',
        'limit_value',
        'limit_actual',
        'occurrence_key',
        'assignee_key',
        'assigned_user_id',
        'subject_employee_id',
        'subject_name',
        'parent_instance_id',
        'appears_at',
        'due_at',
        'late_at',
        'status',
        'skip_reason',
        'skipped_by_user_id',
        'completed_by_user_id',
        'completed_at',
        'cancelled_at',
        'cancelled_by_user_id',
        'cancel_reason',
        'snoozed_until',
        'created_by_user_id',
        'notified_due_at',
        'notified_late_at',
    ];

    protected $casts = [
        'business_date' => 'date',
        'assignee_key' => 'integer',
        'limit_value' => 'float',
        'limit_actual' => 'float',
        'appears_at' => 'datetime',
        'due_at' => 'datetime',
        'late_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'snoozed_until' => 'datetime',
        'notified_due_at' => 'datetime',
        'notified_late_at' => 'datetime',
    ];

    protected static function newFactory(): TaskInstanceFactory
    {
        return TaskInstanceFactory::new();
    }

    /** Includes trashed templates: an instance outlives its template being archived. */
    public function template(): BelongsTo
    {
        return $this->belongsTo(TaskTemplate::class, 'template_id')->withTrashed();
    }

    /**
     * The steps of the instance's template, in order. A plain hasMany on the
     * shared template_id (no hasManyThrough, which would hide the steps of an
     * archived template).
     */
    public function steps(): HasMany
    {
        return $this->hasMany(TaskStep::class, 'template_id', 'template_id')->orderBy('position');
    }

    public function results(): HasMany
    {
        return $this->hasMany(TaskStepResult::class, 'instance_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_instance_id');
    }

    public function followUps(): HasMany
    {
        return $this->hasMany(self::class, 'parent_instance_id');
    }

    public function trigger(): BelongsTo
    {
        return $this->belongsTo(TaskTrigger::class, 'trigger_id');
    }

    public function reportType(): BelongsTo
    {
        return $this->belongsTo(TaskReportType::class, 'report_type_id');
    }

    public function approval(): HasOne
    {
        return $this->hasOne(TaskApproval::class, 'instance_id');
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by_user_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function skippedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'skipped_by_user_id');
    }

    /** Who left it ("Leave a task"); null for every generated task. */
    public function leftBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'left_by_user_id');
    }

    /** The pictures left with it. */
    public function files(): HasMany
    {
        return $this->hasMany(TaskHelpItem::class, 'instance_id')->orderBy('position')->orderBy('id');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by_user_id');
    }
}
