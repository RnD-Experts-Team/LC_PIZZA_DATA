<?php

namespace App\Models\PerfectDay;

use Illuminate\Database\Eloquent\Model;

class BusyDay extends Model
{
    protected $fillable = [
        'store_id',
        'date',
        'label',
    ];

    protected $casts = [
        'date' => 'date',
    ];
}
