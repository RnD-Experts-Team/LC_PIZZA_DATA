<?php

namespace App\Models\Incentives;

use Illuminate\Database\Eloquent\Model;

class IncMonth extends Model
{
    protected $table = 'inc_months';

    protected $guarded = ['id'];

    protected $casts = [
        'weeks' => 'array',
        'store_of_month_people' => 'array',
        'store_of_month_at' => 'datetime',
        'locked_at' => 'datetime',
        'finalized_at' => 'datetime',
    ];
}
