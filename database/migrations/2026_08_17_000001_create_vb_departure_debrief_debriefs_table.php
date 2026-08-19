<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The debrief record. Opened while the employee is still ACTIVE, because
 * StaffDirectory::lookup() filters is_active/status and so cannot resolve a
 * terminated employee at all. The employee_* columns are an identity SNAPSHOT
 * taken at open time — without them a completed debrief degrades to an orphan
 * UUID the moment termination fires. No FK on employee_id: cross-domain.
 *
 * Fail-closed tenant RLS is applied unconditionally (outside the hasTable
 * guard) so FORCE RLS is reasserted on every substrate. The policy carries
 * WITH CHECK as well as USING because this table is written, matching core's
 * entity_references template.
 */
return new class extends Migration
{
    private const T = 'vb_departure_debrief_debriefs';

    public function up(): void
    {
        if (! Schema::hasTable(self::T)) {
            Schema::create(self::T, function (Blueprint $t) {
                $t->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $t->string('tenant_type');
                $t->uuid('tenant_id');

                $t->uuid('employee_id');
                $t->text('employee_name');
                $t->text('employee_number')->nullable();
                $t->text('employee_title')->nullable();
                $t->uuid('employee_department_id')->nullable();
                $t->text('employee_department_name')->nullable();

                $t->decimal('tenure_years', 4, 1)->nullable();
                $t->date('last_day')->nullable();
                $t->text('departure_reason')->nullable();

                $t->text('status')->default('draft');
                $t->text('urgency')->default('normal');
                $t->uuid('owner_user_id');

                $t->timestampTz('terminated_event_at')->nullable();
                $t->timestampTz('completed_at')->nullable();

                $t->text('summary_markdown')->nullable();
                $t->text('summary_source')->nullable();

                $t->timestamps();

                $t->timestampTz('deleted_at')->nullable();
                $t->uuid('deleted_by_id')->nullable();
                $t->text('delete_reason')->nullable();
                $t->timestampTz('edited_at')->nullable();
                $t->uuid('edited_by_id')->nullable();
                $t->integer('edit_count')->default(0);

                $t->index(['tenant_type', 'tenant_id'], 'vb_dd_debriefs_tenant_idx');
                $t->index(['tenant_type', 'tenant_id', 'status'], 'vb_dd_debriefs_status_idx');
                $t->index(['tenant_type', 'tenant_id', 'employee_id'], 'vb_dd_debriefs_employee_idx');
            });

            DB::statement('CREATE INDEX idx_vb_dd_debriefs_active ON public.vb_departure_debrief_debriefs USING btree (tenant_type, tenant_id) WHERE (deleted_at IS NULL)');
        }

        $this->applyRls();
    }

    private function applyRls(): void
    {
        $t = self::T;
        $predicate = <<<'SQL'
            current_setting('app.bypass_rls', true) = '1'
            OR ( (tenant_type)::text = current_setting('app.tenant_type', true)
                 AND (tenant_id)::text = NULLIF(current_setting('app.tenant_id', true), '') )
        SQL;

        DB::unprepared("ALTER TABLE public.{$t} ENABLE ROW LEVEL SECURITY;");
        DB::unprepared("DROP POLICY IF EXISTS {$t}_tenant_isolation ON public.{$t};");
        DB::unprepared("CREATE POLICY {$t}_tenant_isolation ON public.{$t} USING ({$predicate}) WITH CHECK ({$predicate});");
        DB::unprepared("ALTER TABLE public.{$t} FORCE ROW LEVEL SECURITY;");

        // Reassert `OWNER TO postgres`. Core's baseline schema gives every tenant
        // table this line so the runtime role (app_user) can never drop the policy
        // or clear the FORCE flag on a table it owns. On the standard substrate
        // migrations already run as `postgres`, so this is a no-op reassertion.
        //
        // Guarded, because Postgres requires the current role to be a MEMBER of the
        // target role to reassign ownership; mere existence is not enough. On a
        // managed host (RDS, Cloud SQL) `postgres` usually EXISTS but the master
        // user is not a member, so a bare ALTER raises `must be able to SET ROLE
        // "postgres"` (42501) and would abort the whole install. RLS is applied
        // FIRST above, so degrading to "isolated but not postgres-owned" is
        // strictly better than aborting.
        DB::unprepared(<<<SQL
            DO \$\$ BEGIN
              IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'postgres') THEN
                IF pg_has_role(current_user, 'postgres', 'MEMBER') THEN
                  EXECUTE 'ALTER TABLE public.{$t} OWNER TO postgres';
                END IF;
              END IF;
            EXCEPTION WHEN insufficient_privilege OR undefined_object THEN
              NULL;
            END \$\$;
        SQL);
        DB::unprepared(<<<SQL
            DO \$\$ BEGIN
              IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'app_user') THEN
                EXECUTE 'GRANT SELECT, INSERT, UPDATE, DELETE ON public.{$t} TO app_user';
                EXECUTE 'GRANT USAGE, SELECT, UPDATE ON ALL SEQUENCES IN SCHEMA public TO app_user';
              END IF;
            END \$\$;
        SQL);
    }

    public function down(): void
    {
        $t = self::T;
        DB::unprepared("ALTER TABLE public.{$t} NO FORCE ROW LEVEL SECURITY;");
        DB::unprepared("DROP POLICY IF EXISTS {$t}_tenant_isolation ON public.{$t};");
        Schema::dropIfExists(self::T);
    }
};
