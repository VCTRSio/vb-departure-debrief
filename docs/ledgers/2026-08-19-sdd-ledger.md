> **ARCHIVED SDD LEDGER — vb-departure-debrief.**
>
> Preserved verbatim from `.superpowers/sdd/progress.md` on 2026-08-20. That directory is
> **gitignored**, so this record did not travel with any commit, clone or fresh checkout — it
> existed only on one workstation and would have been lost silently.
>
> Kept because it is the verification provenance for shipped software: the per-task reviewer
> verdicts, the defects found and fixed during the build, and the gate numbers behind each
> release. The README and CHANGELOG carry the behaviour contract; this is the working record
> behind it.
>
> History, not live guidance. Where this and the code disagree, the code is right.

---

# vb-departure-debrief — SDD progress ledger

Plan: docs/superpowers/plans/2026-08-17-departure-debrief.md
Spec: docs/superpowers/specs/2026-08-17-departure-debrief-design.md
Branch: feat/departure-debrief-v1 (main deliberately unborn)
Core pinned at: f7ad1f7

## Pre-flight decisions (owner, before Task 1)
- RLS applyRls()/down() duplication across the 3 migrations: PLAN GOVERNS, keep
  duplicated. Reason: migrations run individually via `artisan migrate --path`;
  a shared helper under database/ has no autoloader there. Matches vb-oem-cert
  and vb-warranty-recall. Reviewer findings on this = plan-mandated, not fixed.
- Task 9 `chaseEnabled` test shipped `->skip()`: KEEP SKIPPED if a real
  PluginSettings double proves unworkable; name the gap in docs/HANDOFF.md.
  Implementer must attempt the double first.

## Minor findings roll-up (for the final whole-branch review to triage)
- T1-Minor-3: build-zip.sh:63 strips database/migrations/.gitkeep, so the shipped
  ZIP and pluginZip()'s ZIP differ in content (not path prefixes). Self-resolves
  when Task 2 adds real migrations. Not a signing risk.
- T1-Minor-4: test-in-app.sh:55-58 applies the f7ad1f7 pin only at worktree
  CREATION; a pre-existing worktree silently keeps its old commit. Suggested:
  assert `git -C $WT rev-parse --short HEAD` equals the pin, fail loudly.
- T1-Minor-5: tools/sign.php:20 + verify.php:19 reference
  tests/Feature/SigningByteCompatTest.php; actual path is tests/SigningByteCompatTest.php.
  Inherited verbatim from template — editing forfeits the byte-compat diff audit.
- T11-Minor: AI-suggestion accept (DebriefInterview) assumes POST /responses
  returns {response}; if it succeeds without that key onAccepted is skipped and
  the accepted question vanishes until reload with no notice. Backend DOES return
  {response} (verified), so latent only.
- T10-Minor: WidgetsTest "lists recent completions newest first" seeds only ONE
  completion, so rows[0] ordering is vacuously satisfied -- orderByDesc is
  implemented but not exercised. Fix: seed two with different completed_at,
  assert newer is rows[0]. Inherited from brief template. Final-review fix wave.
- T9-Minor: ChaseOpenDebriefsJob (int)diffInDays(...,false) truncates toward
  zero; across a DST boundary the 24h-float between two local midnights can read
  13.96 for 14 calendar days -> (int)=13, firing a threshold one day early.
  Twice-a-year 1-day cosmetic drift, not a contract failure. round() or date-only
  diff if exactness matters. Final-review triage.
  (The other T9 minor -- whereNull('deleted_at') "redundant" -- is a NON-issue:
  Debrief uses MANUAL soft-delete via AdminManageable, not Laravel SoftDeletes,
  so there is no soft-delete global scope and the filter is necessary.)
- T8-Minor (affects emit(), shared with Task 9): the system-actor path builds
  TenantContext with SYSTEM_ACTOR (all-zeros UUID, NON-empty) as userId, but
  emit() picks actorType via userId()!=='' ? 'user':'system'. So machine-emitted
  feed rows (escalated, and Task 9's chase) are labeled actorType='user' with a
  zero-UUID actor. Cosmetic (zero-UUID is recognizable downstream). Consider
  emit() treating SYSTEM_ACTOR as system, or the ctx using '' sentinel. Final-
  review triage.
- T8-Minor: listener orderByDesc('created_at')->first() escalates only the most
  recent open debrief if an employee somehow has >1 open. Fine for the
  one-open-per-employee invariant; comment at most.
- T7-Minor: ExportController json_encode() can return false on malformed UTF-8;
  (string)false => empty 200 body (a silent empty file). Narrow (pg text is
  normally valid UTF-8). Fix: JSON_THROW_ON_ERROR or a false-check. Cheap; do in
  final-review fix wave.
- T6-Minor: addQuestion() reads max('sort_order') then writes max+1 with no unique
  constraint, so two simultaneous calls collide on sort_order (corrupts ordering,
  not data). Single-HR-user low-freq flow; brief-specified pattern. Note only.
- T5-Minor-4: DebriefController::index() accepts limit/offset but the envelope
  returns no total or hasMore, so a client can't tell a full page from the last.
  Likely a later task's concern; noting since the pagination inputs land here.
- T5-Minor(StaffLookup): StaffLookup::lookup() catches \Throwable -> null, so a
  genuine infra fault in the staff seam still reaches the client as a 422 saying
  the employee "is not resolvable as an active staff record" -- infra-fault-as-
  client-error, one layer down from the narrow exception. Milder (report()'d, no
  SQL leak). Out of Task 5's scope. Consider surfacing distinctly later.
- T4-Minor-3: DebriefSettings re-runs the full PluginSettings::cascade() on EVERY
  accessor (unmemoised; ~10-15 queries to read all five). Task 9's chase sweep
  iterates tenants in one process, so any cache MUST be keyed by
  activeTenantType()/activeTenantId(). Worth doing before/within Task 9.
- T4-Minor-4: FakeStaffDirectory accepts and IGNORES $tenantType/$tenantId. Never
  use the fake to prove cross-tenant behaviour — prove that through RLS.
- T4-Minor-5: the fake's mirrored SAFE_FIELDS is a manual copy; nothing fails if
  core adds a column. Docblock names the source file.
- T2-Minor-3: RlsIsolationTest toThrow(QueryException) accepts ANY query error;
  a revoked app_user INSERT grant would keep it green with the write gate gone.
  Tighten to assert SQLSTATE 42501 or a 'row-level security' message.
- T2-Minor-5: DebriefReminder has no SAFE_FIELDS while both siblings do.
  Harmless today (nothing projects reminders) but breaks convention uniformity.
- T2-Minor-6: migrations' down() issues NO FORCE ROW LEVEL SECURITY unguarded,
  so migrate:rollback errors if the table is absent. Plan-mandated ordering.
- T2-Minor-7: $t->timestamps() gives `timestamp without time zone` while every
  other datetime column on the same tables is timestampTz. Mixed tz semantics.
- T2-Minor-8: RlsIsolationTest silently depends on the pgsql role being
  superuser/BYPASSRLS; would fail confusingly rather than skip if downgraded.
- T2-Minor-9: committed pgsql_ddl rows cleaned only in finally; a killed process
  leaves cross-tenant residue in the shared test DB. Consider a DELETE at entry.
- T1-Minor-6: tools/plugin-lint.php shipped but NOT wired into ci.yml (only php -l
  runs). Becomes a real gap the moment Task 2 lands migrations. Add
  `php tools/plugin-lint.php` to the php-lint job then.

## OWNER DECISION NEEDED AT TASK 12 (does not block Tasks 4-11)
Trust tier: SignedInstallBootTest proves boot only at `signed_first_party`, and
only because the test harness feeds the pubkey via `plugins.registry_pubkey`,
which Keyring flattens to synthetic keyId `registry-pubkey`. Our real
`angusfox-ed25519-2026` NEVER reaches the host in tests. Verified in core:
Keyring.php load() step 2; FirstPartyKeys.php:72; TrustPolicy.php:51;
config/plugins.php:73-76 defaults the allowlist to `vctrs-ed25519-2026` ONLY.
=> A real marketplace install under angusfox-ed25519-2026 would be
   `signed_third_party`, which does NOT short-circuit consent and requires a
   per-tenant `allow_server_code` grant. THAT PATH IS UNPROVEN.
Options for owner: (a) ship under a first-party-allowlisted key id, (b) add a
third-party-tier boot test + document the consent grant as an install step,
(c) accept and document the gap. Raise before release.

## Task status
Task 11: complete (commits 3ad3311..17577ea, review Needs-fixes -> fixed, diff-verified)
  - entry.tsx + ai.ts transcribed exact; 3 contract-bound views (List/Interview/
    Summary) written to contract. Bundle: React from host.React, axios+client kit
    inlined, zero forbidden externals. host.ui primitives with plain-DOM fallback.
  - Save-on-blur fails VISIBLY (keeps text, shows retry) -- no silent data loss.
    AI failures inline role=alert, never block a save; AI hidden when disabled.
  - IMPORTANT (my brief's bug): ai.ts posted '/api/v1/ai/proxy' on an apiClient
    whose baseURL is already '/api/v1' => /api/v1/api/v1/ai/proxy 404 => AI 100%
    non-functional (degraded so cleanly the vitest mock never caught it). Fixed
    to relative '/ai/proxy'; added a toHaveBeenCalledWith path-pin test. Plan
    ai.ts snippet patched. Response-shape reads verified correct vs controllers.
  - OPEN (owner decision, see below): AI settings read from admin-gated settings
    endpoint, so department_manager (manage, not admin) gets AI hidden.

Task 10: complete (commits 4f566ab..3ad3311, review Approved, no fix round)
  - Re-added widgets[] to manifest.json AND plugin.spec.json + the 3 resolvers,
    together (owner removed them in Task 1). WidgetsTest key-parity case compares
    manifest keys vs resolver keys from two independent origins -> real drift guard.
  - Resolvers resolve tenant at call time; recentCompletions renders from the
    SNAPSHOT (no StaffLookup); overdue uses strict last_day < today.
  - HttpEndpointsTest: full 10-route matrix, each with without-ability 403 AND
    with-ability admit, PLUS read-only-holder-refused-export cross-check. Deny is
    a real -<ability> membership override, so removing a route can: would fail it.
  - Caught brief's nonexistent PluginManager::widgetsFor(); real accessor is
    widgets() (merges all enabled plugins' resolvers). Plan patched (3ad3311).

Task 9: complete (commits 20672fa..4f566ab, review Approved, no fix round)
  - ChaseOpenDebriefsJob extends PluginScheduledJob (abstract, NOT interface);
    run() (not handle()); service via app(); no double-wrapped runAsTenant;
    provider+manifest job key match (vb-departure-debrief/chase-open-debriefs).
  - Delegates idempotency to Task 8's escalate() (per-threshold), no
    reimplementation; per-debrief try/catch; signed days so overdue still fires.
  - CLOSED THE SKIPPED TEST: found a working PluginSettings container double
    (anon subclass overriding resolve()) -> chaseEnabled=false now genuinely
    PASSES, 0 skipped. Reviewer confirmed non-vacuous (reuses the due-tomorrow
    fixture that would fire 3/3 if the double failed to intercept). Plan patched.

Task 8: complete (commits 07236b3..20672fa, review Approved, no fix round)
  - StaffHubEventListener + DebriefService::escalate() + provider Event::listen.
  - Listener ESCALATES an open debrief, NEVER creates one (no-op on no match);
    whole handle() wrapped try/catch+report so a failure can't break staff-hub.
  - Implementer found the brief's bare-INSERT idempotency is BROKEN in Postgres:
    a 23505 aborts the whole tx (next stmt 25P02). Wrapped the ledger INSERT in
    DB::transaction -> SAVEPOINT isolates the violation; insert-first guarantee
    intact. Reviewer confirmed the redelivery test proves exactly-once on BOTH
    the ledger row AND the TaskRequested (and passing at all proves the savepoint
    works, else the final count() read would 25P02). Plan patched (20672fa).
  - escalate() takes $threshold (not hard-coded -1); Task 9's sweep reuses it.

Task 7: complete (commit 2d26c78..07236b3, review Approved, no fix round)
  - DebriefExporter (pure renderer: no seam, no HTTP), ExportController, route.
  - Renders from the identity SNAPSHOT (employee terminated by export time).
  - export.rooftop is its OWN ability: test proves department_manager (read+manage,
    NO export) gets 403 on export but 200 on the debrief; export holder gets the file.
  - Unanswered questions marked _Not answered_; table cells escape |/newline;
    nosniff + attachment + no-store; not gated on completed.

Task 6: complete (commits 14f08c2..2d26c78, review Approved, no fix round)
  - answer/addQuestion/complete + ResponseController + /question-bank.
  - Reused the existing DebriefNotOpenException (Task 5) instead of the brief's
    stale "Add" instruction; added Debrief::SUMMARY_SOURCE_* constants.
  - Caught + fixed a brief bug: ResponseController caught DebriefNotOpenException
    without importing it + imported unused RuntimeException. Plan patched (2d26c78).
  - addQuestion uses max('sort_order')+1 (robust to deletions), question_key=null.

Task 5: complete (commits 7b7674b..14f08c2, review Approved after 1 fix round)
  - Central design constraint IMPLEMENTED + pinned: open() rejects an
    unresolvable employee; identity snapshot is a single seam read at open time
    (test rebinds a terminated fake and still reads the name); tenure/last_day
    come only from validated HR input (seam physically can't supply them).
  - Implementer found + fixed 2 plan bugs -> propagated to plan:
    * pluginBindTenant(pluginTestUser()) is a TypeError (User vs string);
      24 call sites fixed to ->id.
    * catch(RuntimeException) also catches QueryException (=> 422 w/ raw SQL);
      added narrow EmployeeNotResolvableException; Task 6 gains
      DebriefNotOpenException in same namespace.
  - Reviewer found 3 Importants (all fixed + re-reviewed):
    * cancelled written with no from-state guard -> DebriefService::cancel()
      guards isOpen(), emits departure_debrief.cancelled.
    * edit bypassed applyAdminEdit() -> audit trail (edited_at/by/count) now
      stamped.
    * entity link committed AFTER the tx, uncaught -> moved INSIDE tx (retry
      no longer double-opens).
  - FIX AGENT DIED mid-work (transient API 500) post-implementation, pre-commit;
    controller ran the gate (31 passed/323 assertions, lint clean, firewall
    empty) and committed the recovered work as 14f08c2. Re-review Approved.

Task 4: complete (commits eb76ed6..7b7674b, review Approved)
  - Implementer MEASURED that the Tests\Support namespace does not autoload;
    plan patched so all 6 downstream test snippets require the fake explicitly.
  - Implementer made the fake FAITHFUL: it now projects through a mirrored
    SAFE_FIELDS instead of just unsetting emails. Matters because this plugin's
    whole design rests on hire_date/termination_date being ABSENT from
    SAFE_FIELDS; a leaky fake could have let Task 5 derive tenure from the seam
    and go green on a design violation. Proven unreachable by probe.
  - 32 question keys frozen by an ordered toBe() assertion (keys are STABLE
    because question_text is copied onto response rows at seed time).

Task 3: complete (commits 0b726de..eb76ed6, review Approved after 1 fix round)
  - Implementer caught a FALSE-GREEN: the brief's stub 404 message ('Not found')
    was byte-identical to the host's generic API-404, so the show-route assertion
    passed BEFORE the route existed. Changed to 'Debrief not found.' + a second
    discriminator (Route::currentRouteName()).
  - Reviewer Important: gate test was green only via an uncommitted .env value.
    Fixed by pinning config('plugins.first_party_key_ids') in-test; proven
    host-independent by counterfactual (pin removed -> signed_third_party, as
    predicted; ambient env overridden -> still passes).
  - TRAP for Task 10: Route::has() returns FALSE for plugin routes (name lookup
    refreshed once at app boot, before plugins register). Use
    Route::currentRouteName() or hit the route.
  - T3-Minor: require_once placement now differs between SignedInstallBootTest
    (after declare, per constraint) and RlsIsolationTest/SigningByteCompatTest
    (after use block). Cosmetic; one-line sweep in Task 12.
  - T3-Minor: plugin-lint not re-run on the fix commit (test-comments only).

Task 2: complete (commits b4566c0..HEAD, review Approved)
  - Implementer found 4 real defects in the PLAN's test code; reviewer verified
    all 4 upheld + a 5th correction. Plan patched twice (58cd713 + follow-up):
    * beforeEach(pluginRunMigrations()) hard-hangs on ACCESS EXCLUSIVE -> removed
      from all 8 plan occurrences.
    * $tenantB == PLUGIN_TEST_TENANT ('1111...1111') made BOTH cross-tenant cases
      same-tenant. Now '2222...2222'.
    * Seed on transaction-wrapped owner conn invisible to app_user -> pgsql_ddl.
    * require_once bootstrap.php was missing from every plan test snippet.
    * WITH CHECK is NOT proven by the cross-tenant INSERT (Postgres reuses USING
      as the check expr when FOR ALL omits it); MigrationsTest's polwithcheck
      assertion is what pins it.
  - Task 6 pre-patched with Debrief::SUMMARY_SOURCE_* to avoid an 'ai' vs
    'ai_assisted' mix-up with DebriefResponse::SOURCE_AI.

Task 1: complete (commits c158728..c272ca5, review Approved)
  - Owner adjudicated 2 plan-mandated Importants:
    * widgets[] declared with no resolvers -> REMOVED from manifest.json +
      plugin.spec.json (c272ca5). Plan Task 10 amended to re-add both halves
      together; WidgetsTest key-parity case is the guard.
    * install/boot untested in T1 -> rely on Task 3, which is exactly that proof.
  - Deviations accepted: worktree pinned to f7ad1f7 (matches spec 10);
    harness reads angusfox.*.b64 (matches keyId angusfox-ed25519-2026).

## ===== RESUME STATE (written 2026-08-18, pre-compact) =====
Branch: feat/departure-debrief-v1  |  HEAD: 4307f11  |  main deliberately unborn
Core firewall: EMPTY (verified)    |  Working tree: clean
Tasks 1-11: COMPLETE + reviewed, all gate-green (see per-task entries above).
Suite last green at Task 11: Pest 69 passed/451 assertions, vitest 10/10,
  build emits dist/entry.js, plugin-lint clean.

## NEXT UP (in order):
1. Task 11b (owner-approved NEW SLICE): read-gated GET /config endpoint.
   WHY: UI currently reads AI settings from the admin-gated
   /dashboard/plugins/{slug}/settings, so a department_manager (holds
   debriefs.manage.rooftop but NOT admin.manage.rooftop) gets 403 and the AI
   affordances are hidden for them. Owner chose (2026-08-18) to add this now as
   its OWN reviewed slice.
   SCOPE: add route GET /api/v1/vb-departure-debrief/config gated on
   'can:vb-departure-debrief.debriefs.read.rooftop', returning
   {aiEnabled, aiProvider} from DebriefSettings (already exists, Task 4). New
   controller (or closure) + a test proving a read-holder gets 200 with the two
   keys AND that it's gated (a no-ability user 403s). Then rewire ui/aiSettings.ts
   to fetch this endpoint (base '/api/v1/vb-departure-debrief', path '/config')
   INSTEAD of the admin settings endpoint. Rebuild bundle; vitest; full gate.
   Was mid-inspection of ui/aiSettings.ts when disk filled; had NOT started impl.
   Reference: DebriefSettings::aiEnabled()/aiProvider() in src/Support/DebriefSettings.php.
   Follow the read-gated route pattern already in src/routes.php.
2. Task 12: full release gate (Pest+vitest+build+plugin-lint), README (full),
   CHANGELOG, docs/HANDOFF.md, then FINAL WHOLE-BRANCH REVIEW (opus, most
   capable), then HALT at ready-to-release. NO merge/tag/push/publish.

## MINOR ROLL-UP for the final whole-branch review to triage (all recorded above):
  T1-Minor-4/5/6, T2-Minor-3/5/6/7/8/9, T4-Minor-3/4/5, T5-Minor-4 + StaffLookup,
  T6-Minor(sort_order race), T7-Minor(json_encode false->empty file),
  T8-Minor(actorType='user' for SYSTEM_ACTOR machine emits; affects emit()),
  T9-Minor(DST diffInDays truncation), T10-Minor(newest-first test vacuous),
  T11-Minor(accept-question response-shape assumption).
  Also T3 note: OWNER DECISION NEEDED AT RELEASE re: trust tier (signed_first_party
  only proven via registry-pubkey harness path; real angus-key install =
  signed_third_party + consent grant, UNPROVEN). See the T3 block above.

## HANDOFF EXACT RELEASE STEPS (owner-run, for Task 12 handoff): see plan Task 12 Step 4.
## MODELS: opus implementer + opus reviewer (user override of the brief's fable/4.8). Never Sonnet.
## KEY GOTCHAS (measured, in plan global constraints): no pluginRunMigrations() in tests
  (ACCESS EXCLUSIVE hard-hang); require_once bootstrap.php + Support/FakeStaffDirectory.php
  in test files; pluginBindTenant(pluginTestUser()->id); PLUGIN_TEST_TENANT='1111..1111'
  (don't reuse as tenantB); escalate() self-wraps a SAVEPOINT; PluginScheduledJob is
  abstract (extends, run(), no ctor inject); Route::has() false for plugin routes;
  PluginManager::widgets() not widgetsFor(); ai.ts posts relative '/ai/proxy'.

## ===== Task 11b + harness fix (2026-08-19) =====
Task 11b: complete (commits 4307f11..aa32af1, review Approved — spec ✅, quality Approved)
  - read-gated GET /api/v1/vb-departure-debrief/config → {aiEnabled, aiProvider}
    from DebriefSettings, gated 'debriefs.read.rooftop'. UI (ui/aiSettings.ts)
    repointed off the admin /dashboard/plugins/.../settings endpoint (which 403'd
    for department_manager) onto /config. New PHP gate test in HttpEndpointsTest +
    new vitest ui/__tests__/aiSettings.test.ts.
  - Full gate GREEN on current tree: Pest 70 passed/457 assertions, vitest 13
    passed (2 files), build dist/entry.js 60 modules, core firewall EMPTY.
  - T11b-Minor-1: ui/__tests__/aiSettings.test.ts mock `createApiClient: () => ({get})`
    ignores the base-URL arg — pins the .get('/config') PATH but not the base, so a
    regression that changed the base while keeping get('/config') would still pass
    (base-prefix half rests on entry.test.tsx/runtime). Cheap to strengthen.
  - T11b-Minor-2: ui/aiSettings.ts:45 returns `!!aiEnabled` on an already-boolean —
    redundant double-bang (carried from brief). Cosmetic.

Harness fix (NOT part of 11b): commit 124ac39
  - scripts/test-in-app.sh pest run now `docker compose run --rm -T --no-deps`.
    WHY: without --no-deps, `compose run` recreates the shared postgres every run;
    concurrent plugin harnesses (or a disk-cleanup event) race that into a dangling
    network endpoint -> postgres stranded Created -> whole vctrbase-php stack down.
    Recovery needs `docker network disconnect -f ... postgres-1` (down/up alone does
    NOT clear it); those docker cmds are auto-mode-classifier-blocked, so owner must
    run them. Memory: shared-harness-postgres-recreate-trap. Relayed to the
    Compliance Export session for its harness too.

## ===== FINAL WHOLE-BRANCH REVIEW (2026-08-19, opus) =====
Verdict: READY-TO-RELEASE. No Critical, no Important. Firewall clean; RLS fail-closed
on all 3 tables (USING+WITH CHECK); PII gate server-side; no runtime code branches on
trust tier. Reviewer independently verified vs core: scheduler perTenant contract (read
from scheduledTasks(), not manifest) + the /api/v1/ai/proxy contract & all failure modes.
Package: .superpowers/sdd/final-review-code.diff (58 files, 6760 insertions).

3 NEW Minor findings (all DEFER):
  - FR-Minor-1 StaffHubEventListener.php:70-72 re-stamps terminated_event_at to fresh
    now() on redelivery before idempotent escalate(); no dup task/feed (ledger dedups),
    timestamp drifts. Fix: stamp only when null.
  - FR-Minor-2 ResponseController.php:43 store() validates category vs full category list,
    so a crafted POST can add an ad-hoc Candid Feedback question when includeCandidFeedback
    =false. Unreachable via UI. Fix: validate vs debrief's seeded categories.
  - FR-Minor-3 DebriefService.php:152 answer() has no open-state guard; response on a
    completed/cancelled debrief can be rewritten. Can't revert status; manage-role only.
    Product call.
  + Product note: duplicate debriefs per employee possible by design (no uniqueness guard);
    listener escalates most recent only. Owner to confirm intended.

Roll-up triage: ALL DEFER for 0.1.0 (T6/T7/T8/T9/T10/T11/T11b-1/T11b-2). Sharpest: T8
(system feed rows mislabeled actorType='user'); T7 (json_encode false path unreachable).

GUARDRAIL-#2 DEVIATION (owner call): migrations omit explicit ALTER TABLE OWNER TO postgres
(matches shipped vb-gratitude). Reviewer: NO isolation gap — FORCE binds app_user (non-
owner/non-superuser) unconditionally; RlsIsolationTest proves it. NOT a safe blind fix
(can fail at install if migration role can't reassign ownership). Documented in HANDOFF §3.

STATE: Task 12 COMPLETE. Branch feat/departure-debrief-v1 reviewed, gate-green, firewall
empty, HALTED at ready-to-release. No merge/push/tag/publish. Awaiting owner sign-off.
