# Departure Debrief (`vb-departure-debrief`) — Design

> Owner-approved design, 2026-08-17. Derived from the decision record
> `vctrbase-php:docs/superpowers/specs/2026-08-17-next-plugin-build-shortlist.md`
> (branch `claude/relaxed-meitner-002684`, commit `1084f8f`).
> Grounded against core **`f7ad1f7`** (= `v1.0.0-rc.4`); prod runs rc3 (`1579c35`).
> Every seam used below is verified present **and** live on rc3.

A structured, AI-assisted exit interview that captures a departing employee's tribal
knowledge before they leave. The roadmap calls this "the core VCTRS thesis, unbuilt" —
Layer 3 (elicited/tacit knowledge) of the pricing model.

---

## 1. The two design constraints that shape everything

Both were verified by reading `plugins/staff-hub/src/` at `f7ad1f7`, not assumed.

### 1.1 A terminated employee is invisible through the sanctioned seam

`StaffDirectory::lookup()` filters `is_active = true AND status = 'active'`
(`plugins/staff-hub/src/StaffDirectory.php:43`). Termination sets `is_active=false,
status='terminated'` (`EmployeeController.php:431-435`). The departing employee therefore
becomes unresolvable **at the exact moment the `staff.employee.terminated` event fires**.
The event payload carries only `sourceId` and a prose `summary` sentence — no email, no
department, no tenure.

**Resolution (owner-approved):** the debrief is opened while the employee is still
**ACTIVE**, via a `StaffDirectory::listAssignable` picker. The `staff.employee.terminated`
event *escalates an already-open debrief*; it is never the identity source.

Rejected, and not to be silently reintroduced during implementation:
- Parsing the display name out of the `summary` sentence — fragile, reviewer-rejectable.
- Extending `StaffDirectory` with an `includeSeparated` flag — that is a vctrbase-php
  core-adjacent round, owner-gated, and a separate task. **Not bundled here.**

### 1.2 SAFE_FIELDS carries neither tenure nor last day

`StaffHubEmployee::SAFE_FIELDS` (`plugins/staff-hub/src/Models/StaffHubEmployee.php:65-69`) is:

```
id, tenant_type, tenant_id, employee_number, display_name, title,
department_id, department_name, employment_type, status,
profile_photo_url, is_active, created_at, updated_at, edited_at, edited_by_id
```

`hire_date` and `termination_date` are **absent**, and `lookup($includePii: true)` adds only
`work_email`. So even while the employee is active, the plugin can never derive **tenure**
or the **planned last day** from staff-hub. Note also that `termination_date` can be set
through the ordinary employee-update path (`EmployeeController.php:348`) with **no event at
all** — so there is no signal to listen for either.

**Consequence, load-bearing for the data model:** `tenure_years` and `last_day` are
**HR-entered fields on our own record**. This is a net positive — the escalation deadline
becomes self-owned and seam-independent.

### 1.3 Consequence: the identity snapshot is mandatory, not an optimisation

Because §1.1 makes the employee unresolvable forever after termination, the debrief row
**must** snapshot the employee's identity fields at open time. Without the snapshot a
completed debrief degrades to an orphan UUID the moment it matters most. This is not
denormalisation for read speed; it is the only way the record survives its own trigger.

---

## 2. Seams used (all verified live on rc3)

| Seam | Use |
|---|---|
| `Vctrs\Plugins\StaffHub\StaffDirectory::listAssignable()` | The open-a-debrief staff picker |
| `StaffDirectory::lookup($tt,$tid,$id,$includePii)` | Optional `work_email` on the detail view, PII-gated |
| `App\Events\FeedEventRequested` (listen) | `staff-hub` / `staff.employee.terminated` → escalate |
| `App\Events\FeedEventRequested` (emit) | Our own `departure_debrief.*` activity |
| `App\Events\TaskRequested` | Chase + escalation tasks |
| `App\Support\EntityReferenceService` | debrief → `staff.employee` edge |
| `POST /api/v1/ai/proxy` | Client-side question suggestion + summary drafting |
| `App\Rbac\PermissionResolver::grants()` | PII gate (**never** `$user->can()`) |
| `App\Support\TenantContext` | Tenant + actor resolution in controllers |

**Deliberately NOT used:**
- `App\Support\Expiry\ExpiringDatasetProvider` — see §5.2.
- `Vctrs\Plugins\Vault\Services\VaultService::addDocument()` — see §7.
- `App\Ai\ProviderGateway` server-side — it requires the caller to supply a decrypted
  tenant API key. AI is client-fetch through the proxy only.

---

## 3. Identity & repo shape

| Property | Value |
|---|---|
| Repo / slug / `id` | `vb-departure-debrief` |
| Namespace | `Vctrs\Plugins\VbDepartureDebrief` |
| Provider | `Vctrs\Plugins\VbDepartureDebrief\VbDepartureDebriefServiceProvider` |
| Table prefix | `vb_departure_debrief_` |
| Ability namespace | `vb-departure-debrief.*` — **must equal the slug** (§6.1) |
| `visibility` | `marketplace` |
| `distribution` | `extracted` |
| `status` / `enabledByDefault` | `draft` / `false` |
| Version | `0.1.0` |
| Author / `keyId` | Angus Fox / `angusfox-ed25519-2026` |
| Signing pubkey | `Jf8T1JxrKQMZDJhVa5IsbY8GHFPUEHkEdUxaOE6ildw=` |

Structure templated wholesale from **`vb-gratitude`** — the only existing repo carrying
`visibility: marketplace`, `plugin.spec.json`, `marketplace/manifest.json`,
`permissionGrants`, `.gitattributes`, and a separate `ci.yml`.

```
src/ ui/ database/migrations/ tests/ dist/ docs/ scripts/ tools/ marketplace/ assets/
manifest.json plugin.spec.json package.json vite.plugin.config.ts
.github/workflows/{ci.yml,release.yml} .gitattributes .gitignore LICENSE README.md
```

**No `composer.json`.** External plugins ship none — the host's `RuntimeAutoloader` derives
the PSR-4 root from the namespace (kebab-of-namespace ⇒ slug). Test-time autoloading comes
from the `spl_autoload_register` shim in `tests/bootstrap.php`.

`.gitattributes` must carry `* text=auto eol=lf` — without it a CRLF checkout produces
different ZIP bytes and signature verification fails at install.

---

## 4. Data model

Three tenant tables. **Every one** gets, in this order: `ENABLE ROW LEVEL SECURITY` →
`DROP POLICY IF EXISTS` → `CREATE POLICY <table>_tenant_isolation` → `FORCE ROW LEVEL
SECURITY` → guarded `app_user` grant block. The policy carries **both `USING` and `WITH
CHECK`** — these tables are written, and core's own `entity_references` template carries
`WITH CHECK` for exactly that reason. (The two shipped plugin templates in vb-oem-cert and
vb-warranty-recall are `USING`-only; that is the fidelity gap we close here.)

Predicate, verbatim from core:

```
current_setting('app.bypass_rls', true) = '1'
OR ( (tenant_type)::text = current_setting('app.tenant_type', true)
     AND (tenant_id)::text = NULLIF(current_setting('app.tenant_id', true), '') )
```

`Schema::create` sits behind an `if (! Schema::hasTable(...))` guard; `applyRls()` runs
**unconditionally outside** that guard so FORCE-RLS is reasserted on every substrate.
`down()` does `NO FORCE` → `DROP POLICY IF EXISTS` → `dropIfExists`.

PKs are `uuid ... default gen_random_uuid()`; models add app-side UUIDs via
`HasStringUuid`. **No ULIDs.** `tenant_type` is `string`, `tenant_id` is `uuid`.

### 4.1 `vb_departure_debrief_debriefs`

| Column | Type | Notes |
|---|---|---|
| `id` | uuid PK | `gen_random_uuid()` default |
| `tenant_type` / `tenant_id` | string / uuid | RLS keys |
| `employee_id` | uuid | staff.employee id. **No FK** — cross-domain |
| `employee_name` | text | **Snapshot** (§1.3) |
| `employee_number` | text nullable | Snapshot |
| `employee_title` | text nullable | Snapshot |
| `employee_department_id` | uuid nullable | Snapshot |
| `employee_department_name` | text nullable | Snapshot; also the `TaskRequested.department` |
| `tenure_years` | numeric(4,1) nullable | HR-entered (§1.2) |
| `last_day` | date nullable | HR-entered (§1.2); drives the sweep |
| `departure_reason` | text nullable | `voluntary`·`involuntary`·`retirement`·`other` |
| `status` | text | `draft`·`in_progress`·`completed`·`cancelled`, default `draft` |
| `urgency` | text | `normal`·`urgent`, default `normal` |
| `owner_user_id` | uuid | The HR user who opened it; the chase-task assignee |
| `terminated_event_at` | timestamptz nullable | Stamped by the listener |
| `completed_at` | timestamptz nullable | |
| `summary_markdown` | text nullable | HR-approved handover summary |
| `summary_source` | text nullable | `ai_assisted`·`manual` |
| `created_at`/`updated_at` | timestamps | |
| audit six | | `deleted_at`, `deleted_by_id`, `delete_reason`, `edited_at`, `edited_by_id`, `edit_count` |

Indexes: `(tenant_type, tenant_id)`; `(tenant_type, tenant_id, status)`;
`(tenant_type, tenant_id, employee_id)`; partial
`(tenant_type, tenant_id) WHERE deleted_at IS NULL`.

Model: `extends App\Plugins\PluginModel` (brings `BelongsToTenant` + `HasStringUuid` +
`$guarded = []`), `use AdminManageable implements AdminManageableModel`, plus a
`public const SAFE_FIELDS` projection allowlist. No `$fillable`, no `$hidden` — the house
convention is SAFE_FIELDS projection plus controller-side column allowlists.

### 4.2 `vb_departure_debrief_responses`

`id`, `tenant_type`, `tenant_id`, `debrief_id` (uuid), `category` (text),
`question_key` (text nullable — null for AI/ad-hoc), **`question_text` (text, denormalised)**,
`question_source` (`bank`·`ai`·`manual`), `answer_text` (text nullable),
`sort_order` (integer), `answered_at` (timestamptz nullable),
`answered_by_user_id` (uuid nullable), timestamps.

`question_text` is stored on the row so the static bank can be revised in a later release
without silently rewriting the meaning of interviews already conducted.

Indexes: `(tenant_type, tenant_id)`; `(tenant_type, tenant_id, debrief_id, sort_order)`.

### 4.3 `vb_departure_debrief_reminders`

The idempotency ledger. `id`, `tenant_type`, `tenant_id`, `debrief_id` (uuid),
`threshold_days` (integer), `fired_at` (timestamptz), timestamps.

```
UNIQUE (tenant_type, tenant_id, debrief_id, threshold_days)
```

That unique index **is** the idempotency guard — the sweep inserts the ledger row first and
treats a unique violation as "already fired", which makes it race-safe rather than
read-then-write racy. `threshold_days = -1` is the reserved sentinel for the
terminated-event escalation, so that also fires exactly once per debrief.

We keep our own ledger rather than the core `expiry_alerts` ledger because we are not using
the core scheduler at all (§5.2).

---

## 5. Behaviour

### 5.1 Lifecycle

1. **Open.** HR picks an **active** employee via `StaffDirectory::listAssignable`, enters
   `last_day`, `tenure_years`, `departure_reason`. We snapshot the identity fields, create
   the debrief at `status=draft`, seed one response row per bank question (plus any
   AI-proposed questions HR accepted), link `debrief → staff.employee` through
   `EntityReferenceService`, and emit `departure_debrief.opened`.
2. **Conduct.** HR transcribes answers. The first saved answer moves `draft → in_progress`.
3. **Complete.** HR writes or AI-drafts the summary, edits it, approves. Sets
   `status=completed`, `completed_at`, `summary_source`; emits `departure_debrief.completed`.
4. **Cancel.** `status=cancelled`. The sweep ignores cancelled and completed records.

Only HR/manager users with a `vb-departure-debrief` ability ever touch the record. There is
no self-serve employee flow, no link tokens, and therefore no disabled-account problem.

### 5.2 Chasing — hand-rolled, and why

Scheduled task `vb-departure-debrief/chase-open-debriefs`, `perTenant: true`, cron `0 7 * * *`.

When `chaseEnabled` is false the job returns immediately without reading any debrief and
without writing any ledger row — so re-enabling it later does **not** retro-fire the
thresholds that elapsed while it was off; only thresholds still satisfied at the next run
fire.

For each debrief with `status IN ('draft','in_progress')` and `last_day IS NOT NULL`:
`days = last_day - today`. For each configured threshold `t` (default **14, 7, 1**) where
`days <= t`: attempt the ledger insert; on success fire `TaskRequested` with
`assignedTo = owner_user_id`, `department = employee_department_name`, `dueAt = last_day`,
`priority = 'high'` when `t <= 1` else `'normal'`.

**We do not use `ExpiringDatasetProvider`.** The core contract gives 90/60/30/0-day
thresholds, which is meaningless against a two-week notice period; it emits one
**unassigned** task per row, so it cannot route to the HR owner; it does no status
write-back; and it emits no feed event. This is the same verdict oem-cert and
vendor-manager reached — hand-roll rather than fight the contract.

### 5.3 The terminated listener

`Event::listen(FeedEventRequested::class, [StaffHubEventListener::class, 'handle'])`,
shaped on `vb-wp-sync/src/Listeners/StaffHubEventListener.php`.

Guard `sourceType === 'staff-hub'`, `match` on `eventType`, handle only
`staff.employee.terminated`. Resolve the open debrief by `employee_id === $event->sourceId`
inside `SystemContext::runAsTenant($event->tenantType, $event->tenantId, ...)`.

- **Found and open** → set `urgency='urgent'` and `terminated_event_at=now()`; claim ledger
  slot `-1`; fire `TaskRequested` at `priority='high'`; emit `departure_debrief.escalated`.
- **Not found, or already completed/cancelled** → clean no-op. **It never creates a
  record** — post-termination the identity is unresolvable (§1.1), so a record created here
  could carry nothing but a bare UUID.

The whole body sits in `try/catch` + `report()`. A listener failure must never break
staff-hub's originating write.

### 5.4 Cross-plugin linking

`src/Support/DebriefRelation.php`, following the `RecallRelation` / `OemCertRelation`
precedent of a plugin-local vocab class:

```php
const DEBRIEFS            = 'debriefs';
const DEBRIEF_SOURCE_TYPE = 'vb-departure-debrief.debrief';
const STAFF_TARGET_TYPE   = 'staff.employee';
```

`App\Support\EntityRelation` has no fitting constant today; `debriefs` is a candidate for
promotion in a later core round. `EntityReferenceService::link()` does not validate against
the registry, so a local const is correct and sufficient now.

### 5.5 Our own feed events

`departure_debrief.opened`, `departure_debrief.completed`, `departure_debrief.escalated` —
all with `sourceType: 'vb-departure-debrief'`, `sourceId: <debrief id>`,
`pluginNamespace: 'vb-departure-debrief'`.

---

## 6. Permissions, API, UI

### 6.1 Abilities — slug-prefixed, non-negotiable

`ManifestValidator::validatePermissionGrants()` throws unless every `permissionGrants` key
starts with `<slug>.`, and `PluginPermissionGrants` silently `continue`s past any key that
does not. A prettier namespace like `departure_debrief.*` would make the plugin unable to
ship grants at all — that is precisely why vb-oem-cert (`oem_cert.*`) has none.

| Ability | Granted to |
|---|---|
| `vb-departure-debrief.debriefs.read.rooftop` | agency/group/rooftop owner+admin, department_manager |
| `vb-departure-debrief.debriefs.manage.rooftop` | agency/group/rooftop owner+admin, department_manager |
| `vb-departure-debrief.debriefs.export.rooftop` | agency/group/rooftop owner+admin |
| `vb-departure-debrief.admin.manage.rooftop` | agency/group/rooftop owner+admin |

**`employee` and `read_only_auditor` are deliberately excluded from every ability.** The
record concentrates candid feedback about the employer alongside the tenant's most
sensitive operational knowledge; broad read access is the wrong default. An owner can still
grant either role per-membership with a `+perm` override.

The same ability strings are reused verbatim in `permissions[]`, `permissionGrants`, each
widget's `permission`, `settings.permission`, and each route's `can:` middleware.

### 6.2 Routes

All under `Route::middleware(['web','session-api'])->prefix('api/v1/vb-departure-debrief')
->name('vb-departure-debrief.api.')`, every route carrying its own `can:` gate and
returning the `ApiResponse::success()` envelope.

| Method | Path | Ability |
|---|---|---|
| GET | `/debriefs` | `debriefs.read.rooftop` |
| GET | `/debriefs/{id}` | `debriefs.read.rooftop` |
| POST | `/debriefs` | `debriefs.manage.rooftop` |
| PUT | `/debriefs/{id}` | `debriefs.manage.rooftop` |
| PUT | `/debriefs/{id}/responses/{responseId}` | `debriefs.manage.rooftop` |
| POST | `/debriefs/{id}/responses` | `debriefs.manage.rooftop` (ad-hoc / accepted-AI question) |
| POST | `/debriefs/{id}/complete` | `debriefs.manage.rooftop` |
| GET | `/debriefs/{id}/export` | `debriefs.export.rooftop` |
| GET | `/staff/assignable` | `debriefs.manage.rooftop` (picker passthrough) |
| GET | `/question-bank` | `debriefs.manage.rooftop` |

`work_email` is exposed on the detail view only when
`app(PermissionResolver::class)->grants($ctx->permissions(), 'staff.pii.view.rooftop')` —
the server decides, and `lookup(..., includePii: true)` is called only after that check.
Note this returns null for a terminated employee by construction; the snapshot fields are
what remain, and that is expected.

### 6.3 Export

`GET /debriefs/{id}/export?format=md|json`, gated `debriefs.export.rooftop`, rendered
**server-side** from our own tables and streamed as an attachment with
`Content-Disposition` and `X-Content-Type-Options: nosniff`. Server-rendered so the
artifact is byte-identical regardless of UI state. No `ObjectStore`, no Vault (§7).

### 6.4 UI

Client-fetch ESM bundle: `ui/entry.tsx` → single `dist/entry.js`, React/ReactDOM external
and supplied by the host at mount. No Inertia, no router — views switch on
`R.useState<View>`: **List → Interview → Summary**. Primitives come off `host.ui`;
`createApiClient('/api/v1/vb-departure-debrief')` from the vendored
`ui/plugin-ui/client.ts`.

Two AI affordances, both direct `POST /api/v1/ai/proxy` with session credentials:

1. **Suggest more questions** — role/department/tenure in, extra questions out, each
   individually acceptable or dismissable by HR before it becomes a response row.
2. **Draft summary** — completed answers in, a themes / at-risk-knowledge / who-takes-what
   draft out, always editable and requiring explicit HR approval before save.

**AI is strictly an enhancement.** The proxy `abort`s **400** with "No active AI provider
configuration for this tenant" when the tenant has no BYOK key, and is additionally gated on
`ai.use.rooftop`. Both affordances render a clean "AI not configured" state on 400 and a
retryable notice on 502/504, and **neither ever blocks a save**. The static bank alone must
deliver a complete, useful debrief.

Three proxy constraints the UI must respect, all verified in core:

- **`provider` is required and enum-validated** against `config('ai.providers')` =
  `openai`, `anthropic`, `openrouter`, `xai`. There is **no server-side default** — an
  absent or empty provider is a 422, not a fallback. The `aiProvider` setting therefore
  defaults to a concrete value (`anthropic`), and an empty value **disables** both AI
  affordances client-side rather than issuing a request that cannot succeed.
- **Request bodies over 200 KB are rejected 413** (`AiBodySizeLimit`). The *Draft summary*
  call serialises every answer, so its payload must be explicitly bounded — cap the
  per-answer excerpt and the total assembled prompt, and surface "debrief too long to
  summarise automatically" rather than firing a request that will 413.
- **Per-tenant rate limit is 60 requests/minute** (`AiRateLimit`), shared with every other
  AI consumer in the tenant. Treat 429 as a retryable inline notice.

We are the first consumer of `/api/v1/ai/proxy` anywhere in the tree — no plugin or core UI
calls it today. The endpoint itself is well covered in core (`AiProxyBufferedTest`,
`AiProxyStreamTest`), so this is a low-risk first use, but it is a first use.

### 6.5 Settings (declarative, manifest-only)

| Key | Type | Default | Notes |
|---|---|---|---|
| `chaseEnabled` | boolean | `true` | False ⇒ sweep no-ops entirely (§5.2) |
| `chaseThresholdsCsv` | string | `"14,7,1"` | Days before `last_day`; parsed to a sorted unique int list, non-numeric entries discarded |
| `aiEnabled` | boolean | `true` | False ⇒ both AI affordances hidden |
| `aiProvider` | select | `anthropic` | One of `openai`·`anthropic`·`openrouter`·`xai`; empty disables AI (§6.4) |
| `includeCandidFeedback` | boolean | `true` | False ⇒ the Candid Feedback category is not seeded |

Permission: `vb-departure-debrief.admin.manage.rooftop`.

### 6.6 Widgets

`vb-departure-debrief.openDebriefs` (metric) · `vb-departure-debrief.overdueDebriefs`
(metric — past `last_day`, still open) · `vb-departure-debrief.recentCompletions` (list).

Every key must appear in **both** `manifest.json → widgets[]` and
`ServiceProvider::widgets()`, or the card renders and then 404s. Resolvers read
`app(TenantContext::class)` at call time, never at registration.

---

## 7. The question bank

Static, in `src/Support/QuestionBank.php`, ~3–5 questions per category. This is the actual
Layer-3 content and the substance of the product.

| Category | Elicits |
|---|---|
| **Role Reality** | What you actually did vs the job description; the tasks nobody knows you do |
| **Systems & Access** | Vendor portals, shared mailboxes, logins, physical keys |
| **Relationships** | Key customers, vendors, OEM reps — and the history behind each |
| **Process & Workarounds** | The undocumented steps; "we always do X because Y" |
| **In-Flight Work** | Open deals, pending claims, promises made |
| **Risks & Landmines** | What breaks in 30 days if nobody picks it up |
| **Successor Guidance** | Who should take what; day-one advice for a replacement |
| **Candid Feedback** | Why you're leaving; what would have kept you — suppressed when `includeCandidFeedback` is false |

Bank entries carry a stable `question_key` so revisions are traceable; `question_text` is
copied onto the response row at seed time (§4.2).

---

## 8. Explicitly out of scope for v1

- **Vault archival.** `VaultService::addDocument()` has zero external consumers ever and
  requires the caller to have already written bytes via `App\Storage\ObjectStore` and to
  supply a `\Closure(Document): string $keyResolver`. Owner decision: **defer**, and ship
  the plain download export (§6.3) instead. A `VaultDirectory`-style link is a later round.
- **Any `StaffDirectory` extension** (`includeSeparated`, `hire_date`/`termination_date` in
  SAFE_FIELDS). Core-adjacent, owner-gated, separate round.
- **Employee self-serve answering.** Considered and rejected — see §5.1.
- **`ExpiringDatasetProvider` registration.** See §5.2.

---

## 9. Error handling

| Failure | Behaviour |
|---|---|
| staff-hub disabled / absent | Guarded `class_exists` + `app()->bound`. Picker returns empty with a clear message; **existing debriefs stay fully usable** — that is what the snapshot buys |
| `staff.employee.terminated` for an unknown employee | Clean no-op; never creates a record |
| Listener throws | `try/catch` + `report()`; staff-hub's write is never broken |
| Sweep hits a bad row | Per-debrief `try/catch`; one row cannot kill a tenant's run |
| Duplicate sweep run | Ledger unique-violation → treated as already-fired; exactly one task |
| AI proxy 400 (no BYOK key) | Inline "AI not configured for this tenant"; save path unaffected |
| AI proxy 413 (body > 200 KB) | Prevented client-side by bounding the summary payload; if hit, "debrief too long to summarise automatically" |
| AI proxy 429 (60/min tenant limit) | Retryable inline notice; save path unaffected |
| AI proxy 502 / 504 | Retryable inline notice; save path unaffected |
| Caller lacks `staff.pii.view.rooftop` | `work_email` omitted; everything else renders |

---

## 10. Testing

Harness: `bash scripts/test-in-app.sh [path]` against a throwaway vctrbase-php worktree
pinned to core **`f7ad1f7`**, created with `git worktree add -f --detach`. The script
bind-mounts the main repo's `vendor/`, `touch`es an empty `.env`, restores a private
`vctrs_test_vb_departure_debrief` DB from the committed schema dump, then runs the host
migrations followed by — the gbp-lesson line — the plugin's own migrations **committed**:

```bash
php artisan migrate --force --no-interaction --realpath --path=/plugin-src/database/migrations
```

**Do not** add a `beforeEach` migration hook for plugin tables: creating tables inside the
owner-connection test transaction deadlocks any job running on the `app_user` RLS connection.

### Pest

| Test | Asserts |
|---|---|
| `SignedInstallBootTest` | **Mandatory.** Signed install → `trust === 'signed_first_party'` → server code ran → all 3 tables exist → a session-authed route returns 200 → a widget resolver returns the right value |
| `SigningByteCompatTest` | **Mandatory.** `tools/sign.php` stays byte-compatible with core `ArtifactSigning` |
| `RlsIsolationTest` | Cross-tenant leak proof on **all three** tables, on the `app_user` connection |
| `MigrationsTest` | Tables, columns, and the ENABLE + FORCE + `tenant_isolation` policy all present |
| `DebriefLifecycleTest` | draft→in_progress→completed; snapshot fields correct; cancelled ignored |
| `TerminatedEventListenerTest` | Escalates an open debrief; no-ops on unknown employee; **never creates a record**; swallows exceptions |
| `ChaseSweepTest` | Threshold firing at 14/7/1; run twice → exactly one task; skips completed/cancelled/null-last_day |
| `HttpEndpointsTest` | Every route's `can:` gate; envelope shape; PII gate on `work_email` |
| `ExportTest` | md + json output; export ability enforced |
| `QuestionBankTest` | Unique keys, known categories, `includeCandidFeedback` suppression |

The standalone harness may run with sibling plugins **disabled**, so any test touching
staff-hub binds a fake via `app()->instance(StaffDirectory::class, $fake)` — test-only, no
`src/` change. That fake is **written fresh** against the current 4-arg
`lookup($tt, $tid, $id, $includePii = false)` signature. Do **not** copy the mocks from
loaner-fleet, looker-studio, gbp, hrizn, or vendor-manager — they carry a stale 3-arg
signature that fatals against current core.

### vitest

`ui/__tests__/entry.test.tsx` — the ESM mount contract, view switching, and the
AI-unavailable fallback path.

### Release gate

Full suite green before done, **run whole-suite, never per-file** (the slice-5 lesson: a
per-file-green change once missed a cross-file consumer): Pest + `npm run test` +
`npm run build`. Plus `php tools/plugin-lint.php`, which hard-fails if any migration
touching `tenant_id` lacks `ENABLE` / `FORCE` / `CREATE POLICY` / `tenant_isolation` /
`app.tenant_id`.

---

## 11. Guardrails carried into implementation

1. **CORE FIREWALL — zero vctrbase-php edits.** `git -C /home/carmelo/Work/VCTRS/vctrbase-php
   status --porcelain` must be **empty** after every task. A genuine new core seam is its own
   owner-gated round, halted for sign-off, never bundled here.
2. Every tenant table ships fail-closed FORCE-RLS (§4). A tenant table without it
   auto-grants `app_user` across tenants via the baseline `ALTER DEFAULT PRIVILEGES` — a
   real cross-tenant leak.
3. Never `use App\Models\...` and never import another plugin's non-`*Directory` class;
   `tools/plugin-lint.php` fails the release on either.
4. Models: fable 5 implementer / Opus 4.8 reviewer. **Never Sonnet.**
5. **HALT AT READY-TO-RELEASE.** No merge, push, tag, publish, or marketplace submission
   without explicit owner approval. All work lives on `feat/departure-debrief-v1`; `main`
   is deliberately left unborn.
