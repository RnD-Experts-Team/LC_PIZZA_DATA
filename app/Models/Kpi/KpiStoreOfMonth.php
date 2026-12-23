<?php

namespace App\Models\Kpi;

use Illuminate\Database\Eloquent\Model;

class KpiStoreOfMonth extends Model
{
    protected $table = 'kpi_stores_of_month';

    protected $fillable = ['year', 'period', 'store_id'];
}
