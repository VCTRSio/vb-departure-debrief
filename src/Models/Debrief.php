<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Models;

use App\Plugins\Concerns\AdminManageable;
use App\Plugins\Contracts\AdminManageableModel;
use App\Plugins\PluginModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $tenant_type
 * @property string $tenant_id
 * @property string $employee_id
 * @property string $employee_name
 * @property string|null $employee_department_name
 * @property float|null $tenure_years
 * @property \Illuminate\Support\Carbon|null $last_day
 * @property string $status
 * @property string $urgency
 * @property string $owner_user_id
 */
class Debrief extends PluginModel implements AdminManageableModel
{
    use AdminManageable;

    protected $table = 'vb_departure_debrief_debriefs';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    /** Statuses the chase sweep and the terminated listener still act on. */
    public const OPEN_STATUSES = [self::STATUS_DRAFT, self::STATUS_IN_PROGRESS];

    public const URGENCY_NORMAL = 'normal';

    public const URGENCY_URGENT = 'urgent';

    /** summary_source values. NOT DebriefResponse::SOURCE_* — that is question_source. */
    public const SUMMARY_SOURCE_AI_ASSISTED = 'ai_assisted';

    public const SUMMARY_SOURCE_MANUAL = 'manual';

    /** @var array<int, string> */
    public const SAFE_FIELDS = [
        'id', 'tenant_type', 'tenant_id', 'employee_id',
        'employee_name', 'employee_number', 'employee_title',
        'employee_department_id', 'employee_department_name',
        'tenure_years', 'last_day', 'departure_reason',
        'status', 'urgency', 'owner_user_id',
        'terminated_event_at', 'completed_at',
        'summary_markdown', 'summary_source',
        'created_at', 'updated_at',
        'deleted_at', 'deleted_by_id', 'delete_reason',
        'edited_at', 'edited_by_id', 'edit_count',
    ];

    protected $casts = [
        'tenure_years' => 'float',
        'last_day' => 'date',
        'terminated_event_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    /** @return HasMany<DebriefResponse, $this> */
    public function responses(): HasMany
    {
        return $this->hasMany(DebriefResponse::class, 'debrief_id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }
}
