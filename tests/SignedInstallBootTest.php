<?php

declare(strict_types=1);

/**
 * THE proof: a SIGNED vb-departure-debrief artifact installs into the host,
 * is admitted at a real trust tier, its migrations run, its provider boots,
 * and its routes answer a session-authed HTTP request.
 *
 * This is the exact regression the vb-native spike caught: uploaded
 * server-code plugins that never boot in a web request, so their routes 404.
 * Nothing here is mocked — the ZIP is built from the read-only plugin mount at
 * env PLUGIN_SRC and signed with the real Angus Fox publisher key from env
 * PLUGIN_PRIV / PLUGIN_PUB (never hardcoded, never committed).
 *
 * TRUST TIER — measured, not assumed. pluginInstallSignedAndBoot() hands the
 * publisher pubkey to the host as `plugins.registry_pubkey`, and Keyring's
 * back-compat path turns that single key into a synthetic keyring entry with
 * keyId `registry-pubkey` (our own `angusfox-ed25519-2026` key id never
 * reaches the host through that seam). This host allowlists `registry-pubkey`
 * in `plugins.first_party_key_ids`, so FirstPartyKeys::trustLevelFor() admits
 * the artifact at `signed_first_party` — the tier that lets uploaded PHP run
 * without a per-tenant consent grant. Asserting the tier is the point: it is
 * what makes the boot below legitimate rather than accidental.
 *
 * NO widget assertions here: manifest.json ships no `widgets` block yet (the
 * cards and their resolvers land together in a later task), so there is
 * nothing to prove and a widget assertion would be asserting a feature that
 * does not exist.
 */

use App\Models\Plugin;
use App\Plugins\PluginLifecycle;
use App\Plugins\PluginManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require_once __DIR__.'/bootstrap.php';

afterEach(function () {
    // The install extracts to storage/app/plugins/<slug> — a non-transactional
    // on-disk write that survives the test's DB rollback.
    File::deleteDirectory(storage_path('app/plugins/vb-departure-debrief'));
});

it('installs signed, boots its server code, and serves its session-authed routes', function () {
    // Guard: the harness must have supplied the real key material and the mount.
    expect(getenv('PLUGIN_PRIV'))->not->toBeFalse();
    expect(is_dir(pluginSrc()))->toBeTrue();

    $user = pluginTestUser('rooftop_owner');
    $ctx = pluginBindTenant($user->id);

    // Signed install → refresh → explicit migrate (core-gap workaround) → boot.
    pluginInstallSignedAndBoot($ctx);

    // The installer persisted the trust tier derived from the signing key id.
    expect(Plugin::where('slug', 'vb-departure-debrief')->value('trust'))
        ->toBe('signed_first_party');

    // The plugin's server code actually executed (register() ran).
    expect(app(PluginManager::class)->serverCodeRan('vb-departure-debrief'))->toBeTrue();

    // Migrations ran: every table the domain depends on exists.
    foreach ([
        'vb_departure_debrief_debriefs',
        'vb_departure_debrief_responses',
        'vb_departure_debrief_reminders',
    ] as $table) {
        expect(Schema::hasTable($table))->toBeTrue("{$table} missing after signed install");
    }

    // This plugin ships enabledByDefault:false, so the signed install leaves it
    // deactivated and no role holds its permissions yet. Enabling it for the
    // tenant applies the manifest's permissionGrants, so the rooftop_owner role
    // then holds vb-departure-debrief.debriefs.read.rooftop and the route's
    // `can:` gate answers 200 instead of 403.
    app(PluginLifecycle::class)->enable('vb-departure-debrief');

    // The payoff: a real HTTP request through the `web` + `session-api` stack
    // reaches a route the booted plugin registered, and answers the canonical
    // ApiResponse envelope rather than a 404.
    $this->actingAs($user)
        ->getJson('/api/v1/vb-departure-debrief/debriefs')
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.debriefs', []);

    // The per-debrief route is live too. Its body is a stub until the read model
    // lands, so it answers 404 — and an UNREGISTERED /api/v1/* path answers 404
    // in the very same envelope (the host's exception handler renders every API
    // 404 as ApiResponse::error('Not found', 404)). Two things therefore keep
    // this discriminating: the body carries the controller's own message, which
    // the generic handler can never produce, and the router reports that OUR
    // named route is what served the request.
    //
    // Route::has() is deliberately NOT used: RouteCollection's name lookup is
    // refreshed once on app boot, and a plugin registers its routes long after
    // that, so a fluent ->name() on a late-registered route is missing from the
    // lookup even though the route dispatches correctly.
    $this->actingAs($user)
        ->getJson('/api/v1/vb-departure-debrief/debriefs/'.Str::uuid()->toString())
        ->assertStatus(404)
        ->assertJsonPath('status', 'error')
        ->assertJsonPath('error', 'Debrief not found.');

    expect(Route::currentRouteName())->toBe('vb-departure-debrief.api.debriefs.show');
});
