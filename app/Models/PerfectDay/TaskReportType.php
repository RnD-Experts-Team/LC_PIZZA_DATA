<?php

namespace App\Models\PerfectDay;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TaskReportType extends Model
{
    protected $fillable = [
        'template_id',
        'position',
        'label',
        'is_active',
    ];

    protected $casts = [
        'position' => 'integer',
        'is_active' => 'boolean',
    ];

    public function template(): BelongsTo
    {
        return $this->belongsTo(TaskTemplate::class, 'template_id');
    }

    public function instances(): HasMany
    {
        return $this->hasMany(TaskInstance::class, 'report_type_id');
    }

    /** Whoever holds any one of these at the report's store may OK it. None: no OK needed. */
    public function approvalRoles(): HasMany
    {
        return $this->hasMany(TaskReportTypeApprovalRole::class, 'report_type_id')->orderBy('id');
    }
}
