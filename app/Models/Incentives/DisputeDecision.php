<?php

namespace App\Models\Incentives;

use Illuminate\Database\Eloquent\Model;

class DisputeDecision extends Model
{
    protected $table = 'dispute_decisions';

    protected $guarded = ['id'];

    protected $casts = ['percent' => 'float', 'points_returned' => 'float'];
}
