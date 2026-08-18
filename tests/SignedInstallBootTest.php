<?php

declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';

/**
 * THE proof: a SIGNED vb-departure-debrief artifact installs into the host,
 * is admitted at a real trust tier, its migrations run, its provider boots,
 * and its routes answer a session-authed HTTP request.
 *
 * SCOPE OF THE BOOT CLAIM — the provider is booted by the test harness, not by
 * the host's own request lifecycle: pluginInstallSignedAndBoot() calls
 * PluginManager::bootProviders() explicitly. What this test proves is that the
 * routes a booted provider registered serve a real session-authed request. It
 * does NOT prove that a fresh web request boots a freshly-installed plugin on
 * its own — that hook is the host's, and is out of scope here.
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
 * reaches the host through that seam). The test PINS `registry-pubkey` into
 * `plugins.first_party_key_ids` (see below) rather than relying on the host's
 * env, so FirstPartyKeys::trustLevelFor() admits the artifact at
 * `signed_first_party` — the tier that lets uploaded PHP run without a
 * per-tenant consent grant. Asserting the tier is the point: it is what makes
 * the boot below legitimate rather than accidental.
 *
 * WIDGET REGISTRATION — the two-part registration (manifest.json cards +
 * VbDepartureDebriefServiceProvider::widgets() resolvers) is wired end to end.
 * The host merges every enabled plugin's resolvers into one registry read via
 * PluginManager::widgets() (there is no per-slug widgetsFor() accessor); after
 * enable() this plugin's keys are present in that registry.
 */

use App\Models\Plugin;
use App\Plugins\PluginLifecycle;
use App\Plugins\PluginManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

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

    // PIN THE ALLOWLIST — this precondition is committed, never ambient. The
    // harness feeds the publisher pubkey through the `plugins.registry_pubkey`
    // back-compat seam, which Keyring flattens to keyId `registry-pubkey`; the
    // committed config default (`vctrs-ed25519-2026`) does not contain it, so on
    // a host without a VCTRS_PLUGIN_FIRST_PARTY_KEY_IDS override the artifact
    // would be admitted `signed_third_party`, TrustPolicy would stop
    // short-circuiting, PluginMigrator would log "Plugin migration skipped" and
    // create no tables — and this test would fail as if the PLUGIN were broken.
    // FirstPartyKeys::isFirstParty() reads this config on every call, so setting
    // it here (before the install computes the tier) is what decides the tier.
    config()->set('plugins.first_party_key_ids', ['registry-pubkey']);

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
    // enable() returns null when no INSTALLED row exists for this tenant, which
    // would otherwise surface as a puzzling 403 on the request below. Localize it.
    expect(app(PluginLifecycle::class)->enable('vb-departure-debrief'))
        ->not->toBeNull('enable() found no INSTALLED install row to activate');

    // Two-part widget registration is live: enabling the plugin merged its
    // resolvers into the host widget registry. Its three keys must be present —
    // a manifest card whose resolver is missing would render then 404.
    $widgets = app(PluginManager::class)->widgets();
    expect($widgets)->toHaveKeys([
        'vb-departure-debrief.openDebriefs',
        'vb-departure-debrief.overdueDebriefs',
        'vb-departure-debrief.recentCompletions',
    ]);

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
        // COUPLING NOTE FOR TASK 5: this exact string is DebriefController::show()'s
        // current stub message. Task 5 replaces that method — it must either keep
        // this message or update this assertion, or this test fails for a reason
        // that has nothing to do with signed install + boot.
        ->assertJsonPath('error', 'Debrief not found.');

    expect(Route::currentRouteName())->toBe('vb-departure-debrief.api.debriefs.show');
});
