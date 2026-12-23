<?php

namespace App\Models\Kpi;

use Illuminate\Database\Eloquent\Model;

/** A day one manager took off and another one covered. */
class KpiFlexDay extends Model
{
    protected $fillable = ['date', 'absent_user_id', 'covering_user_id', 'created_by_user_id'];

    protected $casts = ['absent_user_id' => 'integer', 'covering_user_id' => 'integer', 'created_by_user_id' => 'integer'];
}
