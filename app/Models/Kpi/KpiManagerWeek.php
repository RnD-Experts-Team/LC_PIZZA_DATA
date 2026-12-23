<?php

namespace App\Models\Kpi;

use Illuminate\Database\Eloquent\Model;

/** Someone who ran a store in one business week; a null user = nobody ran it. */
class KpiManagerWeek extends Model
{
    protected $fillable = ['week_start', 'store_id', 'user_id'];

    protected $casts = ['user_id' => 'integer'];
}
