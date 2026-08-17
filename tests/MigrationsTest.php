<?php

declare(strict_types=1);

/**
 * Schema + fail-closed FORCE-RLS proof for the three tenant tables.
 *
 * NOTE: there is deliberately NO beforeEach(pluginRunMigrations()) hook here.
 * scripts/test-in-app.sh already runs this plugin's migrations COMMITTED,
 * before Pest opens its transaction. Re-running applyRls() inside the test
 * transaction would take an ACCESS EXCLUSIVE lock on every plugin table and
 * hold it for the whole test, blocking anything reading them on the separate
 * app_user (pgsql_app) session — see tests/RlsIsolationTest.php.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$tables = [
    'vb_departure_debrief_debriefs',
    'vb_departure_debrief_responses',
    'vb_departure_debrief_reminders',
];

foreach ($tables as $table) {
    it("creates {$table} with fail-closed FORCE RLS", function () use ($table) {
        expect(Schema::hasTable($table))->toBeTrue();

        $row = DB::selectOne(
            'SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE relname = ?',
            [$table],
        );
        expect($row->relrowsecurity)->toBeTrue("{$table} must ENABLE ROW LEVEL SECURITY");
        expect($row->relforcerowsecurity)->toBeTrue("{$table} must FORCE ROW LEVEL SECURITY");

        $policy = DB::selectOne(
            'SELECT polname, pg_get_expr(polqual, polrelid) AS using_expr,
                    pg_get_expr(polwithcheck, polrelid) AS check_expr
             FROM pg_policy
             WHERE polrelid = (SELECT oid FROM pg_class WHERE relname = ?)',
            [$table],
        );
        expect($policy)->not->toBeNull("{$table} must carry a tenant_isolation policy");
        expect($policy->polname)->toBe("{$table}_tenant_isolation");
        expect($policy->using_expr)->toContain('app.tenant_id');
        expect($policy->using_expr)->toContain('app.bypass_rls');
        // These tables are written, so the policy must gate writes too.
        expect($policy->check_expr)->not->toBeNull("{$table} policy must carry WITH CHECK");
        expect($policy->check_expr)->toContain('app.tenant_id');
    });
}

it('gives debriefs the columns the domain depends on', function () {
    foreach ([
        'id', 'tenant_type', 'tenant_id', 'employee_id',
        'employee_name', 'employee_number', 'employee_title',
        'employee_department_id', 'employee_department_name',
        'tenure_years', 'last_day', 'departure_reason',
        'status', 'urgency', 'owner_user_id',
        'terminated_event_at', 'completed_at',
        'summary_markdown', 'summary_source',
        'created_at', 'updated_at',
        'deleted_at', 'deleted_by_id', 'delete_reason',
        'edited_at', 'edited_by_id', 'edit_count',
    ] as $col) {
        expect(Schema::hasColumn('vb_departure_debrief_debriefs', $col))
            ->toBeTrue("debriefs.{$col} missing");
    }
});

it('enforces one reminder per debrief per threshold', function () {
    $idx = DB::selectOne(
        "SELECT indexdef FROM pg_indexes
         WHERE tablename = 'vb_departure_debrief_reminders'
           AND indexdef LIKE '%UNIQUE%' AND indexdef LIKE '%threshold_days%'",
    );
    expect($idx)->not->toBeNull('reminders needs a unique (tenant, debrief, threshold) index');
});
