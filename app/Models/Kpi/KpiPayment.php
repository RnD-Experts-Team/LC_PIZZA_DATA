<?php

namespace App\Models\Kpi;

use Illuminate\Database\Eloquent\Model;

/** What one person was paid on for a period, as it was then. Never changed: paying again adds a version. */
class KpiPayment extends Model
{
    protected $fillable = ['year', 'period', 'version', 'user_id', 'position', 'base', 'flex', 'bonus', 'kpi', 'lc_audit', 'saved_by_user_id'];

    protected $casts = [
        'version' => 'integer', 'user_id' => 'integer', 'saved_by_user_id' => 'integer',
        'base' => 'float', 'flex' => 'float', 'bonus' => 'float', 'kpi' => 'float', 'lc_audit' => 'float',
    ];
}
