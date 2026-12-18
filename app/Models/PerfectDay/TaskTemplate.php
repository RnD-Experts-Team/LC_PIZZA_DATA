<?php

namespace App\Models\PerfectDay;

use Database\Factories\TaskTemplateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class TaskTemplate extends Model
{
    use HasFactory, SoftDeletes;

    /** The pictures a template can carry (lucide names): the report picker and the task cards draw them. */
    public const ICONS = [
        'banknote', 'hand-coins', 'arrow-down-up', 'wallet', 'receipt', 'piggy-bank', 'user-round-pen', 'users',
        'user-x', 'arrow-right-left', 'heart-pulse', 'cake', 'phone', 'package-x', 'package', 'message-square-warning',
        'wrench', 'thermometer', 'flame', 'droplets', 'truck', 'shopping-cart', 'sparkles', 'trash-2', 'key-round',
        'lock', 'store', 'shield-alert', 'clipboard-list', 'calendar-days', 'clock', 'camera',
    ];

    protected $fillable = [
        'name',
        'slug',
        'category',
        'icon',
        'description',
        'tip',
        'fill_mode',
        'is_active',
        'stays_open',
        'sort_order',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'stays_open' => 'boolean',
        'sort_order' => 'integer',
    ];

    protected static function newFactory(): TaskTemplateFactory
    {
        return TaskTemplateFactory::new();
    }

    public function roles(): HasMany
    {
        return $this->hasMany(TaskTemplateRole::class, 'template_id');
    }

    /** Roles whose holders see this template's results at their store in Task review. */
    public function overseerRoles(): HasMany
    {
        return $this->hasMany(TaskTemplateOverseerRole::class, 'template_id');
    }

    /** The kinds of report a report_it template is filed as, in order. */
    public function reportTypes(): HasMany
    {
        return $this->hasMany(TaskReportType::class, 'template_id')->orderBy('position')->orderBy('id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(TaskStep::class, 'template_id')->orderBy('position');
    }

    /** Help attached to the template itself (step help hangs off the step). */
    public function helpItems(): HasMany
    {
        return $this->hasMany(TaskHelpItem::class, 'template_id')->orderBy('position');
    }

    public function triggers(): HasMany
    {
        return $this->hasMany(TaskTrigger::class, 'template_id');
    }

    public function instances(): HasMany
    {
        return $this->hasMany(TaskInstance::class, 'template_id');
    }
}
