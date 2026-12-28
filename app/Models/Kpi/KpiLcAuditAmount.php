<?php

namespace App\Models\Kpi;

use Illuminate\Database\Eloquent\Model;

/** The dollars one person gains or loses on an LC Audit, from this period on. */
class KpiLcAuditAmount extends Model
{
    protected $fillable = ['year', 'period', 'user_id', 'amount'];

    protected $casts = ['user_id' => 'integer', 'amount' => 'float'];
}
