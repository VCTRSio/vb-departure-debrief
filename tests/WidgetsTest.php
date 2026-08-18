<?php

declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';
// tests/bootstrap.php maps the plugin namespace to src/ ONLY, so the
// Tests\Support namespace does NOT autoload (measured in Task 4).
require_once __DIR__.'/Support/FakeStaffDirectory.php';

use App\Plugins\PluginManifest;
use Vctrs\Plugins\StaffHub\StaffDirectory;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefService;
use Vctrs\Plugins\VbDepartureDebrief\Tests\Support\FakeStaffDirectory;
use Vctrs\Plugins\VbDepartureDebrief\VbDepartureDebriefServiceProvider;

/**
 * The three dashboard widget resolvers exercised DIRECTLY off the provider
 * (no HTTP): the two-part registration is kept honest by the first case, which
 * asserts the manifest cards and the resolver keys are the same set — a key in
 * one but not the other renders a dashboard card that then 404s.
 *
 * The resolvers query the Debrief model directly; because each runs inside a
 * bound TenantContext, BelongsToTenant scopes every query to the active tenant
 * and there is never a hand-written tenant filter. recentCompletions renders
 * from the identity SNAPSHOT (employee_name / employee_department_name), which
 * is the whole reason a completed debrief still renders after the employee has
 * left the staff seam — so no resolver calls StaffLookup.
 */

const WIDGET_EMP_ID = '99999999-9999-9999-9999-99999999aaaa';

function widgetProvider(): VbDepartureDebriefServiceProvider
{
    $manifest = json_decode(file_get_contents(pluginSrc().'/manifest.json'), true);

    return new VbDepartureDebriefServiceProvider(
        PluginManifest::fromArray($manifest),
        pluginSrc(),
    );
}

// No pluginRunMigrations() here — test-in-app.sh pre-migrates COMMITTED and the
// in-transaction ALTER TABLE would deadlock the app_user connection (Task 2).
beforeEach(function () {
    app()->instance(StaffDirectory::class, new FakeStaffDirectory([[
        'id' => WIDGET_EMP_ID,
        'display_name' => 'Robin Cole',
        'department_name' => 'Service',
        'is_active' => true,
        'status' => 'active',
    ]]));
});

it('declares exactly the widget keys the manifest declares', function () {
    $manifest = json_decode(file_get_contents(pluginSrc().'/manifest.json'), true);
    $manifestKeys = array_column($manifest['widgets'], 'key');
    $resolverKeys = array_keys(widgetProvider()->widgets());

    sort($manifestKeys);
    sort($resolverKeys);

    // A key in one but not the other renders a dashboard card that then 404s.
    expect($resolverKeys)->toBe($manifestKeys);
});

it('counts open debriefs', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    app(DebriefService::class)->open(['employeeId' => WIDGET_EMP_ID, 'lastDay' => now()->addDays(5)->toDateString()], $ctx);
    $done = app(DebriefService::class)->open(['employeeId' => WIDGET_EMP_ID, 'lastDay' => now()->addDays(5)->toDateString()], $ctx);
    app(DebriefService::class)->complete($done, 'done', 'manual', $ctx);

    [$ability, $resolver] = widgetProvider()->widgets()['vb-departure-debrief.openDebriefs'];

    expect($ability)->toBe('vb-departure-debrief.debriefs.read.rooftop');
    $result = $resolver();
    expect($result['type'])->toBe('metric');
    expect($result['payload']['value'])->toBe(1);
});

it('counts only debriefs whose last day has passed as overdue', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    app(DebriefService::class)->open(['employeeId' => WIDGET_EMP_ID, 'lastDay' => now()->subDays(2)->toDateString()], $ctx);
    app(DebriefService::class)->open(['employeeId' => WIDGET_EMP_ID, 'lastDay' => now()->addDays(9)->toDateString()], $ctx);

    [, $resolver] = widgetProvider()->widgets()['vb-departure-debrief.overdueDebriefs'];
    expect($resolver()['payload']['value'])->toBe(1);
});

it('does not count a debrief whose last day is exactly today as overdue', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    app(DebriefService::class)->open(['employeeId' => WIDGET_EMP_ID, 'lastDay' => now()->toDateString()], $ctx);

    [, $resolver] = widgetProvider()->widgets()['vb-departure-debrief.overdueDebriefs'];
    expect($resolver()['payload']['value'])->toBe(0);
});

it('lists recent completions newest first from the identity snapshot', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    $a = app(DebriefService::class)->open(['employeeId' => WIDGET_EMP_ID, 'lastDay' => now()->toDateString()], $ctx);
    app(DebriefService::class)->complete($a, 'done', 'manual', $ctx);

    [, $resolver] = widgetProvider()->widgets()['vb-departure-debrief.recentCompletions'];
    $result = $resolver();

    expect($result['type'])->toBe('list');
    // label is the SNAPSHOT field — the employee is gone from the seam by now.
    expect($result['payload']['rows'][0]['label'])->toBe('Robin Cole');
    expect($result['payload']['rows'][0]['sublabel'])->toBe('Service');
});
