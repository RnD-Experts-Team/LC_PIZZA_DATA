<?php

namespace App\Models;

use App\Services\Goals\GoalScoreCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Goal extends Model
{
    protected $fillable = [
        'goal_metric_id',
        'store_id',
        'week_start_date',
        'week_end_date',
        'goal',
    ];

    protected $casts = [
        'week_start_date' => 'date',
        'week_end_date'   => 'date',
        'goal'            => 'decimal:4',
    ];

    protected $with = ['metric'];

    /** A changed goal changes the store score: forget the remembered scores of its weeks (before and after the change). */
    protected static function booted(): void
    {
        $forget = function (Goal $goal): void {
            GoalScoreCache::forgetGoal((string) $goal->store_id, $goal->week_start_date, $goal->week_end_date);
            if ($goal->wasChanged(['store_id', 'week_start_date', 'week_end_date'])) {
                GoalScoreCache::forgetGoal((string) $goal->getOriginal('store_id'), $goal->getOriginal('week_start_date'), $goal->getOriginal('week_end_date'));
            }
        };

        static::saved($forget);
        static::deleted($forget);
    }

    public function metric(): BelongsTo
    {
        return $this->belongsTo(GoalMetric::class, 'goal_metric_id');
    }
}
