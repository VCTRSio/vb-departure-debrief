<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One row per interview question asked on a debrief.
 *
 * question_text is stored PER ROW rather than looked up from the question bank
 * at read time, so a later revision of the bank cannot silently rewrite the
 * meaning of interviews already conducted. question_key stays nullable because
 * ad-hoc and AI-suggested follow-ups have no bank entry.
 *
 * The applyRls()/down() block below is intentionally duplicated verbatim from
 * the debriefs migration (differing only in self::T). It is NOT factored into a
 * shared helper: scripts/test-in-app.sh runs these files individually via
 * `artisan migrate --path`, where a class under database/ has no autoloader.
 * Every shipped VCTRbase plugin carries the same duplication.
 */
return new class extends Migration
{
    private const T = 'vb_departure_debrief_responses';

    public function up(): void
    {
        if (! Schema::hasTable(self::T)) {
            Schema::create(self::T, function (Blueprint $t) {
                $t->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $t->string('tenant_type');
                $t->uuid('tenant_id');
                $t->uuid('debrief_id');
                $t->text('category');
                $t->text('question_key')->nullable();
                $t->text('question_text');
                $t->text('question_source')->default('bank');
                $t->text('answer_text')->nullable();
                $t->integer('sort_order')->default(0);
                $t->timestampTz('answered_at')->nullable();
                $t->uuid('answered_by_user_id')->nullable();
                $t->timestamps();

                $t->index(['tenant_type', 'tenant_id'], 'vb_dd_responses_tenant_idx');
                $t->index(['tenant_type', 'tenant_id', 'debrief_id', 'sort_order'], 'vb_dd_responses_debrief_idx');
            });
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
