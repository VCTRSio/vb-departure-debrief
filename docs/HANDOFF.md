# Departure Debrief — Release Handoff

**Status: ready-to-release, UNRELEASED.** Reviewed, full gate green, core firewall clean.
Nothing has been merged, pushed, tagged, published, or submitted to the marketplace. The
steps at the bottom are the owner's to run.

Branch `feat/departure-debrief-v1`, built against core **`f7ad1f7`** (= `v1.0.0-rc.4`).

---

## What was built

A structured, AI-assisted exit interview that captures a departing employee's tribal
knowledge before they leave. HR opens a debrief while the employee is still active, works
a baseline question bank (optionally AI-assisted), and completes it with a handover
summary; a `staff.employee.terminated` event escalates an unfinished debrief. See
`README.md` for architecture and `CHANGELOG.md` for the shipped surface.

**Surface:** 3 fail-closed FORCE-RLS tenant tables; session-authed client-fetch API under
`api/v1/vb-departure-debrief` (every route `can:`-gated; PII behind a server-side
`staff.pii.view.rooftop` check); `DebriefService` as the sole state-transition writer;
terminated-event escalation listener; daily per-tenant chase sweep with a race-safe
reminder ledger; markdown+JSON export behind its own `debriefs.export` ability; read-gated
`GET /config` for the AI flags; 3 dashboard widgets; a client-fetch ESM UI bundle
(`dist/entry.js`) that takes React from the host at mount.

### Per-task commit list (`git log --oneline`)

```
124ac39 fix(harness): --no-deps so pest never recreates the shared postgres
aa32af1 feat: point fetchAiSettings at the read-gated /config route
a09b01c feat: read-gated GET /config exposing AI flags
4307f11 docs(plan): ai.ts uses relative '/ai/proxy' on the /api/v1 base
17577ea fix(ui): correct double-prefixed AI proxy URL so AI assistance works
ec68f69 feat: list, interview, and summary views with optional AI assistance
3ad3311 docs(plan): SignedInstallBootTest uses PluginManager::widgets()
7f3f180 feat: dashboard widgets and full HTTP permission-gate coverage
4f566ab docs(plan): Task 9 closed the skipped chaseEnabled test
eb5ddc8 feat: daily per-tenant chase sweep with race-safe reminder ledger
20672fa docs(plan): escalate() wraps its ledger INSERT in a SAVEPOINT
9047a51 feat: escalate an open debrief when staff-hub reports termination
07236b3 feat: server-rendered markdown and json debrief export
2d26c78 docs(plan): fix ResponseController import set Task 6 found
245fd41 feat: answer responses, ad-hoc questions, and debrief completion
14f08c2 fix(debrief): route state transitions through the service, restore audit trail
bb07eb4 docs(plan): fix a TypeError and an over-broad catch Task 5 found
2fa3bc0 feat: open a debrief with identity snapshot, seeded questions, and entity link
7b7674b fix(tests): project the StaffDirectory fake through SAFE_FIELDS and freeze the question keys
55d679f docs(plan): FakeStaffDirectory needs an explicit require
1457395 feat: question bank, relation vocab, settings reader, and guarded staff seam
eb76ed6 test(signed-install): pin first-party allowlist so the gate test is reproducible
108b8d9 test: prove signed install, boot, and session-authed routing
0b726de docs(plan): propagate the two findings the first patch missed
58cd713 docs(plan): fix four test-harness defects Task 2 measured
05e1966 feat: debriefs, responses, and reminders tables with fail-closed FORCE RLS
b4566c0 docs(plan): Task 10 re-adds the widgets manifest block
c272ca5 fix(manifest): remove premature widgets declaration
908e36f feat: repo scaffold, signing tooling, and Pest/vitest harness
c158728 docs: Departure Debrief implementation plan
f0c1a7e docs: Departure Debrief design spec
```

(The `docs(plan)` commits are in-flight plan patches that captured defects each task
measured — kept for provenance.)

---

## Core firewall proof

Zero edits to `vctrbase-php` across the entire build. Verified after every task and again
at handoff:

```
$ git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
(empty)
```

Built against core commit **`f7ad1f7`** (the pin in `scripts/test-in-app.sh`'s throwaway
worktree). The plugin consumes only shipped, deployed seams; it adds no core seam.

---

## Gate results (2026-08-19, current tree)

All four legs green.

- **Pest** (`bash scripts/test-in-app.sh`, in-container against core `f7ad1f7`):
  `Tests: 70 passed (457 assertions)`, duration ~16.6s. 13 suites, incl.
  `SignedInstallBootTest` and `SigningByteCompatTest`. No skipped tests.
- **vitest** (`npm run test`): `Test Files 2 passed (2)`, `Tests 13 passed (13)`.
- **build** (`npm run build`): `dist/entry.js 96.17 kB │ gzip: 29.28 kB`, 60 modules.
- **plugin-lint** (`php tools/plugin-lint.php`): `clean — no violations.` (verifies every
  migration carrying `tenant_id` also has `ENABLE`/`FORCE ROW LEVEL SECURITY`,
  `CREATE POLICY`, `tenant_isolation`, `app.tenant_id`).

**Packaged artifact** (`bash scripts/build-zip.sh 0.1.0`): archive root contains only
`manifest.json`, `src/`, `database/`, `dist/` — matching the `pluginZip()` filter, so the
local digest tracks the signed one. (The sha printed locally is informational; publish
CI's, see below.)

### Reviews

Per-task review after every task (spec + quality), plus a **final whole-branch review**
(opus) over the 58-file code surface. Final verdict: **ready-to-release** — **no Critical
or Important defects**. Firewall clean, RLS fail-closed on all three tables (USING + WITH
CHECK), PII gate server-side, no runtime code branches on trust tier. The reviewer
verified the two seams no per-task review saw end-to-end: the scheduler `perTenant`
contract (read from `scheduledTasks()`, not the manifest) and the first-ever
`/api/v1/ai/proxy` call (contract + all failure modes). Three new Minor findings, all
triaged **defer** (see Owner Decision 4).

---

## OWNER DECISIONS NEEDED AT RELEASE

### 1. Trust tier (from the signed-install proof, Task 3)

`SignedInstallBootTest` proves signed install + boot + session-authed routing only at the
**`signed_first_party`** tier, by pinning `plugins.first_party_key_ids = ['registry-pubkey']`
so the test artifact is admitted as first-party. A **real** marketplace install signed with
`vctrs-ed25519-2026` is **`signed_third_party`** and requires a consent grant on
install — a path this suite does **not** exercise. Confirm the third-party install +
consent flow in a staging install before/at release; it is unproven here.

### 2. Minor findings roll-up (for the final whole-branch review to triage)

None were Critical or Important; all were logged, none block. Recorded across the SDD
ledger (`.superpowers/sdd/progress.md`):

- T1-Minor-4/5/6; T2-Minor-3/5/6/7/8/9; T4-Minor-3/4/5; T5-Minor-4 + StaffLookup note;
  T6-Minor (sort_order race); T7-Minor (`json_encode` false → empty file);
  T8-Minor (`actorType='user'` for SYSTEM_ACTOR machine emits, affects `emit()`);
  T9-Minor (DST `diffInDays` truncation); T10-Minor (newest-first test vacuous);
  T11-Minor (accept-question response-shape assumption);
  T11b-Minor-1 (vitest mock ignores base-URL arg → pins `/config` path but not base);
  T11b-Minor-2 (`ui/aiSettings.ts` redundant `!!` on a boolean).

  Final-review triage: **all defer for 0.1.0**, none more severe than Minor. Reasoning
  captured in the SDD ledger — the sharpest are T8 (system feed rows mislabeled
  `actorType='user'`; one-line fix, low value) and T7 (`json_encode` false → empty file;
  unreachable because Postgres `text` is valid UTF-8).

### 3. RLS `OWNER TO postgres` — guardrail-#2 deviation ✅ RESOLVED 2026-08-19

> **Closed by the amendment at the foot of this document.** The guarded `OWNER TO postgres`
> block is now present in all three migrations, so this is no longer an open owner decision.
> The analysis below is kept because its reasoning — why a *bare* `ALTER` is not a safe
> blind fix — is exactly why the guarded form was chosen.

The three migrations carry the full fail-closed recipe (`ENABLE` + `FORCE`, a
`tenant_isolation` policy with USING **and** WITH CHECK, `bypass_rls` escape,
`app.tenant_type`/`app.tenant_id` match, `NULLIF(…, '')` deny-all on an unset GUC) — but
**omit the explicit `ALTER TABLE … OWNER TO postgres`** that guardrail #2 names. This
matches the shipped sibling `vb-gratitude`. The final reviewer assessed **no isolation
gap**: `FORCE` applies RLS even to the table owner, and the runtime `app_user` role is
neither owner nor superuser, so the policy binds it unconditionally — `RlsIsolationTest`
proves cross-tenant isolation on the `app_user` connection. Adding `OWNER TO postgres` is
**not** a safe blind fix: it can fail at install if the migration role can't reassign
ownership (the likely reason the proven sibling omits it). **Owner call:** accept the
deviation (matches precedent, isolation proven) or require `OWNER TO postgres` as
defense-in-depth and validate it against the real install role first.

### 4. Product decisions surfaced by the final review (all Minor, all defer)

- **`StaffHubEventListener` re-stamps `terminated_event_at`** to a fresh `now()` on a
  redelivered terminated event before the idempotent `escalate()` runs. No duplicate task/
  feed fires (ledger dedups), but the timestamp drifts. Fix: stamp only when null.
- **`ResponseController::store()` validates `category` against the full category list**, so
  a crafted POST can add an ad-hoc question under `Candid Feedback` even when
  `includeCandidFeedback=false`. Unreachable via the UI (offers only seeded categories).
  Fix: validate against the debrief's own seeded categories.
- **`DebriefService::answer()` has no open-state guard** — a response on an already-
  completed/cancelled debrief can be rewritten. Can't revert status; only manage-role users
  reach it. Product call, not a bug.
- **Duplicate debriefs per employee are possible by design** (no uniqueness guard on an
  open `employee_id`); the terminated listener escalates only the most recent. Confirm this
  is intended.

---

## Deferred items

- **Vault archival of a finished debrief.** `VaultService::addDocument` has zero external
  consumers and requires the caller to supply an `ObjectStore` storage key (bytes + a
  `keyResolver`). Design decision was to ship a plain download export now and defer the
  vault path.
- **A `StaffDirectory` extension** (e.g. `includeSeparated`) would let a debrief resolve a
  terminated employee through the seam — but that is a vctrbase-php owner-gated round and a
  host deploy. Deliberately avoided; the identity-snapshot approach needs no core change.
- **Promote `DebriefRelation::DEBRIEFS`** (the plugin-local relation vocab) into core
  `EntityRelation` if a second plugin needs the same relation type.

## First-consumer note

This plugin is the **first caller of `POST /api/v1/ai/proxy`** anywhere in the tree
(client-side, from the UI bundle). If the proxy's contract or failure modes change, this is
the canary.

---

## Exact release steps (owner-run, unexecuted)

```bash
# 1. Create the public repo and push the branch (owner action)
gh repo create VCTRSio/vb-departure-debrief --public
git remote add origin git@github.com:VCTRSio/vb-departure-debrief.git
git push -u origin feat/departure-debrief-v1

# 2. Merge to main after the final review sign-off

# 3. Set the signing secret. The release workflow reads GitHub Actions secret
#    PLUGIN_SIGNING_KEY and signs with keyId vctrs-ed25519-2026 (pubkey
#    xwrZM4oG+MTlm5a2CVi3DEkE3zl1ctsHGA9j5kDuluw=). The secret must be the base64
#    private key that matches that pubkey — confirm the source file:
gh secret set PLUGIN_SIGNING_KEY -R VCTRSio/vb-departure-debrief \
  < ~/Work/VCTRS/.plugin-signing-keys/vctrs.privkey.b64

# 4. Tag to trigger .github/workflows/release.yml
git tag v0.1.0 && git push origin v0.1.0

# 5. Copy the `artifact` block CI prints in its job summary (url + digest + signature +
#    keyId) into marketplace-repository/plugins/vb-departure-debrief/manifest.json and
#    open that PR by hand. NEVER use a locally computed digest — CI ZIP bytes differ from
#    local ZIP bytes, so a local digest fails verification on every install.
```

Before step 4, re-verify the third-party install + consent path (Owner Decision 1).

---

## AMENDMENT — 2026-08-19 (post-review, owner-directed)

Two changes were made to this reviewed branch after the final review, on owner
instruction, in commit `26577f4`. The full gate was re-run afterwards and is green.

**1. Publisher identity → VCTRS.** `author` is now `"VCTRS"` and the signing key is
`vctrs-ed25519-2026` (pubkey `xwrZM4oG+MTlm5a2CVi3DEkE3zl1ctsHGA9j5kDuluw=`) across
`manifest.json`, `plugin.spec.json`, `marketplace/manifest.json`,
`.github/workflows/release.yml` and `scripts/test-in-app.sh`. That key was **already**
present in `marketplace-repository/trusted-keys.json` as publisher "VCTRS" and the local
`vctrs.pubkey.b64` matches it byte for byte, so **no keyring change is required**.
sign→verify was round-tripped against the local private key before the swap (rc=0), and
verified to reject a foreign pubkey (rc=1).

Any earlier reference in this document to Angus Fox or `angusfox-ed25519-2026` has been
corrected. The release step that read a key file named
`angusfox-ed25519-2026.privkey.b64` was **broken** — no such file exists; the real file
is `vctrs.privkey.b64`. That command would have failed as written.

**2. FORCE-RLS recipe standardized across all three sibling plugins.** All tenant
migrations in vb-departure-debrief, vb-compliance-export and vb-integration-health now
carry the identical six elements: `ENABLE` + `FORCE ROW LEVEL SECURITY` + a
`tenant_isolation` policy with explicit `USING` **and** `WITH CHECK` + a
`pg_has_role`-guarded `OWNER TO postgres` + the `app_user` grant, with RLS applied
**before** ownership so a failed owner step degrades to "isolated but not postgres-owned"
rather than fail-open.

Before this pass the three repos each implemented the guardrail differently — one omitted
`OWNER TO postgres` entirely, one left `WITH CHECK` implicit (Postgres defaults it to
the `USING` predicate, so this was never a hole), and one used a **bare**
`ALTER TABLE … OWNER TO postgres` that raises `must be able to SET ROLE "postgres"`
(SQLSTATE 42501) and aborts the whole install on a managed host (RDS, Cloud SQL) where the
migrating role is not a member of `postgres`. None of the three individual reviews could
see this, because each only looked at its own repo.

**Gate re-run after both changes** — `bash scripts/test-in-app.sh`: **70 passed (457 assertions)**;
`npm run test`: **13 passed**; `npm run build`: clean; `php tools/plugin-lint.php`: clean.
Core firewall re-verified EMPTY (`vctrbase-php` and `vctrbase-toolbox` both untouched).
