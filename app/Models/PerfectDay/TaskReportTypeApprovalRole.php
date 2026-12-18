<?php

namespace App\Models\PerfectDay;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaskReportTypeApprovalRole extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'report_type_id',
        'role_name',
    ];

    public function reportType(): BelongsTo
    {
        return $this->belongsTo(TaskReportType::class, 'report_type_id');
    }
}
