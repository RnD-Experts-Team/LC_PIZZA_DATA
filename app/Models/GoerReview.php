<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One Little Caesars review of a store (GOER, or Top Ops before 2026). */
class GoerReview extends Model
{
    /** The type of a review the store did itself; the others are Little Caesars' own. */
    public const SELF_ASSESSMENT = 'Self Assessment';

    protected $fillable = [
        'store_number',
        'report_number',
        'form_name',
        'review_type',
        'auditor',
        'review_date',
        'started_at',
        'ended_at',
        'uploaded_at',
        'score',
        'rating',
        'points',
        'total_points',
        'points_score',
        'notes',
    ];

    protected $casts = [
        'report_number' => 'integer',
        'review_date' => 'date',
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
        'uploaded_at' => 'datetime',
        'score' => 'float',
        'points_score' => 'float',
    ];

    public function categories(): HasMany
    {
        return $this->hasMany(GoerReviewCategory::class)->orderBy('position');
    }

    public function answers(): HasMany
    {
        return $this->hasMany(GoerReviewAnswer::class)->orderBy('position');
    }
}
