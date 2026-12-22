<?php

namespace App\Models\PerfectDay;

use Database\Factories\TaskTriggerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TaskTrigger extends Model
{
    use HasFactory;

    protected $fillable = [
        'template_id',
        'store_id',
        'type',
        'offset_minutes',
        'appear_before_minutes',
        'late_after_minutes',
        'frequency_type',
        'interval',
        'month_day',
        'week_of_month',
        'week_day',
        'year_month',
        'due_time',
        'due_day_offset',
        'due_zone',
        'repeat_minutes',
        'supplier',
        'metric',
        'comparison',
        'limit_value',
        'busy_days',
        'starts_at',
        'ends_at',
        'is_active',
    ];

    protected $casts = [
        'offset_minutes' => 'integer',
        'appear_before_minutes' => 'integer',
        'late_after_minutes' => 'integer',
        'interval' => 'integer',
        'month_day' => 'integer',
        'week_of_month' => 'integer',
        'week_day' => 'integer',
        'year_month' => 'integer',
        'due_day_offset' => 'integer',
        'repeat_minutes' => 'integer',
        'limit_value' => 'float',
        'starts_at' => 'date',
        'ends_at' => 'date',
        'is_active' => 'boolean',
    ];

    protected static function newFactory(): TaskTriggerFactory
    {
        return TaskTriggerFactory::new();
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(TaskTemplate::class, 'template_id');
    }

    public function weekDays(): HasMany
    {
        return $this->hasMany(TaskTriggerWeekDay::class, 'trigger_id');
    }

    /**
     * ISO days (1 = Monday .. 7 = Sunday) from the child rows, so
     * ScheduleEvaluationService can read `week_days` as it does on KeyStoreRule.
     *
     * Name clash to know about: Eloquent maps both `week_days` and `weekDays` to
     * this accessor, so the PROPERTY `$trigger->weekDays` returns this int array
     * rather than the relation. Eager load with `with('weekDays')` / `load()`,
     * read `week_days`, and reach the child rows through `weekDays()` or
     * `getRelationValue('weekDays')`.
     *
     * @return array<int, int>
     */
    public function getWeekDaysAttribute(): array
    {
        return $this->getRelationValue('weekDays')
            ->pluck('iso_day')
            ->map(fn ($day) => (int) $day)
            ->sort()
            ->values()
            ->all();
    }
}
