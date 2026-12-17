<?php

namespace App\Models\Incentives;

use Illuminate\Database\Eloquent\Model;

class IncKpiCorrection extends Model
{
    protected $table = 'inc_kpi_corrections';

    protected $guarded = ['id'];

    protected $casts = ['old_value' => 'float', 'new_value' => 'float', 'approved_at' => 'datetime'];
}
