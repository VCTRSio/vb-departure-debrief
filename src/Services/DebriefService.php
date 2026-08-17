<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Services;

use App\Events\FeedEventRequested;
use App\Support\EntityReferenceService;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Vctrs\Plugins\VbDepartureDebrief\Exceptions\EmployeeNotResolvableException;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Models\DebriefResponse;
use Vctrs\Plugins\VbDepartureDebrief\Support\DebriefRelation;
use Vctrs\Plugins\VbDepartureDebrief\Support\DebriefSettings;
use Vctrs\Plugins\VbDepartureDebrief\Support\QuestionBank;
use Vctrs\Plugins\VbDepartureDebrief\Support\StaffLookup;

/**
 * Owns the debrief state transitions. Controllers validate and delegate here;
 * the termination listener and the chase sweep come through here too.
 *
 * INTENDED INVARIANT: this is the only writer of status / completed_at /
 * urgency. Not yet fully true — DebriefController::update() still writes the
 * single HR-initiated `cancelled` transition inline, so that path emits no
 * feed event and enforces no from-state. Folding it into a cancel() here is
 * the right home for it when the remaining transitions land.
 */
class DebriefService
{
    public const PLUGIN_NAMESPACE = 'vb-departure-debrief';

    public const SOURCE_TYPE = 'vb-departure-debrief';

    /**
     * Open a debrief against a still-ACTIVE employee.
     *
     * The employee MUST be resolvable right now: StaffDirectory::lookup()
     * filters is_active AND status='active', so a terminated employee returns
     * null and there is no other sanctioned way to learn their name. That is
     * precisely why the debrief is opened before departure, and why we
     * snapshot identity here rather than resolving it on read.
     *
     * tenure_years and last_day are HR-ENTERED, never derived: hire_date and
     * termination_date are not in StaffHubEmployee::SAFE_FIELDS, so the seam
     * cannot supply them even while the employee is active.
     *
     * @param  array{employeeId: string, lastDay?: ?string, tenureYears?: float|int|string|null, departureReason?: ?string}  $input
     */
    public function open(array $input, TenantContext $ctx): Debrief
    {
        $employeeId = (string) $input['employeeId'];

        // No includePii: opening needs identity, not email. The PII-gated
        // work_email read belongs only to the detail endpoint.
        $employee = StaffLookup::lookup(
            $ctx->activeTenantType(),
            $ctx->activeTenantId(),
            $employeeId,
        );

        if ($employee === null) {
            throw new EmployeeNotResolvableException(
                'That employee is not resolvable as an active staff record. A departure debrief must be opened before the employee is terminated.',
            );
        }

        $debrief = DB::transaction(function () use ($input, $ctx, $employeeId, $employee): Debrief {
            $debrief = Debrief::create([
                'employee_id' => $employeeId,
                'employee_name' => (string) ($employee['display_name'] ?? 'Unknown'),
                'employee_number' => $employee['employee_number'] ?? null,
                'employee_title' => $employee['title'] ?? null,
                'employee_department_id' => $employee['department_id'] ?? null,
                'employee_department_name' => $employee['department_name'] ?? null,
                'tenure_years' => $input['tenureYears'] ?? null,
                'last_day' => $input['lastDay'] ?? null,
                'departure_reason' => $input['departureReason'] ?? null,
                'status' => Debrief::STATUS_DRAFT,
                'urgency' => Debrief::URGENCY_NORMAL,
                'owner_user_id' => $ctx->userId(),
            ]);

            $this->seedResponses($debrief);

            return $debrief;
        });

        // Cross-domain edge. Never a FK — the target lives in another plugin.
        app(EntityReferenceService::class)->link(
            $ctx->activeTenantType(),
            $ctx->activeTenantId(),
            DebriefRelation::DEBRIEF_SOURCE_TYPE,
            $debrief->id,
            DebriefRelation::STAFF_TARGET_TYPE,
            $employeeId,
            DebriefRelation::DEBRIEFS,
            $ctx->userId() !== '' ? $ctx->userId() : null,
        );

        $this->emit($ctx, $debrief, 'departure_debrief.opened',
            "A departure debrief was opened for {$debrief->employee_name}.");

        return $debrief->refresh();
    }

    /** Seed one response row per bank question, preserving presentation order. */
    public function seedResponses(Debrief $debrief): void
    {
        $questions = QuestionBank::questions(DebriefSettings::includeCandidFeedback());

        foreach ($questions as $i => $q) {
            DebriefResponse::create([
                'debrief_id' => $debrief->id,
                'category' => $q['category'],
                'question_key' => $q['key'],
                // Copied, not referenced: revising the bank later must not
                // rewrite the meaning of an interview already conducted.
                'question_text' => $q['text'],
                'question_source' => DebriefResponse::SOURCE_BANK,
                'sort_order' => $i,
            ]);
        }
    }

    /** Fire-and-forget activity. A feed failure must never fail the write. */
    public function emit(TenantContext $ctx, Debrief $debrief, string $eventType, string $summary, string $priority = 'normal'): void
    {
        try {
            event(new FeedEventRequested(
                tenantType: $ctx->activeTenantType(),
                tenantId: $ctx->activeTenantId(),
                actorType: $ctx->userId() !== '' ? 'user' : 'system',
                actorId: $ctx->userId() !== '' ? $ctx->userId() : TenantContext::SYSTEM_ACTOR,
                sourceType: self::SOURCE_TYPE,
                sourceId: $debrief->id,
                pluginNamespace: self::PLUGIN_NAMESPACE,
                eventType: $eventType,
                summary: $summary,
                priority: $priority,
            ));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
