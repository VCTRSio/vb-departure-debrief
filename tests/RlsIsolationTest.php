<?php

declare(strict_types=1);

/**
 * Cross-tenant isolation proof on vb_departure_debrief_debriefs, enforced by
 * Postgres FORCE ROW LEVEL SECURITY as the non-superuser app_user (pgsql_app) —
 * NOT by the Eloquent tenant scope.
 *
 * THREE HARNESS FACTS SHAPE THIS FILE (all learned the hard way):
 *
 * 1. NO beforeEach(pluginRunMigrations()). scripts/test-in-app.sh already runs
 *    this plugin's migrations COMMITTED before Pest opens its transaction.
 *    Re-running applyRls() inside the test transaction issues ALTER TABLE, which
 *    takes an ACCESS EXCLUSIVE lock held until the test ends — and the app_user
 *    SELECT below then blocks on it forever (observed: pg_stat_activity showed
 *    app_user "active / Lock / relation" against an "idle in transaction" owner).
 *
 * 2. The seed runs on `pgsql_ddl` — a clone of the pgsql (owner/superuser) config
 *    that DatabaseTransactions never wraps, hence autocommits. A row written on
 *    the default connection is uncommitted and therefore invisible to the SEPARATE
 *    app_user session, so it could never prove visibility either way. Same pattern
 *    as vb-loaner-fleet and vb-oem-cert. The superuser bypasses RLS, so it can seed.
 *
 * 3. $tenantB must NOT be PLUGIN_TEST_TENANT. The host defines
 *    PLUGIN_TEST_TENANT = '11111111-1111-1111-1111-111111111111', so using that
 *    literal as "tenant B" makes both cases same-tenant and proves nothing.
 */

use Illuminate\Support\Facades\DB;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;

require_once __DIR__.'/bootstrap.php';

/** Deliberately different from PLUGIN_TEST_TENANT (…1111), which is tenant A. */
const VB_DD_TENANT_B = '22222222-2222-2222-2222-222222222222';

/**
 * Write one debrief into tenant A, then read as tenant B on the RLS
 * connection. A leak here means the plugin auto-granted app_user across
 * tenants — the exact failure fail-closed RLS exists to prevent.
 */
it('never leaks a debrief across tenants on the app_user connection', function () {
    config(['database.connections.pgsql_ddl' => config('database.connections.pgsql')]);
    DB::purge('pgsql_ddl');
    DB::purge('pgsql_app');

    $tenantA = PLUGIN_TEST_TENANT;
    $tenantB = VB_DD_TENANT_B;
    $debriefId = null;

    try {
        pluginBindTenant('00000000-0000-0000-0000-0000000000aa', $tenantA);

        // Committed write on the owner clone. BelongsToTenant's creating hook is
        // what stamps tenant_type/tenant_id — never set by hand.
        $debrief = Debrief::on('pgsql_ddl')->create([
            'employee_id' => '33333333-3333-3333-3333-333333333333',
            'employee_name' => 'Tenant A Employee',
            'owner_user_id' => '00000000-0000-0000-0000-0000000000aa',
            'status' => Debrief::STATUS_DRAFT,
        ]);
        $debriefId = $debrief->id;
        expect($debrief->tenant_id)->toBe($tenantA);

        // Anti-false-pass: the row really is committed and WOULD be returned if
        // RLS were not enforcing (the superuser owner bypasses the policy).
        expect(DB::connection('pgsql_ddl')
            ->select('SELECT id FROM vb_departure_debrief_debriefs WHERE id = ?', [$debriefId]))
            ->toHaveCount(1);

        // Read back through the RLS role with tenant B's GUCs set. Scoped to the
        // row we just wrote so a sibling test's fixture can never make this pass
        // or fail for the wrong reason.
        $read = fn (): array => DB::connection('pgsql_app')
            ->select('SELECT id FROM vb_departure_debrief_debriefs WHERE id = ?', [$debriefId]);

        DB::connection('pgsql_app')->statement("SET app.tenant_type = 'rooftop'");
        DB::connection('pgsql_app')->statement("SET app.tenant_id = '{$tenantB}'");
        expect($read())->toBeEmpty('tenant B must not see tenant A rows');

        // And the same connection DOES see its own tenant's rows.
        DB::connection('pgsql_app')->statement("SET app.tenant_id = '{$tenantA}'");
        expect($read())->toHaveCount(1);
    } finally {
        if ($debriefId !== null) {
            DB::connection('pgsql_ddl')
                ->delete('DELETE FROM vb_departure_debrief_debriefs WHERE id = ?', [$debriefId]);
        }
        // Purging discards the PDO session, taking its GUCs with it — TenantGuc::clear()
        // no-ops here because the default connection is the owner role in testing.
        DB::purge('pgsql_app');
        DB::purge('pgsql_ddl');
    }
});

/**
 * Behavioural proof that the WRITE path is gated, not just the read path.
 *
 * MEASURED CAVEAT: this case does NOT by itself pin the *explicit* WITH CHECK
 * clause. Postgres reuses the USING expression as the check expression when a
 * FOR ALL policy omits WITH CHECK, so a USING-only policy (the shape shipped by
 * vb-warranty-recall / vb-oem-cert) refuses this INSERT too — verified by
 * stripping WITH CHECK and watching this case stay green. What pins the explicit
 * clause is MigrationsTest's `check_expr must not be null` assertion, which does
 * go red. Both are kept: this one proves the behaviour, that one proves the shape.
 */
it('refuses a cross-tenant INSERT via the policy WITH CHECK clause', function () {
    // Configured up front, not mid-try: the finally block below needs it even
    // when the toThrow() expectation is the thing that fails.
    config(['database.connections.pgsql_ddl' => config('database.connections.pgsql')]);
    DB::purge('pgsql_ddl');
    DB::purge('pgsql_app');

    $tenantA = PLUGIN_TEST_TENANT;
    $tenantB = VB_DD_TENANT_B;

    try {
        DB::connection('pgsql_app')->statement("SET app.tenant_type = 'rooftop'");
        DB::connection('pgsql_app')->statement("SET app.tenant_id = '{$tenantA}'");

        expect(fn () => DB::connection('pgsql_app')->insert(
            "INSERT INTO vb_departure_debrief_debriefs
               (tenant_type, tenant_id, employee_id, employee_name, owner_user_id, status)
             VALUES ('rooftop', ?, gen_random_uuid(), 'Smuggled', gen_random_uuid(), 'draft')",
            [$tenantB],
        ))->toThrow(\Illuminate\Database\QueryException::class);

        // Belt and braces: if the write gate ever regresses, the smuggled row would
        // be committed on this autocommitting connection. Prove none landed.
        expect(DB::connection('pgsql_ddl')
            ->select("SELECT id FROM vb_departure_debrief_debriefs WHERE employee_name = 'Smuggled'"))
            ->toBeEmpty('a cross-tenant INSERT must not land');
    } finally {
        DB::connection('pgsql_ddl')
            ->delete("DELETE FROM vb_departure_debrief_debriefs WHERE employee_name = 'Smuggled'");
        DB::purge('pgsql_app');
        DB::purge('pgsql_ddl');
    }
});
