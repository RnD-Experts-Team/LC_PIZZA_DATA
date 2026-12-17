<?php

namespace App\Models\Incentives;

use Illuminate\Database\Eloquent\Model;

class IncPerson extends Model
{
    protected $table = 'inc_people';

    protected $guarded = ['id'];

    protected $casts = ['active' => 'boolean', 'shift' => 'integer'];
}
