<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Listeners;

use App\Events\FeedEventRequested;
use App\Support\SystemContext;
use App\Support\TenantContext;
use Throwable;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Models\DebriefReminder;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefService;

/**
 * staff-hub publishes employee lifecycle facts on the shared feed event.
 *
 * Only staff.employee.terminated is actionable here, and it ESCALATES an
 * already-open debrief — it is never the identity source. By the time this
 * fires, StaffDirectory::lookup() already filters the employee out
 * (is_active=false, status='terminated') and the payload carries only
 * sourceId plus a prose summary. So: no matching debrief means no-op. We
 * never create a record we could not name.
 */
final class StaffHubEventListener
{
    public function __construct(private readonly DebriefService $service) {}

    public function handle(FeedEventRequested $event): void
    {
        if ($event->sourceType !== 'staff-hub') {
            return;
        }

        try {
            match ($event->eventType) {
                'staff.employee.terminated' => $this->onTerminated($event),
                default => null,
            };
        } catch (Throwable $e) {
            // A listener failure must never break the originating staff-hub
            // write. The daily sweep still chases the debrief regardless.
            report($e);
        }
    }

    private function onTerminated(FeedEventRequested $event): void
    {
        SystemContext::runAsTenant($event->tenantType, $event->tenantId, function () use ($event): void {
            $debrief = Debrief::withoutTenantScope()
                ->where('tenant_type', $event->tenantType)
                ->where('tenant_id', $event->tenantId)
                ->whereNull('deleted_at')
                ->where('employee_id', $event->sourceId)
                ->whereIn('status', Debrief::OPEN_STATUSES)
                ->orderByDesc('created_at')
                ->first();

            if ($debrief === null) {
                return; // no open debrief for this employee — nothing to escalate
            }

            $ctx = new TenantContext(
                TenantContext::SYSTEM_ACTOR,
                $event->tenantType,
                $event->tenantId,
                $event->traceId,
            );

            $debrief->urgency = Debrief::URGENCY_URGENT;
            $debrief->terminated_event_at = now();
            $debrief->save();

            $fired = $this->service->escalate(
                $debrief,
                DebriefReminder::THRESHOLD_TERMINATED,
                "{$debrief->employee_name} has been terminated and their departure debrief is still open. Capture the remaining answers now.",
                $ctx,
            );

            if ($fired) {
                $this->service->emit(
                    $ctx,
                    $debrief,
                    'departure_debrief.escalated',
                    "The departure debrief for {$debrief->employee_name} was escalated: the employee has been terminated.",
                    'high',
                );
            }
        });
    }
}
