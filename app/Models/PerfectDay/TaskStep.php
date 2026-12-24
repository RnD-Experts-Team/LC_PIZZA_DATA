<?php

namespace App\Models\PerfectDay;

use Database\Factories\TaskStepFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TaskStep extends Model
{
    use HasFactory;

    protected $fillable = [
        'template_id',
        'position',
        'slug',
        'title',
        'tip',
        'answer_type',
        'answer_required',
        'proof_type',
        'proof_required',
        'proof_multiple',
        'camera_tile',
        'check_type',
        'check_setting',
        'item_source',
        'item_value_label',
        'item_second_label',
        'item_flag_rule',
        'check_percent',
        'exception_template_id',
        'only_if_yes_step_id',
    ];

    /** Where an item_list step's rows come from. */
    public const ITEM_SOURCES = ['fixed', 'free', 'employees', 'dough_sauce', 'pressed_dough', 'hnr_items'];

    /** When an item_list row is flagged. */
    public const ITEM_FLAG_RULES = ['below_expected', 'second_differs', 'value_positive', 'unresolved'];

    protected $casts = [
        'position' => 'integer',
        'answer_required' => 'boolean',
        'proof_required' => 'boolean',
        'proof_multiple' => 'boolean',
        'check_percent' => 'integer',
        'exception_template_id' => 'integer',
        'only_if_yes_step_id' => 'integer',
    ];

    protected static function newFactory(): TaskStepFactory
    {
        return TaskStepFactory::new();
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(TaskTemplate::class, 'template_id');
    }

    public function choices(): HasMany
    {
        return $this->hasMany(TaskStepChoice::class, 'step_id')->orderBy('position');
    }

    public function helpItems(): HasMany
    {
        return $this->hasMany(TaskHelpItem::class, 'step_id')->orderBy('position');
    }

    /** The fixed rows of an item_list step. */
    public function items(): HasMany
    {
        return $this->hasMany(TaskStepItem::class, 'step_id')->orderBy('position')->orderBy('id');
    }

    public function exceptionTemplate(): BelongsTo
    {
        return $this->belongsTo(TaskTemplate::class, 'exception_template_id');
    }

    public function results(): HasMany
    {
        return $this->hasMany(TaskStepResult::class, 'step_id');
    }
}
