<?php

declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';
// tests/bootstrap.php maps the plugin namespace to src/ ONLY, so the
// Tests\Support namespace does NOT autoload (measured in Task 4).
require_once __DIR__.'/Support/FakeStaffDirectory.php';

/**
 * The permission GATE on every HTTP route: each route carries a coarse
 * `can:<ability>` middleware, and this file proves — end to end, through the
 * real `web` + `session-api` stack on a signed, installed, booted, enabled
 * plugin — that a user WITHOUT the ability is refused (403) and a user WITH it
 * is admitted.
 *
 * The four abilities are NOT interchangeable. The load-bearing separation is
 * that `debriefs.export.rooftop` is its own ability: a read-only viewer must
 * never be able to DOWNLOAD the file (tribal knowledge + candid feedback about
 * the employer). The cross-check at the bottom pins that a holder of ONLY
 * `debriefs.read.rooftop` is refused export.
 *
 * Deny is expressed with a `-<ability>` membership override, which beats the
 * enable-time role grant — otherwise rooftop_owner would hold every ability and
 * no negative test could exist.
 */

use App\Models\User;
use App\Plugins\PluginLifecycle;
use App\Support\TenantContext;
use Illuminate\Support\Facades\File;
use Vctrs\Plugins\StaffHub\StaffDirectory;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Models\DebriefResponse;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefService;
use Vctrs\Plugins\VbDepartureDebrief\Tests\Support\FakeStaffDirectory;

const VB_DD_GATE_EMP_ID = '77777777-7777-7777-7777-777777777777';

const READ = 'vb-departure-debrief.debriefs.read.rooftop';
const MANAGE = 'vb-departure-debrief.debriefs.manage.rooftop';
const EXPORT = 'vb-departure-debrief.debriefs.export.rooftop';

afterEach(function () {
    // The install extracts to storage/app/plugins/<slug> — a non-transactional
    // on-disk write that survives the test's DB rollback.
    File::deleteDirectory(storage_path('app/plugins/vb-departure-debrief'));
});

/**
 * Install + boot + enable the signed plugin for the tenant, bind the active
 * staff fake, and return the ctx user (a rooftop_owner who — via the manifest's
 * permissionGrants applied on enable — holds every ability). Deny specific
 * abilities per-user with `pluginTestUser('rooftop_owner', ['-<ability>'])`.
 *
 * The fake is bound AFTER bootProviders() on purpose: staff-hub's own provider
 * boots in that call and would otherwise re-bind the real seam over the fake.
 */
function bootGate(): User
{
    $user = pluginTestUser('rooftop_owner');
    $ctx = pluginBindTenant($user->id);

    // Pin the allowlist so the artifact is admitted signed_first_party — see
    // SignedInstallBootTest for the full reasoning.
    config()->set('plugins.first_party_key_ids', ['registry-pubkey']);

    pluginInstallSignedAndBoot($ctx);

    expect(app(PluginLifecycle::class)->enable('vb-departure-debrief'))
        ->not->toBeNull('enable() found no INSTALLED install row to activate');

    app()->instance(StaffDirectory::class, new FakeStaffDirectory([[
        'id' => VB_DD_GATE_EMP_ID,
        'display_name' => 'Dana Reeves',
        'department_name' => 'Service',
        'is_active' => true,
        'status' => 'active',
    ]]));

    return $user;
}

/** Open a fresh debrief through the service (staff fake already bound). */
function seedGateDebrief(): Debrief
{
    return app(DebriefService::class)->open([
        'employeeId' => VB_DD_GATE_EMP_ID,
        'lastDay' => now()->addDays(10)->toDateString(),
    ], app(TenantContext::class));
}

// ── GET /debriefs — debriefs.read.rooftop ───────────────────────────────────

it('admits GET /debriefs with read and returns the success envelope with a traceId', function () {
    $owner = bootGate();

    $response = $this->actingAs($owner)
        ->getJson('/api/v1/vb-departure-debrief/debriefs')
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.debriefs', []);

    // The canonical envelope carries a non-empty traceId on every response.
    expect($response->json('status'))->toBe('success');
    expect($response->json('traceId'))->toBeString()->not->toBe('');
});

it('refuses GET /debriefs without read (403)', function () {
    bootGate();
    $denied = pluginTestUser('rooftop_owner', ['-'.READ]);

    $this->actingAs($denied)
        ->getJson('/api/v1/vb-departure-debrief/debriefs')
        ->assertStatus(403);
});

// ── GET /debriefs/{id} — debriefs.read.rooftop ──────────────────────────────

it('admits GET /debriefs/{id} with read and refuses it without', function () {
    $owner = bootGate();
    $debrief = seedGateDebrief();

    $this->actingAs($owner)
        ->getJson('/api/v1/vb-departure-debrief/debriefs/'.$debrief->id)
        ->assertOk()
        ->assertJsonPath('data.debrief.id', $debrief->id);

    $denied = pluginTestUser('rooftop_owner', ['-'.READ]);
    $this->actingAs($denied)
        ->getJson('/api/v1/vb-departure-debrief/debriefs/'.$debrief->id)
        ->assertStatus(403);
});

// ── GET /config — debriefs.read.rooftop ─────────────────────────────────────

it('admits GET /config with read (returning the AI flags) and refuses it without', function () {
    $owner = bootGate();

    $this->actingAs($owner)
        ->getJson('/api/v1/vb-departure-debrief/config')
        ->assertOk()
        ->assertJsonPath('status', 'success')
        // Manifest defaults with no stored settings: aiEnabled true, provider 'anthropic'.
        ->assertJsonPath('data.aiEnabled', true)
        ->assertJsonPath('data.aiProvider', 'anthropic');

    $denied = pluginTestUser('rooftop_owner', ['-'.READ]);
    $this->actingAs($denied)
        ->getJson('/api/v1/vb-departure-debrief/config')
        ->assertStatus(403);
});

// ── POST /debriefs — debriefs.manage.rooftop ────────────────────────────────

it('admits POST /debriefs with manage and refuses it without', function () {
    $owner = bootGate();

    $this->actingAs($owner)
        ->postJson('/api/v1/vb-departure-debrief/debriefs', [
            'employeeId' => VB_DD_GATE_EMP_ID,
            'lastDay' => now()->addDays(10)->toDateString(),
        ])
        ->assertStatus(201)
        ->assertJsonPath('status', 'success');

    $denied = pluginTestUser('rooftop_owner', ['-'.MANAGE]);
    $this->actingAs($denied)
        ->postJson('/api/v1/vb-departure-debrief/debriefs', [
            'employeeId' => VB_DD_GATE_EMP_ID,
            'lastDay' => now()->addDays(10)->toDateString(),
        ])
        ->assertStatus(403);
});

// ── PUT /debriefs/{id} — debriefs.manage.rooftop ────────────────────────────

it('admits PUT /debriefs/{id} with manage and refuses it without', function () {
    $owner = bootGate();
    $debrief = seedGateDebrief();

    $this->actingAs($owner)
        ->putJson('/api/v1/vb-departure-debrief/debriefs/'.$debrief->id, ['tenureYears' => 4.0])
        ->assertOk()
        ->assertJsonPath('status', 'success');

    $denied = pluginTestUser('rooftop_owner', ['-'.MANAGE]);
    $this->actingAs($denied)
        ->putJson('/api/v1/vb-departure-debrief/debriefs/'.$debrief->id, ['tenureYears' => 4.0])
        ->assertStatus(403);
});

// ── PUT /debriefs/{id}/responses/{rid} — debriefs.manage.rooftop ─────────────

it('admits PUT /debriefs/{id}/responses/{rid} with manage and refuses it without', function () {
    $owner = bootGate();
    $debrief = seedGateDebrief();
    $responseId = DebriefResponse::where('debrief_id', $debrief->id)->orderBy('sort_order')->firstOrFail()->id;

    $this->actingAs($owner)
        ->putJson('/api/v1/vb-departure-debrief/debriefs/'.$debrief->id.'/responses/'.$responseId, [
            'answerText' => 'I balanced the till each night.',
        ])
        ->assertOk()
        ->assertJsonPath('status', 'success');

    $denied = pluginTestUser('rooftop_owner', ['-'.MANAGE]);
    $this->actingAs($denied)
        ->putJson('/api/v1/vb-departure-debrief/debriefs/'.$debrief->id.'/responses/'.$responseId, [
            'answerText' => 'should never land',
        ])
        ->assertStatus(403);
});

// ── POST /debriefs/{id}/responses — debriefs.manage.rooftop ──────────────────

it('admits POST /debriefs/{id}/responses with manage and refuses it without', function () {
    $owner = bootGate();
    $debrief = seedGateDebrief();

    $this->actingAs($owner)
        ->postJson('/api/v1/vb-departure-debrief/debriefs/'.$debrief->id.'/responses', [
            'category' => 'Risks & Landmines',
            'questionText' => 'Who else knows the alarm code?',
        ])
        ->assertStatus(201)
        ->assertJsonPath('status', 'success');

    $denied = pluginTestUser('rooftop_owner', ['-'.MANAGE]);
    $this->actingAs($denied)
        ->postJson('/api/v1/vb-departure-debrief/debriefs/'.$debrief->id.'/responses', [
            'category' => 'Risks & Landmines',
            'questionText' => 'should never land',
        ])
        ->assertStatus(403);
});

// ── POST /debriefs/{id}/complete — debriefs.manage.rooftop ───────────────────

it('admits POST /debriefs/{id}/complete with manage and refuses it without', function () {
    $owner = bootGate();

    // Denied first, on its own open debrief, so the gate is what stops it —
    // not a spent (already-completed) row.
    $forDenied = seedGateDebrief();
    $denied = pluginTestUser('rooftop_owner', ['-'.MANAGE]);
    $this->actingAs($denied)
        ->postJson('/api/v1/vb-departure-debrief/debriefs/'.$forDenied->id.'/complete', [
            'summaryMarkdown' => '## Handover',
            'summarySource' => 'manual',
        ])
        ->assertStatus(403);

    $forOwner = seedGateDebrief();
    $this->actingAs($owner)
        ->postJson('/api/v1/vb-departure-debrief/debriefs/'.$forOwner->id.'/complete', [
            'summaryMarkdown' => '## Handover',
            'summarySource' => 'manual',
        ])
        ->assertOk()
        ->assertJsonPath('status', 'success');
});

// ── GET /debriefs/{id}/export — debriefs.export.rooftop ──────────────────────

it('admits GET /debriefs/{id}/export with export and refuses it without', function () {
    $owner = bootGate();
    $debrief = seedGateDebrief();

    $this->actingAs($owner)
        ->get('/api/v1/vb-departure-debrief/debriefs/'.$debrief->id.'/export')
        ->assertOk();

    $denied = pluginTestUser('rooftop_owner', ['-'.EXPORT]);
    $this->actingAs($denied)
        ->get('/api/v1/vb-departure-debrief/debriefs/'.$debrief->id.'/export')
        ->assertStatus(403);
});

// ── GET /staff/assignable — debriefs.manage.rooftop ─────────────────────────

it('admits GET /staff/assignable with manage and refuses it without', function () {
    $owner = bootGate();

    $this->actingAs($owner)
        ->getJson('/api/v1/vb-departure-debrief/staff/assignable')
        ->assertOk()
        ->assertJsonPath('status', 'success');

    $denied = pluginTestUser('rooftop_owner', ['-'.MANAGE]);
    $this->actingAs($denied)
        ->getJson('/api/v1/vb-departure-debrief/staff/assignable')
        ->assertStatus(403);
});

// ── GET /question-bank — debriefs.manage.rooftop ────────────────────────────

it('admits GET /question-bank with manage and refuses it without', function () {
    $owner = bootGate();

    $this->actingAs($owner)
        ->getJson('/api/v1/vb-departure-debrief/question-bank')
        ->assertOk()
        ->assertJsonPath('status', 'success');

    $denied = pluginTestUser('rooftop_owner', ['-'.MANAGE]);
    $this->actingAs($denied)
        ->getJson('/api/v1/vb-departure-debrief/question-bank')
        ->assertStatus(403);
});

// ── THE SEPARATION: read alone is NOT export ────────────────────────────────

it('refuses export to a holder of ONLY debriefs.read (the reason export is its own ability)', function () {
    bootGate();
    $debrief = seedGateDebrief();

    // Keeps read (via the role grant), explicitly loses manage AND export.
    $readOnly = pluginTestUser('rooftop_owner', ['-'.MANAGE, '-'.EXPORT]);

    // It CAN read the debrief…
    $this->actingAs($readOnly)
        ->getJson('/api/v1/vb-departure-debrief/debriefs/'.$debrief->id)
        ->assertOk();

    // …but it must NOT be able to download it.
    $this->actingAs($readOnly)
        ->get('/api/v1/vb-departure-debrief/debriefs/'.$debrief->id.'/export')
        ->assertStatus(403);
});
