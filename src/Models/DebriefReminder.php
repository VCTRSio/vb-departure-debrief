<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Models;

use App\Plugins\PluginModel;

/**
 * Idempotency ledger for the chase sweep. One row per (debrief, threshold);
 * the unique index is the guard. threshold_days = -1 is the reserved sentinel
 * for the terminated-event escalation.
 *
 * @property string $debrief_id
 * @property int $threshold_days
 */
class DebriefReminder extends PluginModel
{
    protected $table = 'vb_departure_debrief_reminders';

    /** Reserved threshold for the staff.employee.terminated escalation. */
    public const THRESHOLD_TERMINATED = -1;

    protected $casts = [
        'threshold_days' => 'integer',
        'fired_at' => 'datetime',
    ];
}
