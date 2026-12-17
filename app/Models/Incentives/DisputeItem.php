<?php

namespace App\Models\Incentives;

use Illuminate\Database\Eloquent\Model;

class DisputeItem extends Model
{
    protected $table = 'dispute_items';

    protected $guarded = ['id'];

    protected $casts = ['snapshot' => 'array', 'recommended_percent' => 'float'];

    public function dispute(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Dispute::class);
    }

    public function decisions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(DisputeDecision::class)->orderBy('id');
    }

    /** The decision in force: the latest one. */
    public function latestDecision(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(DisputeDecision::class)->latestOfMany();
    }
}
