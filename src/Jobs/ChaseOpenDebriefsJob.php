<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Jobs;

use App\Plugins\Scheduling\PluginScheduledJob;
use App\Support\TenantContext;
use Throwable;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefService;
use Vctrs\Plugins\VbDepartureDebrief\Support\DebriefSettings;

/**
 * Daily per-tenant sweep that chases unfinished debriefs as the employee's
 * last day approaches.
 *
 * Hand-rolled rather than registered with the core ExpiringDatasetRegistry:
 * that contract offers 90/60/30/0-day thresholds (meaningless against a
 * two-week notice period), emits UNASSIGNED tasks (so it cannot route back to
 * the HR owner), does no status write-back, and emits no feed event.
 *
 * The parent's handle() already established the tenant frame via
 * SystemContext::runAsTenant, so run() must NOT wrap itself again. The parent
 * also owns the constructor, so DebriefService is resolved from the container
 * rather than injected.
 */
class ChaseOpenDebriefsJob extends PluginScheduledJob
{
    protected function run(): void
    {
        $tenantType = $this->tenantType;
        $tenantId = $this->tenantId;

        // perTenant => true, so a null pair means the platform dispatched this
        // as a global job. Nothing to sweep without a tenant.
        if ($tenantType === null || $tenantId === null) {
            return;
        }

        if (! DebriefSettings::chaseEnabled()) {
            // Return before reading or writing anything, so re-enabling later
            // does not retro-fire every threshold that elapsed while off.
            return;
        }

        $service = app(DebriefService::class);
        $thresholds = DebriefSettings::thresholds();
        $ctx = new TenantContext(TenantContext::SYSTEM_ACTOR, $tenantType, $tenantId, '');

        $debriefs = Debrief::withoutTenantScope()
            ->where('tenant_type', $tenantType)
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->whereIn('status', Debrief::OPEN_STATUSES)
            ->whereNotNull('last_day')
            ->get();

        foreach ($debriefs as $debrief) {
            try {
                $this->chase($service, $debrief, $thresholds, $ctx);
            } catch (Throwable $e) {
                // One bad row must not kill the rest of the tenant's sweep.
                report($e);
            }
        }
    }

    /** @param array<int, int> $thresholds */
    private function chase(DebriefService $service, Debrief $debrief, array $thresholds, TenantContext $ctx): void
    {
        $days = (int) now()->startOfDay()->diffInDays($debrief->last_day->startOfDay(), false);

        foreach ($thresholds as $threshold) {
            if ($days > $threshold) {
                continue;
            }

            $service->escalate(
                $debrief,
                $threshold,
                $days < 0
                    ? "{$debrief->employee_name}'s last day has passed and their departure debrief is still open."
                    : "{$debrief->employee_name} leaves in {$days} day(s) and their departure debrief is still open.",
                $ctx,
            );
        }
    }
}
