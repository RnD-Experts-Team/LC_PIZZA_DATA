<?php

namespace App\Models\PerfectDay;

use App\Models\Store;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StoreCashSetting extends Model
{
    protected $fillable = [
        'store_id',
        'safe_fund_amount',
        'register_float',
        'over_short_tolerance',
        'deposit_weekday',
        'bank_name',
        'bank_account_ending',
    ];

    protected $casts = [
        'safe_fund_amount' => 'decimal:2',
        'register_float' => 'decimal:2',
        'over_short_tolerance' => 'decimal:2',
        'deposit_weekday' => 'integer',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_id', 'store_number');
    }
}
