<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Services;

use App\Events\FeedEventRequested;
use App\Events\TaskRequested;
use App\Support\EntityReferenceService;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Vctrs\Plugins\VbDepartureDebrief\Exceptions\DebriefNotOpenException;
use Vctrs\Plugins\VbDepartureDebrief\Exceptions\EmployeeNotResolvableException;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Models\DebriefReminder;
use Vctrs\Plugins\VbDepartureDebrief\Models\DebriefResponse;
use Vctrs\Plugins\VbDepartureDebrief\Support\DebriefRelation;
use Vctrs\Plugins\VbDepartureDebrief\Support\DebriefSettings;
use Vctrs\Plugins\VbDepartureDebrief\Support\QuestionBank;
use Vctrs\Plugins\VbDepartureDebrief\Support\StaffLookup;

/**
 * Owns the debrief state transitions. Controllers validate and delegate here;
 * the termination listener and the chase sweep come through here too.
 *
 * INVARIANT: this is the only writer of status / completed_at / urgency.
 * DebriefController::update() delegates the HR-initiated `cancelled`
 * transition to cancel() below, so it enforces a from-state and emits the
 * same feed event every other transition emits. Controllers validate and
 * delegate; they never assign `status` themselves.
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

            // Cross-domain edge. Never a FK — the target lives in another
            // plugin. INSIDE the transaction on purpose: outside it, a
            // transient link failure returns 500 while a fully-formed debrief
            // is already committed with no edge, and the obvious retry opens a
            // SECOND debrief (open() has no idempotency on employee_id).
            // Safe to nest: link() is idempotent via firstOrCreate on its
            // unique tuple, and SystemContext::runAsTenant only swaps a
            // container binding + the tenant GUC, restoring both in a finally.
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

            return $debrief;
        });

        // Feed activity stays OUTSIDE the transaction and swallowed — see
        // emit(). Fire-and-forget: it must never fail (or roll back) the write.
        $this->emit($ctx, $debrief, 'departure_debrief.opened',
            "A departure debrief was opened for {$debrief->employee_name}.");

        return $debrief->refresh();
    }

    /**
     * Abandon an OPEN debrief (the employee stayed, or it was raised in error).
     *
     * The from-state guard is the point: `cancelled` is terminal, and without
     * it a COMPLETED debrief could be flipped to cancelled — silently losing a
     * finished interview, and leaving the chase sweep and the termination
     * listener reading a row whose status no longer describes it.
     *
     * @throws DebriefNotOpenException when the debrief has already reached a
     *                                 terminal status
     */
    public function cancel(Debrief $debrief, TenantContext $ctx): Debrief
    {
        if (! $debrief->isOpen()) {
            throw new DebriefNotOpenException(
                "That debrief is {$debrief->status}, not open, so it cannot be cancelled.",
            );
        }

        $debrief->status = Debrief::STATUS_CANCELLED;
        $debrief->save();

        $this->emit($ctx, $debrief, 'departure_debrief.cancelled',
            "The departure debrief for {$debrief->employee_name} was cancelled.");

        return $debrief;
    }

    /**
     * Save an answer. The first non-blank answer promotes the debrief out of
     * draft — a whitespace-only string is not an answer and must not promote.
     */
    public function answer(DebriefResponse $response, ?string $answer, TenantContext $ctx): DebriefResponse
    {
        $trimmed = $answer === null ? '' : trim($answer);
        $hasContent = $trimmed !== '';

        $response->answer_text = $hasContent ? $answer : null;
        $response->answered_at = $hasContent ? now() : null;
        $response->answered_by_user_id = $hasContent ? $ctx->userId() : null;
        $response->save();

        if ($hasContent) {
            $debrief = Debrief::find($response->debrief_id);
            if ($debrief !== null && $debrief->status === Debrief::STATUS_DRAFT) {
                $debrief->status = Debrief::STATUS_IN_PROGRESS;
                $debrief->save();
            }
        }

        return $response->refresh();
    }

    /**
     * Append an ad-hoc or accepted-AI question. question_key stays null —
     * only bank questions carry a stable key.
     */
    public function addQuestion(Debrief $debrief, string $category, string $text, string $source): DebriefResponse
    {
        $next = (int) DebriefResponse::query()
            ->where('debrief_id', $debrief->id)
            ->max('sort_order');

        $count = DebriefResponse::query()->where('debrief_id', $debrief->id)->count();

        return DebriefResponse::create([
            'debrief_id' => $debrief->id,
            'category' => $category,
            'question_key' => null,
            'question_text' => $text,
            'question_source' => $source,
            'sort_order' => $count === 0 ? 0 : $next + 1,
        ]);
    }

    /**
     * Finalise. The summary is always HR-approved text — an AI draft only
     * reaches here after a human has edited and accepted it, which is what
     * summary_source records.
     *
     * @throws DebriefNotOpenException when the debrief has already reached a
     *                                 terminal status
     */
    public function complete(Debrief $debrief, string $summaryMarkdown, string $summarySource, TenantContext $ctx): Debrief
    {
        if (! $debrief->isOpen()) {
            // Narrow domain exception, NOT a bare RuntimeException. QueryException
            // extends PDOException extends RuntimeException, so a controller
            // catching RuntimeException would answer a DB fault with a 422
            // carrying raw SQL. Mirrors EmployeeNotResolvableException (Task 5).
            throw new DebriefNotOpenException('Only an open debrief can be completed.');
        }

        $allowed = [Debrief::SUMMARY_SOURCE_AI_ASSISTED, Debrief::SUMMARY_SOURCE_MANUAL];

        $debrief->status = Debrief::STATUS_COMPLETED;
        $debrief->completed_at = now();
        $debrief->summary_markdown = $summaryMarkdown;
        $debrief->summary_source = in_array($summarySource, $allowed, true)
            ? $summarySource
            : Debrief::SUMMARY_SOURCE_MANUAL;
        $debrief->save();

        $this->emit($ctx, $debrief, 'departure_debrief.completed',
            "The departure debrief for {$debrief->employee_name} was completed.");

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

    /**
     * Claim a ledger slot and fire the chase/escalation task.
     *
     * The ledger INSERT comes first and its unique index is the idempotency
     * guard — a duplicate-key violation means another run (or a redelivered
     * event) already handled this threshold, so we return false rather than
     * double-firing. Read-then-write would be racy; this is not.
     *
     * Kept general on purpose: Task 9's daily sweep reuses this with real day
     * thresholds, so nothing here hard-codes the terminated sentinel (-1).
     */
    public function escalate(Debrief $debrief, int $threshold, string $reason, TenantContext $ctx): bool
    {
        try {
            // Wrap the guarded INSERT in its own (possibly nested) transaction.
            // Postgres aborts the WHOLE transaction on a constraint violation
            // until it is rolled back, so a bare INSERT here would poison an
            // enclosing transaction (e.g. the request/test transaction) once
            // the unique index fires on a redelivery. DB::transaction opens a
            // SAVEPOINT when already inside a transaction, so the 23505 rolls
            // back to that savepoint and the caller's transaction survives.
            DB::transaction(function () use ($debrief, $threshold): void {
                DebriefReminder::create([
                    'debrief_id' => $debrief->id,
                    'threshold_days' => $threshold,
                    'fired_at' => now(),
                ]);
            });
        } catch (QueryException $e) {
            // 23505 = unique_violation: already fired for this threshold.
            if (($e->errorInfo[0] ?? null) === '23505') {
                return false;
            }
            throw $e;
        }

        $urgent = $threshold <= 1;

        event(new TaskRequested(
            pluginNamespace: self::PLUGIN_NAMESPACE,
            tenantType: $ctx->activeTenantType(),
            tenantId: $ctx->activeTenantId(),
            requestedBy: TenantContext::SYSTEM_ACTOR,
            title: "Departure debrief for {$debrief->employee_name}",
            description: $reason,
            priority: $urgent ? 'high' : 'normal',
            assignedTo: $debrief->owner_user_id,
            department: $debrief->employee_department_name,
            dueAt: $debrief->last_day?->toDateString(),
        ));

        return true;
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
