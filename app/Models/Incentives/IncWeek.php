<?php

namespace App\Models\Incentives;

use Illuminate\Database\Eloquent\Model;

class IncWeek extends Model
{
    protected $table = 'inc_weeks';

    protected $guarded = ['id'];

    protected $casts = ['published_at' => 'datetime'];
}
