<?php

declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';
// tests/bootstrap.php maps the plugin namespace to src/ ONLY, so the
// Tests\Support namespace does NOT autoload (measured in Task 4).
require_once __DIR__.'/Support/FakeStaffDirectory.php';

use App\Events\TaskRequested;
use App\Plugins\PluginSettings;
use Illuminate\Support\Facades\Event;
use Vctrs\Plugins\StaffHub\StaffDirectory;
use Vctrs\Plugins\VbDepartureDebrief\Jobs\ChaseOpenDebriefsJob;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Models\DebriefReminder;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefService;
use Vctrs\Plugins\VbDepartureDebrief\Tests\Support\FakeStaffDirectory;

const SWEEP_EMP_ID = '88888888-8888-8888-8888-888888888888';

function openDebriefDueIn(int $days, $ctx): Debrief
{
    return app(DebriefService::class)->open([
        'employeeId' => SWEEP_EMP_ID,
        'lastDay' => now()->addDays($days)->toDateString(),
    ], $ctx);
}

// No pluginRunMigrations() here — test-in-app.sh pre-migrates COMMITTED and the
// in-transaction ALTER TABLE would deadlock the app_user connection (Task 2).
beforeEach(function () {
    app()->instance(StaffDirectory::class, new FakeStaffDirectory([[
        'id' => SWEEP_EMP_ID,
        'display_name' => 'Jo Meyer',
        'department_name' => 'Service',
        'is_active' => true,
        'status' => 'active',
    ]]));
});

it('fires a chase task once the 14-day threshold is crossed', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    $debrief = openDebriefDueIn(14, $ctx);

    Event::fake([TaskRequested::class]);
    (new ChaseOpenDebriefsJob($ctx->activeTenantType(), $ctx->activeTenantId()))->handle();

    Event::assertDispatched(TaskRequested::class, fn ($e) =>
        $e->assignedTo === $debrief->owner_user_id
        && $e->department === 'Service'
        && $e->priority === 'normal');
});

it('is idempotent across repeated runs on the same day', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    openDebriefDueIn(14, $ctx);

    Event::fake([TaskRequested::class]);
    // A fresh instance each time: the platform re-dispatches, it does not reuse.
    foreach (range(1, 3) as $ignored) {
        (new ChaseOpenDebriefsJob($ctx->activeTenantType(), $ctx->activeTenantId()))->handle();
    }

    Event::assertDispatchedTimes(TaskRequested::class, 1);
});

it('fires every threshold already crossed, each exactly once', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    // Due tomorrow: 14, 7 and 1 have all been crossed.
    openDebriefDueIn(1, $ctx);

    Event::fake([TaskRequested::class]);
    (new ChaseOpenDebriefsJob($ctx->activeTenantType(), $ctx->activeTenantId()))->handle();

    Event::assertDispatchedTimes(TaskRequested::class, 3);
    expect(DebriefReminder::count())->toBe(3);
    expect(DebriefReminder::pluck('threshold_days')->sort()->values()->all())->toBe([1, 7, 14]);
});

it('marks the innermost threshold high priority', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    openDebriefDueIn(1, $ctx);

    Event::fake([TaskRequested::class]);
    (new ChaseOpenDebriefsJob($ctx->activeTenantType(), $ctx->activeTenantId()))->handle();

    Event::assertDispatched(TaskRequested::class, fn ($e) => $e->priority === 'high');
});

it('ignores completed, cancelled, and null-last_day debriefs', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);

    $completed = openDebriefDueIn(1, $ctx);
    app(DebriefService::class)->complete($completed, 'done', 'manual', $ctx);

    $cancelled = openDebriefDueIn(1, $ctx);
    $cancelled->status = Debrief::STATUS_CANCELLED;
    $cancelled->save();

    $noDate = app(DebriefService::class)->open(['employeeId' => SWEEP_EMP_ID], $ctx);
    expect($noDate->last_day)->toBeNull();

    Event::fake([TaskRequested::class]);
    (new ChaseOpenDebriefsJob($ctx->activeTenantType(), $ctx->activeTenantId()))->handle();

    Event::assertNotDispatched(TaskRequested::class);
});

it('does nothing at all when chasing is disabled', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    openDebriefDueIn(1, $ctx);

    // DebriefSettings reads ONLY PluginSettings::resolve(); binding a subclass
    // that reports chaseEnabled=false is the real seam. (The manifest-backed
    // resolve() returns bare defaults in a job/unit test because no install
    // registered this plugin's manifest with the PluginManager singleton, so a
    // config() or PluginNamespace override would never be read back here.)
    app()->instance(PluginSettings::class, new class extends PluginSettings
    {
        public function resolve(string $slug): array
        {
            return ['chaseEnabled' => false];
        }
    });

    Event::fake([TaskRequested::class]);
    (new ChaseOpenDebriefsJob($ctx->activeTenantType(), $ctx->activeTenantId()))->handle();

    // No tasks AND no ledger rows: re-enabling later must not retro-fire.
    Event::assertNotDispatched(TaskRequested::class);
    expect(DebriefReminder::count())->toBe(0);
});
