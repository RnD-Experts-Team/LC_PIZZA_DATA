<?php

namespace App\Models\Kpi;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/** One disputed line of one store's weekly score. */
class ScoreDispute extends Model
{
    /** The line that disputes the penalty rather than one of the score's details. */
    public const NON_NEGOTIABLE = 'non_negotiable';

    /** Category => the highest share of the lost points it can give back. */
    public const CATEGORY_CAPS = [
        'upper_mgmt' => 100,
        'unexpected_non_pne' => 100,
        'sales_increase' => 100,
        'blueline_shortage' => 70,
        'pne_maintenance' => 50,
    ];

    protected $fillable = [
        'store_id',
        'week_start',
        'line',
        'category',
        'reason',
        'submitted_by_user_id',
        'approved_percent',
        'decision_note',
        'decided_by_user_id',
        'decided_at',
    ];

    protected $casts = [
        'approved_percent' => 'float',
        'decided_at' => 'datetime',
    ];

    public function files(): HasMany
    {
        return $this->hasMany(ScoreDisputeFile::class, 'dispute_id');
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    /** The part of the lost points given back, 0 to 1. */
    public function returnedShare(): float
    {
        return ($this->approved_percent ?? 0) / 100;
    }

    /**
     * @param  array{label: string, lost: float, max: ?float}|null  $line  the disputed line as it scores now (KpiService::disputedLine())
     * @return array<string, mixed>
     */
    public function present(?array $line): array
    {
        return [
            'id' => $this->id,
            'store' => $this->store_id,
            'week_start' => $this->week_start,
            'line' => $this->line,
            'label' => $line['label'] ?? null,
            'lost' => $line['lost'] ?? null,
            'max' => $line['max'] ?? null,
            'category' => $this->category,
            'reason' => $this->reason,
            'status' => match (true) {
                $this->approved_percent === null => 'pending',
                $this->approved_percent > 0 => 'approved',
                default => 'rejected',
            },
            'approved_percent' => $this->approved_percent,
            'decision_note' => $this->decision_note,
            'submitted_by' => $this->submittedBy?->name,
            'submitted_at' => $this->created_at?->toIso8601String(),
            'decided_by' => $this->decidedBy?->name,
            'decided_at' => $this->decided_at?->toIso8601String(),
            'files' => $this->files->map(fn (ScoreDisputeFile $f): array => [
                'id' => $f->id,
                'name' => $f->original_name,
                'mime_type' => $f->mime_type,
                'url' => Storage::disk('public')->url($f->file_path),
            ])->all(),
        ];
    }
}
