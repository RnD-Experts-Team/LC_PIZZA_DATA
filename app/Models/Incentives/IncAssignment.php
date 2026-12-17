<?php

namespace App\Models\Incentives;

use Illuminate\Database\Eloquent\Model;

class IncAssignment extends Model
{
    protected $table = 'inc_assignments';

    protected $guarded = ['id'];

    protected $casts = ['days' => 'integer'];
}
