<?php

declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';
// tests/bootstrap.php maps the plugin namespace to src/ ONLY, so the
// Tests\Support namespace does NOT autoload (measured in Task 4).
require_once __DIR__.'/Support/FakeStaffDirectory.php';

/**
 * The open() path: HR opens a debrief against a still-ACTIVE employee.
 *
 * THE CONSTRAINT THIS FILE EXISTS TO PIN: StaffDirectory::lookup() filters
 * is_active AND status='active', so the departing employee becomes invisible
 * through the sanctioned seam at the exact moment they leave. Two consequences
 * are asserted below and must never regress:
 *
 *   1. A debrief can only be OPENED while the employee is still active —
 *      open() throws RuntimeException when the seam cannot resolve them.
 *   2. The employee_* columns are an identity SNAPSHOT taken once at open
 *      time. Without it a completed debrief degrades to an orphan UUID the
 *      moment termination fires.
 *
 * There is deliberately NO pluginRunMigrations() hook: scripts/test-in-app.sh
 * pre-migrates COMMITTED, and an in-transaction ALTER TABLE takes ACCESS
 * EXCLUSIVE for the life of the Pest transaction (see RlsIsolationTest).
 */

use App\Events\FeedEventRequested;
use App\Support\EntityReferenceService;
use Illuminate\Support\Facades\Event;
use Vctrs\Plugins\StaffHub\StaffDirectory;
use Vctrs\Plugins\VbDepartureDebrief\Exceptions\EmployeeNotResolvableException;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Models\DebriefResponse;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefService;
use Vctrs\Plugins\VbDepartureDebrief\Support\DebriefRelation;
use Vctrs\Plugins\VbDepartureDebrief\Support\QuestionBank;
use Vctrs\Plugins\VbDepartureDebrief\Tests\Support\FakeStaffDirectory;

const EMP_ID = '33333333-3333-3333-3333-333333333333';

beforeEach(function () {
    // The standalone harness may run with staff-hub DISABLED. Bind a fake —
    // test-only, no src change.
    app()->instance(StaffDirectory::class, new FakeStaffDirectory([[
        'id' => EMP_ID,
        'display_name' => 'Dana Ruiz',
        'employee_number' => 'E-4417',
        'title' => 'Service Advisor',
        'department_id' => '44444444-4444-4444-4444-444444444444',
        'department_name' => 'Service',
        'is_active' => true,
        'status' => 'active',
        'work_email' => 'dana@example.test',
    ]]));
});

it('snapshots the employee identity at open time', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);

    $debrief = app(DebriefService::class)->open([
        'employeeId' => EMP_ID,
        'lastDay' => now()->addDays(10)->toDateString(),
        'tenureYears' => 4.5,
        'departureReason' => 'voluntary',
    ], $ctx);

    expect($debrief->employee_id)->toBe(EMP_ID);
    expect($debrief->employee_name)->toBe('Dana Ruiz');
    expect($debrief->employee_number)->toBe('E-4417');
    expect($debrief->employee_title)->toBe('Service Advisor');
    expect($debrief->employee_department_name)->toBe('Service');
    expect($debrief->status)->toBe(Debrief::STATUS_DRAFT);
    expect($debrief->urgency)->toBe(Debrief::URGENCY_NORMAL);
    expect($debrief->owner_user_id)->toBe($ctx->userId());
    expect((float) $debrief->tenure_years)->toBe(4.5);
});

it('keeps the snapshot readable after the employee is terminated', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    $debrief = app(DebriefService::class)->open([
        'employeeId' => EMP_ID,
        'lastDay' => now()->addDays(10)->toDateString(),
    ], $ctx);

    // Simulate termination: the seam goes blind.
    app()->instance(StaffDirectory::class, new FakeStaffDirectory([[
        'id' => EMP_ID,
        'display_name' => 'Dana Ruiz',
        'is_active' => false,
        'status' => 'terminated',
    ]]));

    $reloaded = Debrief::findOrFail($debrief->id);
    expect($reloaded->employee_name)->toBe('Dana Ruiz');
});

it('seeds one response per bank question, in order', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    $debrief = app(DebriefService::class)->open([
        'employeeId' => EMP_ID,
        'lastDay' => now()->addDays(10)->toDateString(),
    ], $ctx);

    $responses = DebriefResponse::where('debrief_id', $debrief->id)
        ->orderBy('sort_order')->get();

    $expected = QuestionBank::questions(true);
    expect($responses)->toHaveCount(count($expected));
    expect($responses->first()->question_key)->toBe($expected[0]['key']);
    expect($responses->first()->question_text)->toBe($expected[0]['text']);
    expect($responses->first()->question_source)->toBe(DebriefResponse::SOURCE_BANK);
    expect($responses->pluck('sort_order')->all())->toBe(range(0, count($expected) - 1));
});

it('links the debrief to the staff employee and emits an opened event', function () {
    Event::fake([FeedEventRequested::class]);
    $ctx = pluginBindTenant(pluginTestUser()->id);

    $debrief = app(DebriefService::class)->open([
        'employeeId' => EMP_ID,
        'lastDay' => now()->addDays(10)->toDateString(),
    ], $ctx);

    $links = app(EntityReferenceService::class)->forSource(
        $ctx->activeTenantType(),
        $ctx->activeTenantId(),
        DebriefRelation::DEBRIEF_SOURCE_TYPE,
        $debrief->id,
    );
    expect($links)->toHaveCount(1);
    expect($links[0]['target_type'])->toBe(DebriefRelation::STAFF_TARGET_TYPE);
    expect($links[0]['target_id'])->toBe(EMP_ID);
    expect($links[0]['relation'])->toBe(DebriefRelation::DEBRIEFS);

    Event::assertDispatched(FeedEventRequested::class, fn ($e) => $e->eventType === 'departure_debrief.opened'
        && $e->sourceType === 'vb-departure-debrief'
        && $e->sourceId === $debrief->id);
});

it('refuses to open a debrief for an employee the seam cannot resolve', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);

    // A RuntimeException subclass, deliberately its OWN type: a bare
    // catch (RuntimeException) would also swallow QueryException.
    expect(fn () => app(DebriefService::class)->open([
        'employeeId' => '99999999-9999-9999-9999-999999999999',
        'lastDay' => now()->addDays(10)->toDateString(),
    ], $ctx))->toThrow(EmployeeNotResolvableException::class);

    expect(new EmployeeNotResolvableException)->toBeInstanceOf(RuntimeException::class);
});
