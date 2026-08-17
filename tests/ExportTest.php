<?php

declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';
// tests/bootstrap.php maps the plugin namespace to src/ ONLY, so the
// Tests\Support namespace does NOT autoload (measured in Task 4).
require_once __DIR__.'/Support/FakeStaffDirectory.php';

use App\Models\User;
use App\Plugins\PluginLifecycle;
use Illuminate\Support\Facades\File;
use Vctrs\Plugins\StaffHub\StaffDirectory;
use Vctrs\Plugins\VbDepartureDebrief\Models\DebriefResponse;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefExporter;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefService;
use Vctrs\Plugins\VbDepartureDebrief\Tests\Support\FakeStaffDirectory;

const EXPORT_EMP_ID = '66666666-6666-6666-6666-666666666666';

// No pluginRunMigrations() here — test-in-app.sh pre-migrates COMMITTED and the
// in-transaction ALTER TABLE would deadlock the app_user connection (Task 2).
beforeEach(function () {
    app()->instance(StaffDirectory::class, exportStaffFake());
});

afterEach(function () {
    // The install extracts to storage/app/plugins/<slug> — a non-transactional
    // on-disk write that survives the test's DB rollback (see DebriefApiTest).
    File::deleteDirectory(storage_path('app/plugins/vb-departure-debrief'));
});

function exportStaffFake(): FakeStaffDirectory
{
    return new FakeStaffDirectory([[
        'id' => EXPORT_EMP_ID,
        'display_name' => 'Priya Nair',
        'title' => 'Finance Manager',
        'department_name' => 'Finance',
        'is_active' => true,
        'status' => 'active',
    ]]);
}

/**
 * Install + boot the plugin so its routes dispatch, enable it for the tenant so
 * the manifest's permissionGrants reach the acting role, and re-bind the staff
 * fake (staff-hub's real provider boots during bootProviders() and would
 * otherwise shadow it). Returns the acting HR owner.
 */
function exportBootApi(): User
{
    $user = pluginTestUser('rooftop_owner');
    $ctx = pluginBindTenant($user->id);

    config()->set('plugins.first_party_key_ids', ['registry-pubkey']);
    pluginInstallSignedAndBoot($ctx);

    expect(app(PluginLifecycle::class)->enable('vb-departure-debrief'))
        ->not->toBeNull('enable() found no INSTALLED install row to activate');

    app()->instance(StaffDirectory::class, exportStaffFake());

    return $user;
}

it('renders markdown carrying the snapshot, answers, and summary', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    $debrief = app(DebriefService::class)->open([
        'employeeId' => EXPORT_EMP_ID,
        'lastDay' => '2026-09-01',
        'tenureYears' => 6.0,
        'departureReason' => 'voluntary',
    ], $ctx);

    $first = DebriefResponse::where('debrief_id', $debrief->id)->orderBy('sort_order')->first();
    app(DebriefService::class)->answer($first, 'Month-end close is mine.', $ctx);
    app(DebriefService::class)->complete($debrief->refresh(), '## Handover\n\nClose the month.', 'manual', $ctx);

    $md = app(DebriefExporter::class)->toMarkdown($debrief->refresh());

    expect($md)->toContain('Priya Nair');
    expect($md)->toContain('Finance Manager');
    expect($md)->toContain('2026-09-01');
    expect($md)->toContain('Month-end close is mine.');
    expect($md)->toContain('Close the month.');
    // Unanswered questions are marked, not silently dropped.
    expect($md)->toContain('_Not answered_');
    // Category headings are present.
    expect($md)->toContain('## Role Reality');
});

it('renders json with the same content', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    $debrief = app(DebriefService::class)->open([
        'employeeId' => EXPORT_EMP_ID,
        'lastDay' => '2026-09-01',
    ], $ctx);

    $data = app(DebriefExporter::class)->toArray($debrief->refresh());

    expect($data['employee']['name'])->toBe('Priya Nair');
    expect($data['responses'])->toBeArray()->not->toBeEmpty();
    expect($data['responses'][0])->toHaveKeys(['category', 'question', 'answer', 'source']);
});

it('builds a safe filename from the employee name', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    $debrief = app(DebriefService::class)->open([
        'employeeId' => EXPORT_EMP_ID,
        'lastDay' => '2026-09-01',
    ], $ctx);

    $name = app(DebriefExporter::class)->filename($debrief, 'md');
    expect($name)->toMatch('/^departure-debrief-priya-nair-[0-9a-f]{8}\.md$/');
});

it('streams the export as an attachment to a user who holds the export ability', function () {
    $owner = exportBootApi();

    $id = $this->actingAs($owner)
        ->postJson('/api/v1/vb-departure-debrief/debriefs', ['employeeId' => EXPORT_EMP_ID])
        ->assertStatus(201)
        ->json('data.debrief.id');

    $response = $this->actingAs($owner)
        ->get('/api/v1/vb-departure-debrief/debriefs/'.$id.'/export');

    $response->assertOk();
    // A raw file download, not the ApiResponse envelope.
    expect($response->headers->get('Content-Type'))->toContain('text/markdown');
    expect($response->headers->get('Content-Disposition'))
        ->toContain('attachment')
        ->toContain('departure-debrief-priya-nair-');
    expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff');
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    expect($response->getContent())->toContain('# Departure Debrief — Priya Nair');

    // JSON is the same artifact in the other format.
    $json = $this->actingAs($owner)
        ->get('/api/v1/vb-departure-debrief/debriefs/'.$id.'/export?format=json');
    $json->assertOk();
    expect($json->headers->get('Content-Type'))->toContain('application/json');
    expect($json->json('employee.name'))->toBe('Priya Nair');
});

it('refuses the export to a user who has read/manage but NOT the export ability', function () {
    $owner = exportBootApi();

    $id = $this->actingAs($owner)
        ->postJson('/api/v1/vb-departure-debrief/debriefs', ['employeeId' => EXPORT_EMP_ID])
        ->assertStatus(201)
        ->json('data.debrief.id');

    // department_manager is granted read.rooftop AND manage.rooftop by the
    // manifest — it can open and read this debrief — but NOT export.rooftop.
    // The export ability is deliberately its own gate, so the `can:` middleware
    // must refuse the download even though the row is plainly visible to them.
    $manager = pluginTestUser('department_manager');

    $this->actingAs($manager)
        ->getJson('/api/v1/vb-departure-debrief/debriefs/'.$id)
        ->assertOk();

    $this->actingAs($manager)
        ->get('/api/v1/vb-departure-debrief/debriefs/'.$id.'/export')
        ->assertForbidden();
});
