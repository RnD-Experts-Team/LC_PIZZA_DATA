<?php

namespace App\Models\PerfectDay;

use App\Models\Store;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StoreSupplierSchedule extends Model
{
    /** supplier => label */
    public const SUPPLIERS = ['pepsico' => 'PepsiCo', 'gj' => 'G&J', 'blueline' => 'Blue Line'];

    /** A `supplier_cutoff` trigger names a family: family => suppliers it covers. A store has at most one Pepsi supplier. */
    public const FAMILIES = ['pepsi' => ['pepsico', 'gj'], 'blueline' => ['blueline']];

    protected $fillable = [
        'store_id',
        'supplier',
        'cutoff_weekday',
        'cutoff_time',
        'delivery_weekday',
        'next_cutoff_on',
    ];

    protected $casts = [
        'cutoff_weekday' => 'integer',
        'delivery_weekday' => 'integer',
        'next_cutoff_on' => 'date',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_id', 'store_number');
    }

    public function label(): string
    {
        return self::SUPPLIERS[$this->supplier] ?? $this->supplier;
    }
}
