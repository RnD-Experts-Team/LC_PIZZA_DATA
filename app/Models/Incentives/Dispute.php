<?php

namespace App\Models\Incentives;

use Illuminate\Database\Eloquent\Model;

class Dispute extends Model
{
    protected $table = 'disputes';

    protected $guarded = ['id'];

    protected $casts = [
        
        'submitted_at' => 'datetime',
        'is_late' => 'boolean',
        'attachments' => 'array',
    ];

    public function items(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(DisputeItem::class);
    }
}
