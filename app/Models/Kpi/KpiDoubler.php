<?php

namespace App\Models\Kpi;

use Illuminate\Database\Eloquent\Model;

/** Someone picked as a Doubler for one period. */
class KpiDoubler extends Model
{
    protected $fillable = ['year', 'period', 'user_id'];

    protected $casts = ['user_id' => 'integer'];
}
