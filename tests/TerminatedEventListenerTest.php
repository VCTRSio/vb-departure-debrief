<?php

declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';
// tests/bootstrap.php maps the plugin namespace to src/ ONLY, so the
// Tests\Support namespace does NOT autoload (measured in Task 4).
require_once __DIR__.'/Support/FakeStaffDirectory.php';

use App\Events\FeedEventRequested;
use App\Events\TaskRequested;
use Illuminate\Support\Facades\Event;
use Vctrs\Plugins\StaffHub\StaffDirectory;
use Vctrs\Plugins\VbDepartureDebrief\Listeners\StaffHubEventListener;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Models\DebriefReminder;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefService;
use Vctrs\Plugins\VbDepartureDebrief\Tests\Support\FakeStaffDirectory;

const TERM_EMP_ID = '77777777-7777-7777-7777-777777777777';

function terminatedEvent(string $tenantId, string $employeeId): FeedEventRequested
{
    return new FeedEventRequested(
        tenantType: 'rooftop',
        tenantId: $tenantId,
        actorType: 'user',
        actorId: '00000000-0000-0000-0000-0000000000aa',
        sourceType: 'staff-hub',
        sourceId: $employeeId,
        pluginNamespace: 'staff-hub',
        eventType: 'staff.employee.terminated',
        summary: 'Alex Vance has been marked as terminated.',
    );
}

// No pluginRunMigrations() here — test-in-app.sh pre-migrates COMMITTED and the
// in-transaction ALTER TABLE would deadlock the app_user connection (Task 2).
beforeEach(function () {
    app()->instance(StaffDirectory::class, new FakeStaffDirectory([[
        'id' => TERM_EMP_ID,
        'display_name' => 'Alex Vance',
        'department_name' => 'Sales',
        'is_active' => true,
        'status' => 'active',
    ]]));
});

it('flips an open debrief to urgent and fires a high-priority task', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    $debrief = app(DebriefService::class)->open([
        'employeeId' => TERM_EMP_ID,
        'lastDay' => now()->addDays(3)->toDateString(),
    ], $ctx);

    Event::fake([TaskRequested::class, FeedEventRequested::class]);
    app(StaffHubEventListener::class)->handle(terminatedEvent($ctx->activeTenantId(), TERM_EMP_ID));

    $reloaded = Debrief::findOrFail($debrief->id);
    expect($reloaded->urgency)->toBe(Debrief::URGENCY_URGENT);
    expect($reloaded->terminated_event_at)->not->toBeNull();

    Event::assertDispatched(TaskRequested::class, fn ($e) =>
        $e->priority === 'high' && $e->assignedTo === $ctx->userId());
    Event::assertDispatched(FeedEventRequested::class, fn ($e) =>
        $e->eventType === 'departure_debrief.escalated');
});

it('never creates a debrief for an employee with none', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);

    Event::fake([TaskRequested::class]);
    app(StaffHubEventListener::class)->handle(terminatedEvent($ctx->activeTenantId(), TERM_EMP_ID));

    expect(Debrief::count())->toBe(0);
    Event::assertNotDispatched(TaskRequested::class);
});

it('escalates exactly once even if the event is redelivered', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    app(DebriefService::class)->open([
        'employeeId' => TERM_EMP_ID,
        'lastDay' => now()->addDays(3)->toDateString(),
    ], $ctx);

    Event::fake([TaskRequested::class]);
    $listener = app(StaffHubEventListener::class);
    $listener->handle(terminatedEvent($ctx->activeTenantId(), TERM_EMP_ID));
    $listener->handle(terminatedEvent($ctx->activeTenantId(), TERM_EMP_ID));

    Event::assertDispatchedTimes(TaskRequested::class, 1);
    expect(DebriefReminder::where('threshold_days', DebriefReminder::THRESHOLD_TERMINATED)->count())->toBe(1);
});

it('ignores an already-completed debrief', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    $debrief = app(DebriefService::class)->open([
        'employeeId' => TERM_EMP_ID,
        'lastDay' => now()->addDays(3)->toDateString(),
    ], $ctx);
    app(DebriefService::class)->complete($debrief, 'done', 'manual', $ctx);

    Event::fake([TaskRequested::class]);
    app(StaffHubEventListener::class)->handle(terminatedEvent($ctx->activeTenantId(), TERM_EMP_ID));

    Event::assertNotDispatched(TaskRequested::class);
    expect(Debrief::findOrFail($debrief->id)->urgency)->toBe(Debrief::URGENCY_NORMAL);
});

it('ignores events from other plugins and other event types', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    app(DebriefService::class)->open([
        'employeeId' => TERM_EMP_ID,
        'lastDay' => now()->addDays(3)->toDateString(),
    ], $ctx);

    Event::fake([TaskRequested::class]);
    $listener = app(StaffHubEventListener::class);

    $hired = new FeedEventRequested(
        tenantType: 'rooftop', tenantId: $ctx->activeTenantId(),
        actorType: 'user', actorId: '00000000-0000-0000-0000-0000000000aa',
        sourceType: 'staff-hub', sourceId: TERM_EMP_ID,
        pluginNamespace: 'staff-hub', eventType: 'staff.employee.hired',
        summary: 'hired',
    );
    $listener->handle($hired);

    $otherPlugin = new FeedEventRequested(
        tenantType: 'rooftop', tenantId: $ctx->activeTenantId(),
        actorType: 'user', actorId: '00000000-0000-0000-0000-0000000000aa',
        sourceType: 'inventory-hub', sourceId: TERM_EMP_ID,
        pluginNamespace: 'inventory-hub', eventType: 'staff.employee.terminated',
        summary: 'not staff-hub',
    );
    $listener->handle($otherPlugin);

    Event::assertNotDispatched(TaskRequested::class);
});
