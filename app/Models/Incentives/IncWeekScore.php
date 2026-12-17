<?php

namespace App\Models\Incentives;

use Illuminate\Database\Eloquent\Model;

class IncWeekScore extends Model
{
    protected $table = 'inc_week_scores';

    protected $guarded = ['id'];

    protected $casts = [
        
        'lines' => 'array',
        'closing' => 'array',
        'points_total' => 'float',
        'closing_penalty' => 'float',
        'score' => 'float',
        'total_overridden' => 'boolean',
    ];
}
