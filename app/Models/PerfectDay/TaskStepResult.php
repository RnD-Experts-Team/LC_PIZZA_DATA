<?php

namespace App\Models\PerfectDay;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class TaskStepResult extends Model
{
    protected $fillable = [
        'instance_id',
        'step_id',
        'user_id',
        'value_text',
        'value_number',
        'value_boolean',
        'value_date',
        'choice_id',
        'employee_id',
        'note',
        'check_passed',
        'is_mistaken',
        'superseded_at',
        'corrected_from_id',
    ];

    protected $casts = [
        'value_number' => 'decimal:4',
        'value_boolean' => 'boolean',
        'value_date' => 'date',
        'check_passed' => 'boolean',
        'is_mistaken' => 'boolean',
        'superseded_at' => 'datetime',
    ];

    public function instance(): BelongsTo
    {
        return $this->belongsTo(TaskInstance::class, 'instance_id');
    }

    public function step(): BelongsTo
    {
        return $this->belongsTo(TaskStep::class, 'step_id');
    }

    /** The rows of an item_list answer. */
    public function items(): HasMany
    {
        return $this->hasMany(TaskResultItem::class, 'result_id')->orderBy('id');
    }

    /** The real proofs (camera, photo, video, file). Note attachments are not proof. */
    public function proofs(): HasMany
    {
        return $this->hasMany(TaskProof::class, 'result_id')->where('kind', '!=', TaskProof::KIND_ATTACHMENT);
    }

    /** Files attached to the note (kind = attachment). They never count as proof. */
    public function attachments(): HasMany
    {
        return $this->hasMany(TaskProof::class, 'result_id')->where('kind', TaskProof::KIND_ATTACHMENT);
    }

    /** Proofs and attachments together: what a new version carries over. */
    public function files(): HasMany
    {
        return $this->hasMany(TaskProof::class, 'result_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function choice(): BelongsTo
    {
        return $this->belongsTo(TaskStepChoice::class, 'choice_id');
    }

    /** The row this one superseded (the previous, now-mistaken, result). */
    public function correctedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'corrected_from_id');
    }

    /** The row(s) that superseded this one (0 or 1). */
    public function corrections(): HasMany
    {
        return $this->hasMany(self::class, 'corrected_from_id');
    }

    public function scopeCurrent(Builder $query): Builder
    {
        return $query->where('is_mistaken', false);
    }

    public function scopeMistaken(Builder $query): Builder
    {
        return $query->where('is_mistaken', true);
    }

    /** The chain of previously-mistaken versions, newest-first. */
    public function mistakenVersions(): Collection
    {
        $history = collect();

        $cursor = $this->correctedFrom;

        while ($cursor) {
            $history->push($cursor);
            $cursor = $cursor->correctedFrom;
        }

        return $history;
    }
}
