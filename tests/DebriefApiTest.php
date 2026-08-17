<?php

declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';
// tests/bootstrap.php maps the plugin namespace to src/ ONLY, so the
// Tests\Support namespace does NOT autoload (measured in Task 4).
require_once __DIR__.'/Support/FakeStaffDirectory.php';

/**
 * The HTTP surface of "open a debrief": the routes this task added actually
 * dispatch, their coarse `can:` gates admit an HR role, validation runs, and
 * the ApiResponse envelope carries the identity snapshot back.
 *
 * DebriefLifecycleTest proves the SERVICE. This file proves the WIRING — a
 * typo'd route, a wrong controller signature, or a missing permission grant
 * would otherwise go unnoticed until a later task consumed it.
 *
 * The install + boot sequence is the one proven in SignedInstallBootTest;
 * see that file for why each step is needed (core gap: PluginInstaller runs
 * migrations before PluginManager::refresh()).
 */

use App\Models\User;
use App\Plugins\PluginLifecycle;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Vctrs\Plugins\StaffHub\StaffDirectory;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Support\QuestionBank;
use Vctrs\Plugins\VbDepartureDebrief\Tests\Support\FakeStaffDirectory;

const VB_DD_API_EMP_ID = '55555555-5555-5555-5555-555555555555';

afterEach(function () {
    // The install extracts to storage/app/plugins/<slug> — a non-transactional
    // on-disk write that survives the test's DB rollback.
    File::deleteDirectory(storage_path('app/plugins/vb-departure-debrief'));
});

/**
 * Install + boot the plugin, enable it for the tenant so the manifest's
 * permissionGrants reach the role, and bind the staff fake.
 *
 * The fake is bound AFTER bootProviders() on purpose: staff-hub's own provider
 * boots in that call and would otherwise re-bind the real seam over the fake.
 *
 * Returns the acting HR user.
 */
function vbDdBootApi(): User
{
    $user = pluginTestUser('rooftop_owner');
    $ctx = pluginBindTenant($user->id);

    // Pin the allowlist so the artifact is admitted signed_first_party — see
    // SignedInstallBootTest for the full reasoning. Without it PluginMigrator
    // silently skips and this would fail as if the PLUGIN were broken.
    config()->set('plugins.first_party_key_ids', ['registry-pubkey']);

    pluginInstallSignedAndBoot($ctx);

    expect(app(PluginLifecycle::class)->enable('vb-departure-debrief'))
        ->not->toBeNull('enable() found no INSTALLED install row to activate');

    app()->instance(StaffDirectory::class, new FakeStaffDirectory([[
        'id' => VB_DD_API_EMP_ID,
        'display_name' => 'Marco Bell',
        'employee_number' => 'E-9002',
        'title' => 'Parts Manager',
        'department_id' => '66666666-6666-6666-6666-666666666666',
        'department_name' => 'Parts',
        'is_active' => true,
        'status' => 'active',
        'work_email' => 'marco@example.test',
    ]]));

    return $user;
}

it('opens a debrief over HTTP and reads it back with its seeded questions', function () {
    $user = vbDdBootApi();

    $created = $this->actingAs($user)
        ->postJson('/api/v1/vb-departure-debrief/debriefs', [
            'employeeId' => VB_DD_API_EMP_ID,
            'lastDay' => now()->addDays(21)->toDateString(),
            'tenureYears' => 7.5,
            'departureReason' => 'retirement',
        ])
        ->assertStatus(201)
        ->assertJsonPath('status', 'success')
        // The identity snapshot came back through the envelope, not a lookup.
        ->assertJsonPath('data.debrief.employee_name', 'Marco Bell')
        ->assertJsonPath('data.debrief.employee_number', 'E-9002')
        ->assertJsonPath('data.debrief.status', Debrief::STATUS_DRAFT);

    $id = $created->json('data.debrief.id');
    expect($id)->toBeString();

    $this->actingAs($user)
        ->getJson('/api/v1/vb-departure-debrief/debriefs/'.$id)
        ->assertOk()
        ->assertJsonPath('data.debrief.employee_title', 'Parts Manager')
        ->assertJsonCount(count(QuestionBank::questions(true)), 'data.responses')
        // rooftop_owner holds staff.pii.view.rooftop (config/rbac.php), so the
        // server opens the gate and reads work_email through the seam.
        ->assertJsonPath('data.workEmail', 'marco@example.test');

    // The same row read by a role WITHOUT staff.pii.view.rooftop. The gate is
    // the server's, not the client's: department_manager is granted
    // vb-departure-debrief.debriefs.read.rooftop by the manifest, so it reaches
    // the controller — and still gets no email.
    $manager = pluginTestUser('department_manager');
    $this->actingAs($manager)
        ->getJson('/api/v1/vb-departure-debrief/debriefs/'.$id)
        ->assertOk()
        ->assertJsonPath('data.debrief.employee_name', 'Marco Bell')
        ->assertJsonPath('data.workEmail', null);

    // And the new row shows up in the HR worklist.
    $this->actingAs($user)
        ->getJson('/api/v1/vb-departure-debrief/debriefs')
        ->assertOk()
        ->assertJsonPath('data.debriefs.0.id', $id);
});

it('lets HR revise the fields the staff seam can never supply', function () {
    $user = vbDdBootApi();

    $id = $this->actingAs($user)
        ->postJson('/api/v1/vb-departure-debrief/debriefs', [
            'employeeId' => VB_DD_API_EMP_ID,
        ])
        ->assertStatus(201)
        ->json('data.debrief.id');

    // tenure_years and last_day are HR-ENTERED: hire_date and termination_date
    // are not in the seam's SAFE_FIELDS, so no lookup could ever supply them.
    $newLastDay = now()->addDays(3)->toDateString();

    $this->actingAs($user)
        ->putJson('/api/v1/vb-departure-debrief/debriefs/'.$id, [
            'lastDay' => $newLastDay,
            'tenureYears' => 12.0,
        ])
        ->assertOk()
        ->assertJsonPath('status', 'success');

    $debrief = Debrief::findOrFail($id);
    expect($debrief->last_day->toDateString())->toBe($newLastDay);
    expect((float) $debrief->tenure_years)->toBe(12.0);

    // A rejected value never reaches the model.
    $this->actingAs($user)
        ->putJson('/api/v1/vb-departure-debrief/debriefs/'.$id, ['status' => 'completed'])
        ->assertStatus(422);

    expect(Debrief::findOrFail($id)->status)->toBe(Debrief::STATUS_DRAFT);
});

it('stamps the admin edit trail on every HR revision', function () {
    $user = vbDdBootApi();

    $id = $this->actingAs($user)
        ->postJson('/api/v1/vb-departure-debrief/debriefs', [
            'employeeId' => VB_DD_API_EMP_ID,
        ])
        ->assertStatus(201)
        ->json('data.debrief.id');

    // Freshly opened: nothing has been EDITED yet, so the trail is empty.
    $fresh = Debrief::findOrFail($id);
    expect($fresh->edited_at)->toBeNull();
    expect((int) $fresh->edit_count)->toBe(0);

    $this->actingAs($user)
        ->putJson('/api/v1/vb-departure-debrief/debriefs/'.$id, ['tenureYears' => 3.5])
        ->assertOk();

    // The edit went through AdminManageable::applyAdminEdit(), which fills the
    // model AND stamps these three. A hand-rolled fill + save() would leave
    // every one of them untouched — AuditObserver implements only updated()
    // and writes none of these columns, so nothing else compensates.
    $edited = Debrief::findOrFail($id);
    expect((float) $edited->tenure_years)->toBe(3.5);
    expect($edited->edited_at)->not->toBeNull();
    expect($edited->edited_by_id)->toBe($user->id);
    expect((int) $edited->edit_count)->toBe(1);

    // And it COUNTS edits — a second revision increments rather than re-stamps.
    $this->actingAs($user)
        ->putJson('/api/v1/vb-departure-debrief/debriefs/'.$id, [
            'departureReason' => 'voluntary',
        ])
        ->assertOk();

    expect((int) Debrief::findOrFail($id)->edit_count)->toBe(2);
});

it('refuses to cancel a debrief that is no longer open', function () {
    $user = vbDdBootApi();

    $id = $this->actingAs($user)
        ->postJson('/api/v1/vb-departure-debrief/debriefs', [
            'employeeId' => VB_DD_API_EMP_ID,
        ])
        ->assertStatus(201)
        ->json('data.debrief.id');

    // While it is OPEN, cancelling is the legitimate HR action.
    $this->actingAs($user)
        ->putJson('/api/v1/vb-departure-debrief/debriefs/'.$id, ['status' => 'cancelled'])
        ->assertOk()
        ->assertJsonPath('data.debrief.status', Debrief::STATUS_CANCELLED);

    // Now a SECOND debrief, driven to a terminal status. (Task 6 owns the
    // complete() transition; this test only needs the row in that state.)
    $other = $this->actingAs($user)
        ->postJson('/api/v1/vb-departure-debrief/debriefs', [
            'employeeId' => VB_DD_API_EMP_ID,
        ])
        ->assertStatus(201)
        ->json('data.debrief.id');

    $completed = Debrief::findOrFail($other);
    $completed->status = Debrief::STATUS_COMPLETED;
    $completed->completed_at = now();
    $completed->save();

    // THE REGRESSION THIS PINS: without a from-state guard this wrote
    // `cancelled` straight onto a FINISHED debrief — losing the completion
    // silently, emitting no feed event, and leaving the chase sweep and the
    // termination listener reading a status that no longer described the row.
    $this->actingAs($user)
        ->putJson('/api/v1/vb-departure-debrief/debriefs/'.$other, ['status' => 'cancelled'])
        ->assertStatus(422)
        ->assertJsonPath('status', 'error');

    expect(Debrief::findOrFail($other)->status)->toBe(Debrief::STATUS_COMPLETED);
});

it('answers 404, not 500, for an id that is not a uuid', function () {
    $user = vbDdBootApi();

    // `id` is a Postgres `uuid` column: a looser route constraint let `abc`
    // through to find(), where the driver raised `invalid input syntax for
    // type uuid` and the client got a 500 for an obvious typo.
    foreach (['abc', 'not-a-uuid', '11111111-1111-1111-1111-11111111111'] as $bad) {
        $this->actingAs($user)
            ->getJson('/api/v1/vb-departure-debrief/debriefs/'.$bad)
            ->assertStatus(404);

        $this->actingAs($user)
            ->putJson('/api/v1/vb-departure-debrief/debriefs/'.$bad, ['tenureYears' => 1.0])
            ->assertStatus(404);
    }
});

it('answers 422 when the employee is not resolvable as active staff', function () {
    $user = vbDdBootApi();

    $this->actingAs($user)
        ->postJson('/api/v1/vb-departure-debrief/debriefs', [
            'employeeId' => Str::uuid()->toString(),
            'lastDay' => now()->addDays(5)->toDateString(),
        ])
        ->assertStatus(422)
        ->assertJsonPath('status', 'error');
});

it('offers only still-active staff through the picker', function () {
    $user = vbDdBootApi();

    $this->actingAs($user)
        ->getJson('/api/v1/vb-departure-debrief/staff/assignable')
        ->assertOk()
        ->assertJsonPath('data.available', true)
        ->assertJsonCount(1, 'data.staff')
        ->assertJsonPath('data.staff.0.display_name', 'Marco Bell');

    // Terminate them: the seam goes blind, so the picker offers nobody — which
    // is exactly why a debrief must be opened before the last day.
    app()->instance(StaffDirectory::class, new FakeStaffDirectory([[
        'id' => VB_DD_API_EMP_ID,
        'display_name' => 'Marco Bell',
        'is_active' => false,
        'status' => 'terminated',
    ]]));

    $this->actingAs($user)
        ->getJson('/api/v1/vb-departure-debrief/staff/assignable')
        ->assertOk()
        ->assertJsonCount(0, 'data.staff');
});
