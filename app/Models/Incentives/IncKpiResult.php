<?php

namespace App\Models\Incentives;

use Illuminate\Database\Eloquent\Model;

class IncKpiResult extends Model
{
    protected $table = 'inc_kpi_results';

    protected $guarded = ['id'];

    protected $casts = [
        'lines' => 'array',
        'average' => 'float',
        'absence' => 'float',
        'coverage' => 'float',
        'store_of_month' => 'float',
        'final_percent' => 'float',
        'lc_amount' => 'float',
    ];

    public function corrections(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(IncKpiCorrection::class, 'kpi_result_id');
    }
}
