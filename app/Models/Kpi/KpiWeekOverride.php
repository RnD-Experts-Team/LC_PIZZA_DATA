<?php

namespace App\Models\Kpi;

use Illuminate\Database\Eloquent\Model;

/** A week moved out of its own fiscal period (year and period null = counts in none). */
class KpiWeekOverride extends Model
{
    protected $fillable = ['week_start', 'year', 'period'];

    protected $casts = ['year' => 'integer', 'period' => 'integer'];
}
