<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GoerReviewAnswer extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'goer_review_id',
        'position',
        'section',
        'category',
        'question',
        'answer',
        'points',
        'total_points',
        'is_critical',
        'is_auto_fail',
    ];

    protected $casts = [
        'points' => 'integer',
        'total_points' => 'integer',
        'is_critical' => 'boolean',
        'is_auto_fail' => 'boolean',
    ];

    public function comments(): HasMany
    {
        return $this->hasMany(GoerReviewComment::class)->orderBy('position');
    }
}
