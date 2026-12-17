<?php

namespace App\Models\Incentives;

use Illuminate\Database\Eloquent\Model;

class IncCoverage extends Model
{
    protected $table = 'inc_coverages';

    protected $guarded = ['id'];

    protected $casts = ['deleted_at' => 'datetime'];
}
