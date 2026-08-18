# Departure Debrief Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ship `vb-departure-debrief` — an external VCTRbase marketplace plugin that captures a departing employee's tribal knowledge through a structured, optionally AI-assisted exit interview opened while the employee is still active.

**Architecture:** A standalone git repo templated on `vb-gratitude`, installed into the host as a signed ZIP. Three FORCE-RLS tenant tables hold debriefs, their per-question responses, and a reminder ledger. A `PluginModule` provider registers routes, widgets, a daily per-tenant chase job, and a listener on `FeedEventRequested`. The UI is a single client-fetch ESM bundle (no Inertia). AI is a strictly optional client-side call to the host's `/api/v1/ai/proxy`.

**Tech Stack:** PHP 8.3 / Laravel (host-supplied), Pest, PostgreSQL with row-level security, React 19 (host-supplied at mount), Vite 6 lib-mode ESM build, vitest, ext-sodium for Ed25519 artifact signing.

**Design spec:** `docs/superpowers/specs/2026-08-17-departure-debrief-design.md`. Read it before Task 1. Where this plan and the spec disagree, the spec wins — stop and report the conflict.

---

## Global Constraints

Every task's requirements implicitly include this section.

- **CORE FIREWALL — ZERO edits to `/home/carmelo/Work/VCTRS/vctrbase-php`.** After every task, `git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain` MUST output nothing. If a task appears to require a core change, STOP and report — a new core seam is a separate owner-gated round.
- **Branch:** all work on `feat/departure-debrief-v1`. `main` is deliberately unborn. Never merge, push, tag, or publish.
- Slug / repo / manifest `id`: `vb-departure-debrief`.
- PHP namespace root: `Vctrs\Plugins\VbDepartureDebrief\` → `src/`.
- Provider FQCN: `Vctrs\Plugins\VbDepartureDebrief\VbDepartureDebriefServiceProvider`.
- DB table prefix: `vb_departure_debrief_`.
- Ability namespace **must equal the slug**: `vb-departure-debrief.*`. Any other prefix makes `permissionGrants` silently non-functional.
- Manifest constants: `"visibility": "marketplace"`, `"distribution": "extracted"`, `"status": "draft"`, `"enabledByDefault": false`, `"version": "0.1.0"`, `"author": "Angus Fox"`, `"engines": {"vctrbase": "^1.0.0"}`, `"uiMode": "module"`, `"ui": {"entry": "dist/entry.js", ...}`.
- Signing key id: `angusfox-ed25519-2026`. Public key: `Jf8T1JxrKQMZDJhVa5IsbY8GHFPUEHkEdUxaOE6ildw=`.
- Every tenant table ships fail-closed FORCE-RLS: `ENABLE ROW LEVEL SECURITY` + `DROP POLICY IF EXISTS` + `CREATE POLICY <table>_tenant_isolation` carrying **both `USING` and `WITH CHECK`** + `FORCE ROW LEVEL SECURITY` + the guarded `app_user` grant block.
- **Never** `use App\Models\...`. **Never** import another plugin's class unless it is a `*Directory` seam. `tools/plugin-lint.php` fails the release on either.
- Permission checks in controller bodies use `app(App\Rbac\PermissionResolver::class)->grants($ctx->permissions(), $ability)` — **never** `$user->can()`. Route-level coarse gates use `can:` middleware.
- No `composer.json`. The host's `RuntimeAutoloader` provides runtime PSR-4; `tests/bootstrap.php` provides test-time PSR-4.
- Test harness: `bash scripts/test-in-app.sh` against a throwaway worktree pinned to core `f7ad1f7`.
- **Run the FULL Pest suite, never a single file**, before declaring a task done.
- Do NOT add a `beforeEach` migration hook for plugin tables — creating tables inside the owner-connection test transaction deadlocks jobs on the `app_user` RLS connection.

  **Measured in Task 2, not theoretical.** `pluginRunMigrations()` inside `beforeEach` takes `ACCESS EXCLUSIVE` on the tables for the life of the Pest transaction, so any read on the `pgsql_app` connection blocks forever — the run hard-hangs rather than failing. It is also redundant: `scripts/test-in-app.sh` already created the tables committed. **No test file in this plan calls `pluginRunMigrations()`.**

- **Any test file using `FakeStaffDirectory` must also `require_once __DIR__.'/Support/FakeStaffDirectory.php';`.** `tests/bootstrap.php` maps `Vctrs\Plugins\VbDepartureDebrief\` to `PLUGIN_SRC/src` only, so `…\Tests\Support\FakeStaffDirectory` resolves to a nonexistent `src/Tests/…` path and the host's `Tests\` → `tests/` mapping does not match either. Measured in Task 4 with an autoload probe, not assumed.

- **Every test file must open with `require_once __DIR__.'/bootstrap.php';`** immediately after `declare(strict_types=1);`. Nothing auto-loads `tests/bootstrap.php` — it is what registers the `Vctrs\Plugins\VbDepartureDebrief\` PSR-4 autoloader and defines `pluginSrc()`, `pluginRunMigrations()`, `pluginBindTenant()`, `pluginZip()`, and `pluginInstallSignedAndBoot()`. Omit it and the file dies with `Call to undefined function pluginBindTenant()` or a missing-class error. (Task 2 hit this; it costs a wasted RED run per file.)

- **Cross-connection test visibility.** Pest wraps each test in a transaction on the owner connection. A row seeded there is invisible to a separate `app_user`/`pgsql_app` session, which is its own connection. Any test that writes a row and then reads it back through `pgsql_app` must seed on a **committed** `pgsql_ddl` clone — the `vb-loaner-fleet` / `vb-oem-cert` house pattern — and clean up after itself.

- **`PLUGIN_TEST_TENANT` is `11111111-1111-1111-1111-111111111111`** (host `tests/Pest.php:140`). Never use that literal as a "second tenant" in an isolation test — it silently turns a cross-tenant assertion into a same-tenant one that passes for the wrong reason. Use `22222222-2222-2222-2222-222222222222`.

- **`WITH CHECK` is required on these tables' policies, but a cross-tenant `INSERT` test does not prove it.** Postgres reuses the `USING` expression as the check expression when a `FOR ALL` policy omits `WITH CHECK`, so that INSERT is refused either way (verified empirically in Task 2 by stripping the clause). What actually pins `WITH CHECK` is `MigrationsTest`'s assertion that `pg_policy.polwithcheck` is not null.
- Do NOT copy test mocks from `vb-loaner-fleet`, `vb-looker-studio`, `vb-google-business-profile`, `vb-hrizn`, or `vb-vendor-manager` — they carry a stale 3-arg `StaffDirectory::lookup` signature that fatals against current core. The current signature is `lookup(string $tenantType, string $tenantId, string $id, bool $includePii = false)`.
- Commit after every task with a conventional-commit message.

---

## Reference Sources

Read these before implementing. Paths are absolute.

| What | Where |
|---|---|
| Structural template (copy wholesale) | `/home/carmelo/Work/VCTRS/vctrbase-plugins/vb-gratitude/` |
| Harness variant with the committed pre-migrate line | `/home/carmelo/Work/VCTRS/vctrbase-plugins/vb-google-business-profile/scripts/test-in-app.sh:85` |
| Plugin FORCE-RLS migration template | `/home/carmelo/Work/VCTRS/vctrbase-plugins/vb-warranty-recall/database/migrations/2026_07_15_000002_create_warranty_recall_claims_table.php` |
| Core RLS template with `WITH CHECK` | `vctrbase-php/.claude/worktrees/agent-ae40ad2a7efd2163e/database/migrations/2026_08_04_000000_create_entity_references_table.php` |
| Listener shape | `/home/carmelo/Work/VCTRS/vctrbase-plugins/vb-wp-sync/src/Listeners/StaffHubEventListener.php` |
| Staff seam | `vctrbase-php/plugins/staff-hub/src/StaffDirectory.php` |
| `TaskRequested` / `FeedEventRequested` | `vctrbase-php/app/Events/` |
| `EntityReferenceService` / `EntityRelation` | `vctrbase-php/app/Support/` |
| AI proxy contract | `vctrbase-php/app/Http/Requests/Ai/AiProxyRequest.php`, `vctrbase-php/config/ai.php` |

---

## File Structure

```
vb-departure-debrief/
├── manifest.json                      # host contract: abilities, nav, widgets, settings, jobs
├── plugin.spec.json                   # generator source-of-truth, kept in sync with manifest
├── package.json                       # vb-departure-debrief-ui; axios prod, react dev-only
├── vite.plugin.config.ts              # lib-mode ESM, react/react-dom external
├── .gitattributes .gitignore LICENSE README.md CHANGELOG.md
├── marketplace/manifest.json          # submission stub, artifact block filled from CI
├── assets/icon.svg
├── .github/workflows/{ci.yml,release.yml}
├── scripts/{build-zip.sh,test-in-app.sh}
├── tools/{sign.php,verify.php,plugin-lint.php}
├── database/migrations/
│   ├── 2026_08_17_000001_create_vb_departure_debrief_debriefs_table.php
│   ├── 2026_08_17_000002_create_vb_departure_debrief_responses_table.php
│   └── 2026_08_17_000003_create_vb_departure_debrief_reminders_table.php
├── src/
│   ├── VbDepartureDebriefServiceProvider.php   # PluginModule: routes, widgets, listener, job
│   ├── routes.php                              # all api/v1/vb-departure-debrief routes + can: gates
│   ├── Models/{Debrief,DebriefResponse,DebriefReminder}.php
│   ├── Support/{QuestionBank,DebriefRelation,DebriefSettings,StaffLookup}.php
│   ├── Services/{DebriefService,DebriefExporter}.php
│   ├── Listeners/StaffHubEventListener.php
│   ├── Jobs/ChaseOpenDebriefsJob.php
│   └── Http/Controllers/{DebriefController,ResponseController,ExportController,StaffPickerController}.php
├── ui/
│   ├── entry.tsx                       # mount contract + view switch
│   ├── plugin-ui/client.ts             # vendored @vctrs/plugin-ui subset
│   ├── views/{DebriefList,DebriefInterview,DebriefSummary}.tsx
│   ├── ai.ts                           # /api/v1/ai/proxy wrapper + bounded payloads
│   └── __tests__/entry.test.tsx
└── tests/                              # synced into the worktree by test-in-app.sh
    ├── bootstrap.php
    ├── SigningByteCompatTest.php  SignedInstallBootTest.php  RlsIsolationTest.php
    ├── MigrationsTest.php  QuestionBankTest.php  DebriefLifecycleTest.php
    ├── ResponsesTest.php  ExportTest.php  TerminatedEventListenerTest.php
    ├── ChaseSweepTest.php  HttpEndpointsTest.php  WidgetsTest.php
    └── Support/FakeStaffDirectory.php
```

**Responsibility boundaries.** `DebriefService` owns all state transitions and is the only writer of `status`/`completed_at`; controllers validate and delegate. `QuestionBank` is pure data with no DB access. `StaffLookup` is the single guarded choke-point for every `StaffDirectory` call, so a disabled sibling degrades in exactly one place. `DebriefExporter` renders bytes and touches no HTTP. The listener and the job both call `DebriefService`, never Eloquent directly.

---

## Task 1: Repo scaffold, signing tooling, and test harness

Produces an installable, signable, buildable plugin skeleton. No domain logic yet.

**Files:**
- Create: `manifest.json`, `plugin.spec.json`, `package.json`, `vite.plugin.config.ts`, `.gitattributes`, `.gitignore`, `LICENSE`, `README.md`, `CHANGELOG.md`, `assets/icon.svg`, `marketplace/manifest.json`
- Create: `.github/workflows/ci.yml`, `.github/workflows/release.yml`
- Create: `scripts/build-zip.sh`, `scripts/test-in-app.sh`, `tools/sign.php`, `tools/verify.php`, `tools/plugin-lint.php`
- Create: `src/VbDepartureDebriefServiceProvider.php`, `src/routes.php`
- Create: `ui/entry.tsx`, `ui/plugin-ui/client.ts`, `ui/__tests__/entry.test.tsx`
- Test: `tests/bootstrap.php`, `tests/SigningByteCompatTest.php`

**Interfaces:**
- Consumes: nothing.
- Produces: harness helpers used by every later test — `pluginSrc(): string`, `pluginRunMigrations(): void`, `pluginBindTenant(string $userId, string $tenantId = PLUGIN_TEST_TENANT, string $type = 'rooftop'): TenantContext`, `pluginZip(?string $srcDir = null): string`, `pluginInstallSignedAndBoot(TenantContext $ctx): void`, and the constant `PLUGIN_TEST_TENANT`. Also produces the provider class name and the route prefix `api/v1/vb-departure-debrief`.

- [ ] **Step 1: Copy the template files that are plugin-agnostic**

These five files are copied **verbatim** from `vb-gratitude` with no edits at all. They are byte-compat-critical or pure boilerplate; retyping them risks silent drift.

```bash
cd /home/carmelo/Work/VCTRS/vctrbase-plugins/vb-departure-debrief
G=../vb-gratitude
mkdir -p tools ui/plugin-ui scripts assets marketplace .github/workflows
cp $G/tools/sign.php tools/sign.php
cp $G/tools/verify.php tools/verify.php
cp $G/ui/plugin-ui/client.ts ui/plugin-ui/client.ts
cp $G/.gitattributes .gitattributes
cp $G/LICENSE LICENSE
```

Then copy the four files that need slug substitution, and rewrite every occurrence of the gratitude identity:

```bash
cp $G/scripts/build-zip.sh scripts/build-zip.sh
cp $G/scripts/test-in-app.sh scripts/test-in-app.sh
cp $G/.gitignore .gitignore
cp $G/tests/bootstrap.php tests/bootstrap.php 2>/dev/null || mkdir -p tests && cp $G/tests/bootstrap.php tests/bootstrap.php
sed -i 's/vb-gratitude/vb-departure-debrief/g; s/vb_gratitude/vb_departure_debrief/g; s/VbGratitude/VbDepartureDebrief/g; s/Gratitude/DepartureDebrief/g' \
  scripts/build-zip.sh scripts/test-in-app.sh tests/bootstrap.php
```

Read each of the four substituted files afterwards and confirm no stray "Gratitude" or "gratitude" remains, and that prose comments still read sensibly.

- [ ] **Step 2: Add the committed pre-migrate line to the harness**

`vb-gratitude`'s harness does not create plugin tables outside the Pest transaction. Adding a `beforeEach` hook to do it would deadlock jobs on the `app_user` RLS connection. Instead add the gbp-lesson line.

In `scripts/test-in-app.sh`, find the container command block and insert one line immediately **after** the host migrate line so it reads:

```bash
  app sh -c "rm -rf database/schema 2>/dev/null || true; \
             touch .env; \
             php artisan migrate --force --no-interaction >/dev/null 2>&1 || true; \
             php artisan migrate --force --no-interaction --realpath --path=/plugin-src/database/migrations; \
             php -d memory_limit=1024M ./vendor/bin/pest $TARGET $EXTRA_ARGS"
```

Note the new line has **no** `|| true` — a plugin migration failure must fail the run loudly.

Also confirm the script's defaults now read:

```bash
WT="${WT:-$PLUGIN/../../vctrbase-php-vb-departure-debrief-test}"
DB="${DB:-vctrs_test_vb_departure_debrief}"
TARGET="${1:-tests/Feature/Plugins/VbDepartureDebrief}"
```

and that the in-tree-shadow removal guard is harmless (there is no in-tree `plugins/vb-departure-debrief`, so the `if [ -d ... ]` simply never fires — leave it).

- [ ] **Step 3: Write `manifest.json`**

```json
{
  "id": "vb-departure-debrief",
  "slug": "vb-departure-debrief",
  "name": "Departure Debrief",
  "version": "0.1.0",
  "description": "A structured, AI-assisted exit interview that captures a departing employee's tribal knowledge before they leave. HR opens the debrief while the employee is still active; a termination event escalates any unfinished debrief.",
  "author": "Angus Fox",
  "visibility": "marketplace",
  "status": "draft",
  "enabledByDefault": false,
  "engines": { "vctrbase": "^1.0.0" },
  "provider": "Vctrs\\Plugins\\VbDepartureDebrief\\VbDepartureDebriefServiceProvider",
  "uiMode": "module",
  "ui": {
    "entry": "dist/entry.js",
    "nav": [
      { "key": "vb-departure-debrief", "label": "Departure Debrief", "path": "/dashboard/plugins/vb-departure-debrief/view" }
    ],
    "routes": [
      { "route": "/dashboard/plugins/vb-departure-debrief/view", "title": "Departure Debrief" }
    ]
  },
  "permissions": [
    "vb-departure-debrief.debriefs.read.rooftop",
    "vb-departure-debrief.debriefs.manage.rooftop",
    "vb-departure-debrief.debriefs.export.rooftop",
    "vb-departure-debrief.admin.manage.rooftop"
  ],
  "permissionGrants": {
    "vb-departure-debrief.debriefs.read.rooftop": [
      "agency_owner", "agency_admin", "group_owner", "group_admin",
      "rooftop_owner", "rooftop_admin", "department_manager"
    ],
    "vb-departure-debrief.debriefs.manage.rooftop": [
      "agency_owner", "agency_admin", "group_owner", "group_admin",
      "rooftop_owner", "rooftop_admin", "department_manager"
    ],
    "vb-departure-debrief.debriefs.export.rooftop": [
      "agency_owner", "agency_admin", "group_owner", "group_admin",
      "rooftop_owner", "rooftop_admin"
    ],
    "vb-departure-debrief.admin.manage.rooftop": [
      "agency_owner", "agency_admin", "group_owner", "group_admin",
      "rooftop_owner", "rooftop_admin"
    ]
  },
  "nav": [
    {
      "key": "vb-departure-debrief",
      "label": "Departure Debrief",
      "href": "/dashboard/plugins/vb-departure-debrief/view",
      "icon": "doorOpen"
    }
  ],
  "widgets": [
    { "key": "vb-departure-debrief.openDebriefs", "title": "Open departure debriefs", "permission": "vb-departure-debrief.debriefs.read.rooftop" },
    { "key": "vb-departure-debrief.overdueDebriefs", "title": "Overdue departure debriefs", "permission": "vb-departure-debrief.debriefs.read.rooftop" },
    { "key": "vb-departure-debrief.recentCompletions", "title": "Recently completed debriefs", "permission": "vb-departure-debrief.debriefs.read.rooftop" }
  ],
  "settings": {
    "permission": "vb-departure-debrief.admin.manage.rooftop",
    "admin": [
      { "key": "chaseEnabled", "label": "Chase unfinished debriefs", "group": "Reminders", "type": "boolean", "default": true },
      { "key": "chaseThresholdsCsv", "label": "Remind this many days before the last day", "group": "Reminders", "type": "string", "default": "14,7,1", "maxLength": 64 },
      { "key": "aiEnabled", "label": "Enable AI assistance", "group": "AI", "type": "boolean", "default": true },
      { "key": "aiProvider", "label": "AI provider", "group": "AI", "type": "select", "default": "anthropic",
        "options": [
          { "value": "anthropic", "label": "Anthropic" },
          { "value": "openai", "label": "OpenAI" },
          { "value": "openrouter", "label": "OpenRouter" },
          { "value": "xai", "label": "xAI" }
        ] },
      { "key": "includeCandidFeedback", "label": "Include the candid-feedback questions", "group": "Content", "type": "boolean", "default": true }
    ]
  },
  "jobs": [
    {
      "key": "vb-departure-debrief/chase-open-debriefs",
      "schedule": "0 7 * * *",
      "description": "Daily per-tenant sweep: remind the debrief owner as an employee's last day approaches."
    }
  ],
  "distribution": "extracted"
}
```

- [ ] **Step 4: Write `plugin.spec.json`, `marketplace/manifest.json`, `package.json`, `vite.plugin.config.ts`**

`plugin.spec.json` mirrors the manifest as the generator source-of-truth. Copy the structure from `vb-gratitude/plugin.spec.json` and set: `specVersion: 1`, `tier: "module"`, `slug: "vb-departure-debrief"`, `name: "Departure Debrief"`, `navLabel: "Departure Debrief"`, `navIcon: "doorOpen"`, `category: "hr"`, `visibility: "marketplace"`, `publisher: { "org": "VCTRSio", "keyId": "angusfox-ed25519-2026" }`. Its `permissions[]` are the structured `{resource, actions[], scope}` form that expands to the four flat strings above; its `widgets[]` keys are **unprefixed** (`openDebriefs`, `overdueDebriefs`, `recentCompletions`) because the manifest generator prepends `<slug>.`.

`marketplace/manifest.json`:

```json
{
  "slug": "vb-departure-debrief",
  "name": "Departure Debrief",
  "version": "0.1.0",
  "description": "A structured, AI-assisted exit interview that captures a departing employee's tribal knowledge before they leave.",
  "author": "Angus Fox",
  "category": "hr",
  "visibility": "marketplace",
  "engines": { "vctrbase": "^1.0.0" },
  "links": {
    "repository": "https://github.com/VCTRSio/vb-departure-debrief",
    "homepage": "https://vctrs.io"
  },
  "provider": "Vctrs\\Plugins\\VbDepartureDebrief\\VbDepartureDebriefServiceProvider",
  "artifact": {
    "url": "https://github.com/VCTRSio/vb-departure-debrief/releases/download/v0.1.0/vb-departure-debrief-0.1.0.zip",
    "digest": "REPLACE-WITH-VALUE-PRINTED-BY-RELEASE-CI",
    "signature": "REPLACE-WITH-VALUE-PRINTED-BY-RELEASE-CI",
    "keyId": "angusfox-ed25519-2026"
  }
}
```

`package.json`:

```json
{
  "name": "vb-departure-debrief-ui",
  "private": true,
  "type": "module",
  "scripts": {
    "build": "vite build --config vite.plugin.config.ts",
    "test": "vitest run"
  },
  "dependencies": {
    "axios": "^1.7.0"
  },
  "devDependencies": {
    "@testing-library/react": "^16.3.2",
    "@vitejs/plugin-react": "^4.2.0",
    "jsdom": "^29.1.1",
    "react": "^19.0.0",
    "react-dom": "^19.0.0",
    "typescript": "^5.5.0",
    "vite": "^6.0.11",
    "vitest": "^4.1.9"
  }
}
```

`vite.plugin.config.ts` — copy `vb-gratitude/vite.plugin.config.ts` verbatim. It is already plugin-agnostic (entry `ui/entry.tsx`, output `dist/entry.js`, `react`/`react-dom`/`react-dom/client` external). Do not add other externals: axios and the vendored client kit must be bundled inline.

- [ ] **Step 5: Write the minimal provider and routes**

`src/VbDepartureDebriefServiceProvider.php`:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief;

use App\Plugins\Contracts\PluginModule;
use App\Plugins\PluginManifest;
use Illuminate\Support\Facades\Route;

/**
 * Departure Debrief — plugin module contract.
 *
 * Constructed by the host as new self(PluginManifest $manifest, string $dir).
 * This is NOT a Laravel ServiceProvider: no boot(), no $this->app.
 *
 * WIDGET CONTRACT: every key returned by widgets() must also appear in
 * manifest.json widgets[], and vice versa. Declare one without the other and
 * the dashboard card renders, then 404s. Widgets land in Task 10.
 */
class VbDepartureDebriefServiceProvider implements PluginModule
{
    public function __construct(
        private readonly PluginManifest $manifest,
        private readonly string $dir,
    ) {}

    public function manifest(): PluginManifest
    {
        return $this->manifest;
    }

    public function register(): void
    {
        Route::group([], $this->dir.'/src/routes.php');
    }

    public function navItems(): array
    {
        return $this->manifest->nav;
    }

    public function widgets(): array
    {
        return [];
    }

    /** Abilities are declared in manifest.json, never here. */
    public function permissions(): array
    {
        return [];
    }
}
```

`src/routes.php`:

```php
<?php

declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';

use Illuminate\Support\Facades\Route;
use Vctrs\Plugins\VbDepartureDebrief\Http\Controllers\DebriefController;

/**
 * Session-authed client-fetch API. Every route carries its own coarse `can:`
 * gate; fine-grained and PII gates live in the controller bodies via
 * PermissionResolver::grants(). Responses use the ApiResponse envelope.
 */
Route::middleware(['web', 'session-api'])
    ->prefix('api/v1/vb-departure-debrief')
    ->name('vb-departure-debrief.api.')
    ->group(function () {
        Route::get('/debriefs', [DebriefController::class, 'index'])
            ->middleware('can:vb-departure-debrief.debriefs.read.rooftop')
            ->name('debriefs.index');
    });
```

`src/Http/Controllers/DebriefController.php` — a stub that proves boot and the envelope. It returns an empty list because no table exists until Task 2.

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Http\Controllers;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

class DebriefController
{
    public function index(): JsonResponse
    {
        return ApiResponse::success(['debriefs' => []]);
    }
}
```

- [ ] **Step 6: Write the minimal UI entry and its vitest**

`ui/entry.tsx`:

```tsx
type Host = {
  React: typeof import('react');
  ReactDOM: typeof import('react-dom/client');
  ui: Record<string, any>;
};

type PluginModule = {
  mount(el: HTMLElement, host: Host, props: any): (() => void) | void;
};

// React is NEVER imported here — the host supplies it at mount. Importing it
// would bundle a second React instance and break hooks.
const plugin: PluginModule = {
  mount(el, host) {
    const R = host.React;
    const root = host.ReactDOM.createRoot(el);
    root.render(R.createElement('div', { 'data-testid': 'vb-departure-debrief-root' }, 'Departure Debrief'));
    return () => root.unmount();
  },
};

export default plugin;
```

`ui/__tests__/entry.test.tsx`:

```tsx
// @vitest-environment jsdom
import { describe, expect, it } from 'vitest';
import * as React from 'react';
import * as ReactDOM from 'react-dom/client';
import { act } from 'react';
import plugin from '../entry';

describe('vb-departure-debrief entry', () => {
  it('mounts into the supplied element and returns an unmount function', async () => {
    const el = document.createElement('div');
    document.body.appendChild(el);

    let unmount: (() => void) | void;
    await act(async () => {
      unmount = plugin.mount(el, { React, ReactDOM, ui: {} }, {});
    });

    expect(el.querySelector('[data-testid="vb-departure-debrief-root"]')).not.toBeNull();
    expect(typeof unmount).toBe('function');

    await act(async () => {
      (unmount as () => void)();
    });
    expect(el.innerHTML).toBe('');
  });
});
```

- [ ] **Step 7: Write `tests/SigningByteCompatTest.php`**

Copy `vb-gratitude/tests/SigningByteCompatTest.php` verbatim, then apply the same slug/namespace substitution as Step 1. This test is the guard against `tools/sign.php` drifting from core `App\Plugins\ArtifactSigning`; the contract it pins is:

```
signature = base64_encode(sodium_crypto_sign_detached($bytes, $privRaw))
digest    = hash('sha256', $bytes)          // lowercase hex
keys are base64-encoded RAW ed25519 bytes   // not DER/PEM/PKCS8/SPKI
```

- [ ] **Step 8: Write `.github/workflows/release.yml` and `ci.yml`**

`release.yml` — copy `vb-oem-cert/.github/workflows/release.yml` (it already uses the angus key) and substitute the slug and display name. Confirm after substitution that `KEY_ID: angusfox-ed25519-2026`, `ZIP="dist/vb-departure-debrief-${VERSION}.zip"`, both `files:` lines, and the summary heading all name this plugin.

`ci.yml` — copy `vb-gratitude/.github/workflows/ci.yml` verbatim. Two jobs: `ui` (`npm ci` → `npm run test` → `npm run build`) and `php-lint` (`find src database tools -name '*.php' -print0 | xargs -0 -n1 php -l`).

- [ ] **Step 9: Build the bundle and run vitest**

```bash
cd /home/carmelo/Work/VCTRS/vctrbase-plugins/vb-departure-debrief
npm install
npm run test
npm run build
test -f dist/entry.js && echo "BUNDLE OK"
```

Expected: vitest 1 passed; `BUNDLE OK`.

- [ ] **Step 10: Run the Pest harness**

```bash
bash scripts/test-in-app.sh
```

Expected: the throwaway worktree `../vctrbase-php-vb-departure-debrief-test` is created, the private DB is restored, and `SigningByteCompatTest` passes. There are no migrations yet, so the added pre-migrate line runs against an empty `database/migrations/` directory — confirm that is a no-op success, not an error. If `artisan migrate --path` errors on an empty directory, add a `.gitkeep` to `database/migrations/` and re-run.

- [ ] **Step 11: Prove the core firewall and commit**

```bash
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
```

Expected: **no output**. If anything prints, STOP and report.

```bash
cd /home/carmelo/Work/VCTRS/vctrbase-plugins/vb-departure-debrief
git add -A
git commit -m "feat: repo scaffold, signing tooling, and Pest/vitest harness"
```

---

## Task 2: Migrations and models

**Files:**
- Create: `database/migrations/2026_08_17_000001_create_vb_departure_debrief_debriefs_table.php`
- Create: `database/migrations/2026_08_17_000002_create_vb_departure_debrief_responses_table.php`
- Create: `database/migrations/2026_08_17_000003_create_vb_departure_debrief_reminders_table.php`
- Create: `src/Models/Debrief.php`, `src/Models/DebriefResponse.php`, `src/Models/DebriefReminder.php`
- Test: `tests/MigrationsTest.php`, `tests/RlsIsolationTest.php`

**Interfaces:**
- Consumes: `pluginRunMigrations()`, `pluginBindTenant()` from Task 1.
- Produces: `Debrief`, `DebriefResponse`, `DebriefReminder` Eloquent models on tables `vb_departure_debrief_debriefs`, `vb_departure_debrief_responses`, `vb_departure_debrief_reminders`. `Debrief::SAFE_FIELDS` is the projection allowlist consumed by Tasks 5–7. Status values are the exact strings `draft`, `in_progress`, `completed`, `cancelled`; urgency is `normal` or `urgent`; `summary_source` is `ai_assisted` or `manual`.

- [ ] **Step 1: Write the failing migrations test**

`tests/MigrationsTest.php`:

```php
<?php

declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// NO beforeEach migration hook. scripts/test-in-app.sh already created these
// tables COMMITTED, outside the Pest transaction. Calling pluginRunMigrations()
// here is redundant AND hangs: its ALTER TABLE takes ACCESS EXCLUSIVE for the
// life of the test transaction, so any read on the pgsql_app connection blocks
// forever. (Verified in Task 2 against pg_stat_activity.)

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
```

- [ ] **Step 2: Run it to verify it fails**

```bash
bash scripts/test-in-app.sh tests/Feature/Plugins/VbDepartureDebrief/MigrationsTest.php
```

Expected: FAIL — `Schema::hasTable` returns false / no such table.

- [ ] **Step 3: Write the debriefs migration**

`database/migrations/2026_08_17_000001_create_vb_departure_debrief_debriefs_table.php`:

```php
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
```

Note the short `vb_dd_` index prefix: `vb_departure_debrief_debriefs` is already 29 characters and Postgres truncates identifiers at 63.

- [ ] **Step 4: Write the responses migration**

`database/migrations/2026_08_17_000002_create_vb_departure_debrief_responses_table.php` — identical structure to Step 3. Replace `private const T` with `'vb_departure_debrief_responses'`, and use this column block and these indexes:

```php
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
```

`question_text` is stored per row (not looked up from the bank) so a later revision of the bank cannot silently rewrite the meaning of interviews already conducted. The `applyRls()` and `down()` methods are byte-identical to Step 3 apart from `self::T`.

- [ ] **Step 5: Write the reminders migration**

`database/migrations/2026_08_17_000003_create_vb_departure_debrief_reminders_table.php` — same structure, `private const T = 'vb_departure_debrief_reminders'`, with:

```php
                $t->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $t->string('tenant_type');
                $t->uuid('tenant_id');
                $t->uuid('debrief_id');
                $t->integer('threshold_days');
                $t->timestampTz('fired_at');
                $t->timestamps();

                $t->index(['tenant_type', 'tenant_id'], 'vb_dd_reminders_tenant_idx');
                $t->unique(
                    ['tenant_type', 'tenant_id', 'debrief_id', 'threshold_days'],
                    'vb_dd_reminders_once_per_threshold',
                );
```

That unique index **is** the idempotency guard — the sweep inserts first and treats a unique violation as "already fired", which is race-safe. `threshold_days = -1` is the reserved sentinel for the terminated-event escalation.

- [ ] **Step 6: Write the models**

`src/Models/Debrief.php`:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Models;

use App\Plugins\Concerns\AdminManageable;
use App\Plugins\Contracts\AdminManageableModel;
use App\Plugins\PluginModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $tenant_type
 * @property string $tenant_id
 * @property string $employee_id
 * @property string $employee_name
 * @property string|null $employee_department_name
 * @property float|null $tenure_years
 * @property \Illuminate\Support\Carbon|null $last_day
 * @property string $status
 * @property string $urgency
 * @property string $owner_user_id
 */
class Debrief extends PluginModel implements AdminManageableModel
{
    use AdminManageable;

    protected $table = 'vb_departure_debrief_debriefs';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    /** Statuses the chase sweep and the terminated listener still act on. */
    public const OPEN_STATUSES = [self::STATUS_DRAFT, self::STATUS_IN_PROGRESS];

    public const URGENCY_NORMAL = 'normal';

    public const URGENCY_URGENT = 'urgent';

    /** @var array<int, string> */
    public const SAFE_FIELDS = [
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
    ];

    protected $casts = [
        'tenure_years' => 'float',
        'last_day' => 'date',
        'terminated_event_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    /** @return HasMany<DebriefResponse, $this> */
    public function responses(): HasMany
    {
        return $this->hasMany(DebriefResponse::class, 'debrief_id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }
}
```

`src/Models/DebriefResponse.php`:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Models;

use App\Plugins\PluginModel;

/**
 * @property string $id
 * @property string $debrief_id
 * @property string $category
 * @property string|null $question_key
 * @property string $question_text
 * @property string $question_source
 * @property string|null $answer_text
 * @property int $sort_order
 */
class DebriefResponse extends PluginModel
{
    protected $table = 'vb_departure_debrief_responses';

    public const SOURCE_BANK = 'bank';

    public const SOURCE_AI = 'ai';

    public const SOURCE_MANUAL = 'manual';

    /** @var array<int, string> */
    public const SAFE_FIELDS = [
        'id', 'tenant_type', 'tenant_id', 'debrief_id',
        'category', 'question_key', 'question_text', 'question_source',
        'answer_text', 'sort_order', 'answered_at', 'answered_by_user_id',
        'created_at', 'updated_at',
    ];

    protected $casts = [
        'sort_order' => 'integer',
        'answered_at' => 'datetime',
    ];
}
```

`src/Models/DebriefReminder.php`:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Models;

use App\Plugins\PluginModel;

/**
 * Idempotency ledger for the chase sweep. One row per (debrief, threshold);
 * the unique index is the guard. threshold_days = -1 is the reserved sentinel
 * for the terminated-event escalation.
 *
 * @property string $debrief_id
 * @property int $threshold_days
 */
class DebriefReminder extends PluginModel
{
    protected $table = 'vb_departure_debrief_reminders';

    /** Reserved threshold for the staff.employee.terminated escalation. */
    public const THRESHOLD_TERMINATED = -1;

    protected $casts = [
        'threshold_days' => 'integer',
        'fired_at' => 'datetime',
    ];
}
```

- [ ] **Step 7: Run the migrations test to verify it passes**

```bash
bash scripts/test-in-app.sh tests/Feature/Plugins/VbDepartureDebrief/MigrationsTest.php
```

Expected: PASS, all cases.

- [ ] **Step 8: Write the RLS isolation test**

`tests/RlsIsolationTest.php`. This must run on the `app_user` RLS connection (`pgsql_app`), not the owner connection — the owner bypasses nothing only because we set FORCE, but the realistic proof is the app connection.

```php
<?php

declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';

use Illuminate\Support\Facades\DB;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;

// NO beforeEach migration hook. scripts/test-in-app.sh already created these
// tables COMMITTED, outside the Pest transaction. Calling pluginRunMigrations()
// here is redundant AND hangs: its ALTER TABLE takes ACCESS EXCLUSIVE for the
// life of the test transaction, so any read on the pgsql_app connection blocks
// forever. (Verified in Task 2 against pg_stat_activity.)

/**
 * Write one debrief into tenant A, then read as tenant B on the RLS
 * connection. A leak here means the plugin auto-granted app_user across
 * tenants — the exact failure fail-closed RLS exists to prevent.
 */
it('never leaks a debrief across tenants on the app_user connection', function () {
    $tenantA = PLUGIN_TEST_TENANT;
    // MUST NOT equal PLUGIN_TEST_TENANT, which IS '1111...1111' in the host's
    // tests/Pest.php — using it here silently makes this a same-tenant test.
    $tenantB = '22222222-2222-2222-2222-222222222222';

    pluginBindTenant('00000000-0000-0000-0000-0000000000aa', $tenantA);

    // MUST seed on a COMMITTED connection. Pest wraps each test in a
    // transaction on the owner connection, and the pgsql_app session below is a
    // SEPARATE connection that cannot see uncommitted rows — seeding on the
    // default connection makes the "no leak" assertion vacuously true.
    $debrief = Debrief::on('pgsql_ddl')->create([
        'employee_id' => '33333333-3333-3333-3333-333333333333',
        'employee_name' => 'Tenant A Employee',
        'owner_user_id' => '00000000-0000-0000-0000-0000000000aa',
        'status' => Debrief::STATUS_DRAFT,
    ]);
    expect($debrief->tenant_id)->toBe($tenantA);

    // Anti-false-pass: prove the seed really committed and WOULD be visible
    // absent RLS. Without this, a silently-failed seed makes the isolation
    // assertion below pass for free.
    DB::connection('pgsql_ddl')->statement("SET app.bypass_rls = '1'");
    expect(DB::connection('pgsql_ddl')->select(
        'SELECT id FROM vb_departure_debrief_debriefs WHERE id = ?', [$debrief->id],
    ))->toHaveCount(1);

    // Read back through the RLS role with tenant B's GUCs set.
    DB::connection('pgsql_app')->statement("SET app.tenant_type = 'rooftop'");
    DB::connection('pgsql_app')->statement("SET app.tenant_id = '{$tenantB}'");

    $rows = DB::connection('pgsql_app')
        ->select('SELECT id FROM vb_departure_debrief_debriefs WHERE id = ?', [$debrief->id]);

    expect($rows)->toBeEmpty('tenant B must not see tenant A rows');

    // And the same connection DOES see its own tenant's rows.
    DB::connection('pgsql_app')->statement("SET app.tenant_id = '{$tenantA}'");
    $own = DB::connection('pgsql_app')
        ->select('SELECT id FROM vb_departure_debrief_debriefs WHERE id = ?', [$debrief->id]);
    expect($own)->toHaveCount(1);

    // Committed rows outlive the Pest transaction — clean up explicitly.
    DB::connection('pgsql_ddl')->delete(
        'DELETE FROM vb_departure_debrief_debriefs WHERE id = ?', [$debrief->id],
    );
});

it('refuses a cross-tenant INSERT via the policy WITH CHECK clause', function () {
    $tenantA = PLUGIN_TEST_TENANT;
    // MUST NOT equal PLUGIN_TEST_TENANT, which IS '1111...1111' in the host's
    // tests/Pest.php — using it here silently makes this a same-tenant test.
    $tenantB = '22222222-2222-2222-2222-222222222222';

    DB::connection('pgsql_app')->statement("SET app.tenant_type = 'rooftop'");
    DB::connection('pgsql_app')->statement("SET app.tenant_id = '{$tenantA}'");

    expect(fn () => DB::connection('pgsql_app')->insert(
        "INSERT INTO vb_departure_debrief_debriefs
           (tenant_type, tenant_id, employee_id, employee_name, owner_user_id, status)
         VALUES ('rooftop', ?, gen_random_uuid(), 'Smuggled', gen_random_uuid(), 'draft')",
        [$tenantB],
    ))->toThrow(\Illuminate\Database\QueryException::class);
});
```

The second case is what `WITH CHECK` buys and is the reason we diverge from the two shipped plugin templates.

- [ ] **Step 9: Run the RLS test**

```bash
bash scripts/test-in-app.sh tests/Feature/Plugins/VbDepartureDebrief/RlsIsolationTest.php
```

Expected: PASS. If the cross-tenant INSERT does **not** throw, the `WITH CHECK` clause is missing from a migration — fix the migration, do not weaken the test.

- [ ] **Step 10: Run the FULL suite, prove the firewall, and commit**

```bash
bash scripts/test-in-app.sh
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
```

Expected: all Pest tests pass; the firewall command prints nothing.

```bash
git add -A
git commit -m "feat: debriefs, responses, and reminders tables with fail-closed FORCE RLS"
```

---

## Task 3: Signed install and boot proof

The single most important integration test in the repo. It proves an uploaded, signed plugin actually boots inside a web request — the regression it guards is "uploaded server-code plugins that never boot in a web request, so their routes 404".

**Files:**
- Test: `tests/SignedInstallBootTest.php`
- Modify: `src/routes.php` (add the remaining route declarations as stubs)

**Interfaces:**
- Consumes: `pluginInstallSignedAndBoot(TenantContext $ctx)`, `pluginBindTenant()` from Task 1; the three tables from Task 2.
- Produces: nothing new for later tasks; it is a gate.

- [ ] **Step 1: Write the boot test**

`tests/SignedInstallBootTest.php`:

```php
<?php

declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';

use App\Plugins\PluginManager;
use Illuminate\Support\Facades\Schema;

/**
 * The mandatory proof test: a SIGNED artifact installs, is admitted at the
 * expected trust tier, its migrations run, its provider boots inside a real
 * web request, and a session-authed route answers 200 with the envelope.
 */
it('installs signed, boots, and serves a session-authed route', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    pluginInstallSignedAndBoot($ctx);

    $install = \App\Models\PluginInstall::query()
        ->where('slug', 'vb-departure-debrief')
        ->firstOrFail();
    expect($install->trust)->toBe('signed_first_party');

    foreach ([
        'vb_departure_debrief_debriefs',
        'vb_departure_debrief_responses',
        'vb_departure_debrief_reminders',
    ] as $table) {
        expect(Schema::hasTable($table))->toBeTrue("{$table} missing after signed install");
    }

    expect(app(PluginManager::class)->serverCodeRan('vb-departure-debrief'))->toBeTrue();

    $response = $this->getJson('/api/v1/vb-departure-debrief/debriefs');
    $response->assertOk();
    expect($response->json('status'))->toBe('success');
    expect($response->json('data.debriefs'))->toBeArray();
});
```

Note: `PluginInstall` is referenced here only inside a test that already runs in the host app context. If the host exposes a different accessor for trust, follow `vb-gratitude/tests/SignedInstallBootTest.php` exactly rather than this sketch — copy its assertions and substitute the slug and table names. **Read that file first** and prefer its shape.

- [ ] **Step 2: Run it to verify it fails**

```bash
bash scripts/test-in-app.sh tests/Feature/Plugins/VbDepartureDebrief/SignedInstallBootTest.php
```

Expected: FAIL. The likely first failure is the documented core gap — `PluginInstaller::installFromZip()` runs plugin migrations *before* `PluginManager::refresh()`, so uploaded migrations are silently skipped at install. `pluginInstallSignedAndBoot()` already compensates with `deleteDirectory` → `refresh()` → `installFromZip` → `refresh()` → `PluginMigrator::migrate(slug)` → `bootProviders()`. If tables are missing, verify that helper survived the Task 1 substitution intact.

- [ ] **Step 3: Declare the remaining routes**

Replace the route group body in `src/routes.php` with the full set. Controllers land in later tasks; declare only what exists so far plus this task's stub, and add each remaining route in the task that implements it. For now the file is:

```php
Route::middleware(['web', 'session-api'])
    ->prefix('api/v1/vb-departure-debrief')
    ->name('vb-departure-debrief.api.')
    ->group(function () {
        Route::get('/debriefs', [DebriefController::class, 'index'])
            ->middleware('can:vb-departure-debrief.debriefs.read.rooftop')
            ->name('debriefs.index');

        Route::get('/debriefs/{id}', [DebriefController::class, 'show'])
            ->middleware('can:vb-departure-debrief.debriefs.read.rooftop')
            ->where('id', '[0-9a-f-]+')
            ->name('debriefs.show');
    });
```

Add `show()` to `DebriefController` returning `ApiResponse::error('Not found', 404)` for now; Task 5 replaces it.

- [ ] **Step 4: Run the boot test to verify it passes**

```bash
bash scripts/test-in-app.sh tests/Feature/Plugins/VbDepartureDebrief/SignedInstallBootTest.php
```

Expected: PASS.

- [ ] **Step 5: Run the FULL suite, prove the firewall, and commit**

```bash
bash scripts/test-in-app.sh
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
git add -A && git commit -m "test: prove signed install, boot, and session-authed routing"
```

---

## Task 4: Question bank, relation vocab, settings, and the staff seam choke-point

Pure support classes with no HTTP surface. These are the four things every later task depends on.

**Files:**
- Create: `src/Support/QuestionBank.php`, `src/Support/DebriefRelation.php`, `src/Support/DebriefSettings.php`, `src/Support/StaffLookup.php`
- Create: `tests/Support/FakeStaffDirectory.php`
- Test: `tests/QuestionBankTest.php`

**Interfaces:**
- Consumes: nothing from earlier tasks.
- Produces:
  - `QuestionBank::categories(): array<int, string>`
  - `QuestionBank::questions(bool $includeCandidFeedback = true): array<int, array{key: string, category: string, text: string}>` — returned in presentation order.
  - `DebriefRelation::DEBRIEFS`, `::DEBRIEF_SOURCE_TYPE`, `::STAFF_TARGET_TYPE` string constants.
  - `DebriefSettings::chaseEnabled(): bool`, `::thresholds(): array<int, int>`, `::aiEnabled(): bool`, `::aiProvider(): string`, `::includeCandidFeedback(): bool`.
  - `StaffLookup::available(): bool`, `::listAssignable(string $tt, string $tid, ?string $search, int $limit): array`, `::lookup(string $tt, string $tid, string $id, bool $includePii = false): ?array`.

- [ ] **Step 1: Write the failing question-bank test**

`tests/QuestionBankTest.php`:

```php
<?php

declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';

use Vctrs\Plugins\VbDepartureDebrief\Support\QuestionBank;

it('exposes the eight elicitation categories', function () {
    expect(QuestionBank::categories())->toBe([
        'Role Reality',
        'Systems & Access',
        'Relationships',
        'Process & Workarounds',
        'In-Flight Work',
        'Risks & Landmines',
        'Successor Guidance',
        'Candid Feedback',
    ]);
});

it('gives every question a unique, stable key', function () {
    $keys = array_column(QuestionBank::questions(), 'key');
    expect($keys)->toHaveCount(count(array_unique($keys)));
    expect($keys)->each->toMatch('/^[a-z0-9_]+$/');
});

it('assigns every question to a known category', function () {
    $known = QuestionBank::categories();
    foreach (QuestionBank::questions() as $q) {
        expect($q['category'])->toBeIn($known);
        expect(trim($q['text']))->not->toBe('');
    }
});

it('suppresses the candid-feedback questions when the setting is off', function () {
    $with = QuestionBank::questions(true);
    $without = QuestionBank::questions(false);

    expect(count($without))->toBeLessThan(count($with));
    foreach ($without as $q) {
        expect($q['category'])->not->toBe('Candid Feedback');
    }
    // Suppressing that one category changes nothing else.
    $withNonCandid = array_values(array_filter($with, fn ($q) => $q['category'] !== 'Candid Feedback'));
    expect($without)->toBe($withNonCandid);
});

it('covers every category with at least three questions', function () {
    $byCategory = [];
    foreach (QuestionBank::questions() as $q) {
        $byCategory[$q['category']] = ($byCategory[$q['category']] ?? 0) + 1;
    }
    foreach (QuestionBank::categories() as $category) {
        expect($byCategory[$category] ?? 0)
            ->toBeGreaterThanOrEqual(3, "{$category} needs at least three questions");
    }
});
```

- [ ] **Step 2: Run it to verify it fails**

```bash
bash scripts/test-in-app.sh tests/Feature/Plugins/VbDepartureDebrief/QuestionBankTest.php
```

Expected: FAIL — class `QuestionBank` not found.

- [ ] **Step 3: Write the question bank**

`src/Support/QuestionBank.php`. This is the Layer-3 elicitation content — the substance of the product. Questions are phrased for an interviewer to read aloud.

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Support;

/**
 * The static baseline elicitation set. Pure data, no DB access.
 *
 * Keys are STABLE: question_text is copied onto each response row at seed
 * time, so revising the wording here never rewrites the meaning of an
 * interview already conducted. Never reuse or repurpose a retired key.
 */
final class QuestionBank
{
    public const CANDID_FEEDBACK = 'Candid Feedback';

    /** @return array<int, string> */
    public static function categories(): array
    {
        return [
            'Role Reality',
            'Systems & Access',
            'Relationships',
            'Process & Workarounds',
            'In-Flight Work',
            'Risks & Landmines',
            'Successor Guidance',
            self::CANDID_FEEDBACK,
        ];
    }

    /**
     * @return array<int, array{key: string, category: string, text: string}>
     */
    public static function questions(bool $includeCandidFeedback = true): array
    {
        $all = self::all();

        if ($includeCandidFeedback) {
            return $all;
        }

        return array_values(array_filter(
            $all,
            fn (array $q): bool => $q['category'] !== self::CANDID_FEEDBACK,
        ));
    }

    /** @return array<int, array{key: string, category: string, text: string}> */
    private static function all(): array
    {
        return [
            ['key' => 'role_actual_work', 'category' => 'Role Reality', 'text' => 'Walk me through a normal week. What did you actually spend your time on, as opposed to what the job description says?'],
            ['key' => 'role_invisible_tasks', 'category' => 'Role Reality', 'text' => 'What do you do that nobody else here knows you do?'],
            ['key' => 'role_recurring_calendar', 'category' => 'Role Reality', 'text' => 'What has to happen on a schedule — daily, weekly, monthly, at month-end — that will simply stop when you leave?'],
            ['key' => 'role_hardest_part', 'category' => 'Role Reality', 'text' => 'What was the hardest part of this job to learn, and how long did it take you?'],

            ['key' => 'access_systems', 'category' => 'Systems & Access', 'text' => 'List every system, portal, and tool you sign into for work — including the ones IT never set up for you.'],
            ['key' => 'access_shared_accounts', 'category' => 'Systems & Access', 'text' => 'Which shared mailboxes, group logins, or vendor portals are you the effective owner of?'],
            ['key' => 'access_physical', 'category' => 'Systems & Access', 'text' => 'What physical keys, fobs, codes, or equipment are in your possession?'],
            ['key' => 'access_personal_tools', 'category' => 'Systems & Access', 'text' => 'Do you keep any work records in a personal spreadsheet, notebook, or phone that should be handed over?'],

            ['key' => 'rel_key_customers', 'category' => 'Relationships', 'text' => 'Who are the customers who ask for you by name, and what should their next contact know about them?'],
            ['key' => 'rel_vendors', 'category' => 'Relationships', 'text' => 'Which vendor or OEM reps do you deal with directly? Who is genuinely helpful and who needs escalating?'],
            ['key' => 'rel_internal', 'category' => 'Relationships', 'text' => 'Inside the store, who do you rely on to get things unstuck, and for what?'],
            ['key' => 'rel_history', 'category' => 'Relationships', 'text' => 'Is there history with any account — a past dispute, a favour owed, a promise made — that someone taking over would not find in the system?'],

            ['key' => 'proc_undocumented', 'category' => 'Process & Workarounds', 'text' => 'What steps do you follow that are not written down anywhere?'],
            ['key' => 'proc_why_this_way', 'category' => 'Process & Workarounds', 'text' => 'What is something we always do a particular way, where you know the reason and most people do not?'],
            ['key' => 'proc_workarounds', 'category' => 'Process & Workarounds', 'text' => 'What workarounds do you use because a system or process does not do what it should?'],
            ['key' => 'proc_shortcuts', 'category' => 'Process & Workarounds', 'text' => 'What shortcut or trick did you figure out that saves real time?'],

            ['key' => 'work_open_items', 'category' => 'In-Flight Work', 'text' => 'What is open on your desk right now, and what is the next action on each?'],
            ['key' => 'work_promises', 'category' => 'In-Flight Work', 'text' => 'What have you promised anyone — customer, vendor, colleague — that has not been delivered yet?'],
            ['key' => 'work_deadlines', 'category' => 'In-Flight Work', 'text' => 'What deadlines fall in the next 90 days that you were tracking?'],
            ['key' => 'work_half_done', 'category' => 'In-Flight Work', 'text' => 'What did you start and not finish that someone should either pick up or formally kill?'],

            ['key' => 'risk_thirty_days', 'category' => 'Risks & Landmines', 'text' => 'If nobody picks up your work at all, what breaks first — and roughly when?'],
            ['key' => 'risk_fragile', 'category' => 'Risks & Landmines', 'text' => 'What is fragile, held together with tape, or dependent on one person or one machine?'],
            ['key' => 'risk_compliance', 'category' => 'Risks & Landmines', 'text' => 'Is there anything with a compliance, licensing, warranty, or audit deadline attached that you own?'],
            ['key' => 'risk_unspoken', 'category' => 'Risks & Landmines', 'text' => 'What problem does everyone know about but nobody has written down?'],

            ['key' => 'succ_who_takes_what', 'category' => 'Successor Guidance', 'text' => 'If you had to split your job across the people who are staying, who should take which part?'],
            ['key' => 'succ_day_one', 'category' => 'Successor Guidance', 'text' => 'What would you tell your replacement on their first morning?'],
            ['key' => 'succ_first_month', 'category' => 'Successor Guidance', 'text' => 'What should they NOT change in their first month, and why?'],
            ['key' => 'succ_reference_material', 'category' => 'Successor Guidance', 'text' => 'Where are your notes, templates, and reference material, and what should they read first?'],

            ['key' => 'candid_why_leaving', 'category' => self::CANDID_FEEDBACK, 'text' => 'What is the honest reason you decided to leave?'],
            ['key' => 'candid_what_would_have_kept', 'category' => self::CANDID_FEEDBACK, 'text' => 'What would have kept you here?'],
            ['key' => 'candid_advice_to_management', 'category' => self::CANDID_FEEDBACK, 'text' => 'What should management know that people do not feel able to say?'],
            ['key' => 'candid_would_recommend', 'category' => self::CANDID_FEEDBACK, 'text' => 'Would you recommend working here to someone you like? Why or why not?'],
        ];
    }
}
```

- [ ] **Step 4: Run the question-bank test to verify it passes**

```bash
bash scripts/test-in-app.sh tests/Feature/Plugins/VbDepartureDebrief/QuestionBankTest.php
```

Expected: PASS, all five cases.

- [ ] **Step 5: Write the relation vocab**

`src/Support/DebriefRelation.php`:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Support;

/**
 * Plugin-local relation vocabulary, following the RecallRelation /
 * OemCertRelation precedent. App\Support\EntityRelation has no fitting
 * constant today and EntityReferenceService::link() does not validate against
 * the registry, so a local const is correct. 'debriefs' is a candidate for
 * promotion into core EntityRelation in a later round.
 */
final class DebriefRelation
{
    /** A debrief debriefs a staff employee (source=debrief, target=staff.employee). */
    public const DEBRIEFS = 'debriefs';

    /** Stable source_type token for departure-debrief edges. */
    public const DEBRIEF_SOURCE_TYPE = 'vb-departure-debrief.debrief';

    /** Target token uses the OWNING domain's namespace, not our slug. */
    public const STAFF_TARGET_TYPE = 'staff.employee';
}
```

- [ ] **Step 6: Write the settings reader**

`src/Support/DebriefSettings.php`:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Support;

use App\Plugins\PluginSettings;

/**
 * Typed reader over the declarative manifest settings. Every accessor is
 * defensive: a tenant that has never opened the settings screen has no stored
 * values at all, so each falls back to the manifest default.
 */
final class DebriefSettings
{
    private const SLUG = 'vb-departure-debrief';

    /** @return array<string, mixed> */
    private static function all(): array
    {
        try {
            return app(PluginSettings::class)->resolve(self::SLUG) ?? [];
        } catch (\Throwable) {
            return [];
        }
    }

    public static function chaseEnabled(): bool
    {
        return (bool) (self::all()['chaseEnabled'] ?? true);
    }

    /**
     * Days-before-last-day reminder thresholds, sorted descending and unique.
     * Non-numeric and negative entries are discarded — a negative value would
     * collide with the THRESHOLD_TERMINATED sentinel.
     *
     * @return array<int, int>
     */
    public static function thresholds(): array
    {
        $raw = (string) (self::all()['chaseThresholdsCsv'] ?? '14,7,1');

        $parsed = [];
        foreach (explode(',', $raw) as $part) {
            $part = trim($part);
            if ($part === '' || ! ctype_digit($part)) {
                continue;
            }
            $parsed[] = (int) $part;
        }

        if ($parsed === []) {
            $parsed = [14, 7, 1];
        }

        $parsed = array_values(array_unique($parsed));
        rsort($parsed);

        return $parsed;
    }

    public static function aiEnabled(): bool
    {
        return (bool) (self::all()['aiEnabled'] ?? true);
    }

    /** Empty string means "AI disabled" — the proxy has no server-side default. */
    public static function aiProvider(): string
    {
        $provider = (string) (self::all()['aiProvider'] ?? 'anthropic');

        return in_array($provider, ['openai', 'anthropic', 'openrouter', 'xai'], true)
            ? $provider
            : '';
    }

    public static function includeCandidFeedback(): bool
    {
        return (bool) (self::all()['includeCandidFeedback'] ?? true);
    }
}
```

- [ ] **Step 7: Write the staff seam choke-point**

`src/Support/StaffLookup.php`. Every `StaffDirectory` call in the plugin goes through here, so a disabled sibling degrades in exactly one place.

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Support;

use Vctrs\Plugins\StaffHub\StaffDirectory;

/**
 * The single guarded entry point to the staff-hub seam.
 *
 * The standalone test harness — and a real host with staff-hub disabled — may
 * not have StaffDirectory at all, so every call is guarded and degrades to an
 * empty/null result rather than fataling. This is why Debrief snapshots the
 * employee identity at open time: once the sibling is gone, or once the
 * employee is terminated (lookup() filters is_active AND status='active'),
 * nothing here can resolve them again.
 */
final class StaffLookup
{
    public static function available(): bool
    {
        return class_exists(StaffDirectory::class) && app()->bound(StaffDirectory::class);
    }

    /** @return array<int, array<string, mixed>> */
    public static function listAssignable(
        string $tenantType,
        string $tenantId,
        ?string $search = null,
        int $limit = 100,
    ): array {
        if (! self::available()) {
            return [];
        }

        try {
            return app(StaffDirectory::class)
                ->listAssignable($tenantType, $tenantId, null, $search, $limit);
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * $includePii adds work_email ONLY. The CALLER must have already asserted
     * staff.pii.view.rooftop via PermissionResolver::grants() — this method
     * does not gate, it only projects.
     *
     * @return array<string, mixed>|null
     */
    public static function lookup(
        string $tenantType,
        string $tenantId,
        string $id,
        bool $includePii = false,
    ): ?array {
        if (! self::available()) {
            return null;
        }

        try {
            return app(StaffDirectory::class)->lookup($tenantType, $tenantId, $id, $includePii);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }
}
```

- [ ] **Step 8: Write the test fake for the staff seam**

`tests/Support/FakeStaffDirectory.php`. **Write this fresh.** Do not copy from loaner-fleet, looker-studio, gbp, hrizn, or vendor-manager — their mocks carry a stale 3-arg `lookup` that fatals against current core.

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Tests\Support;

/**
 * Test double for Vctrs\Plugins\StaffHub\StaffDirectory.
 *
 * Signature is pinned to CURRENT core:
 *   listAssignable(string, string, ?string, ?string, int): array
 *   lookup(string, string, string, bool = false): ?array
 *
 * Bind with app()->instance(StaffDirectory::class, new FakeStaffDirectory([...]))
 * — test-only, never a src/ change.
 */
class FakeStaffDirectory
{
    /** @param array<int, array<string, mixed>> $employees */
    public function __construct(private array $employees = []) {}

    /** @return array<int, array<string, mixed>> */
    public function listAssignable(
        string $tenantType,
        string $tenantId,
        ?string $departmentId = null,
        ?string $search = null,
        int $limit = 100,
    ): array {
        $rows = array_filter(
            $this->employees,
            fn (array $e): bool => ($e['is_active'] ?? true) && ($e['status'] ?? 'active') === 'active',
        );

        if ($search !== null && $search !== '') {
            $rows = array_filter(
                $rows,
                fn (array $e): bool => stripos((string) ($e['display_name'] ?? ''), $search) !== false,
            );
        }

        return array_slice(array_values($rows), 0, $limit);
    }

    /** @return array<string, mixed>|null */
    public function lookup(
        string $tenantType,
        string $tenantId,
        string $id,
        bool $includePii = false,
    ): ?array {
        foreach ($this->employees as $e) {
            if (($e['id'] ?? null) !== $id) {
                continue;
            }

            // Mirrors the real seam: a terminated employee is invisible.
            if (! ($e['is_active'] ?? true) || ($e['status'] ?? 'active') !== 'active') {
                return null;
            }

            $out = $e;
            if (! $includePii) {
                unset($out['work_email']);
            }
            unset($out['personal_email']);

            return $out;
        }

        return null;
    }

    public function staffIdForUser(string $tenantType, string $tenantId, string $userId): ?string
    {
        foreach ($this->employees as $e) {
            if (($e['user_id'] ?? null) === $userId) {
                return (string) $e['id'];
            }
        }

        return null;
    }
}
```

- [ ] **Step 9: Run the FULL suite, prove the firewall, and commit**

```bash
bash scripts/test-in-app.sh
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
git add -A && git commit -m "feat: question bank, relation vocab, settings reader, and guarded staff seam"
```

---

## Task 5: Open a debrief

**Files:**
- Create: `src/Services/DebriefService.php`
- Create: `src/Http/Controllers/StaffPickerController.php`
- Modify: `src/Http/Controllers/DebriefController.php` (real `index`, `show`, `store`, `update`)
- Modify: `src/routes.php`
- Test: `tests/DebriefLifecycleTest.php`

**Interfaces:**
- Consumes: `Debrief`, `DebriefResponse` (Task 2); `QuestionBank`, `DebriefRelation`, `DebriefSettings`, `StaffLookup` (Task 4).
- Produces: `DebriefService::open(array $input, TenantContext $ctx): Debrief` — creates the debrief, snapshots identity, seeds responses, links the entity reference, emits the feed event, and returns the fresh model. Also `DebriefService::seedResponses(Debrief $d): void`.

- [ ] **Step 1: Write the failing lifecycle test**

`tests/DebriefLifecycleTest.php`:

```php
<?php

declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';
// tests/bootstrap.php maps the plugin namespace to src/ ONLY, so the
// Tests\Support namespace does NOT autoload (measured in Task 4).
require_once __DIR__.'/Support/FakeStaffDirectory.php';

use App\Events\FeedEventRequested;
use App\Support\EntityReferenceService;
use Illuminate\Support\Facades\Event;
use Vctrs\Plugins\StaffHub\StaffDirectory;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Models\DebriefResponse;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefService;
use Vctrs\Plugins\VbDepartureDebrief\Support\DebriefRelation;
use Vctrs\Plugins\VbDepartureDebrief\Support\QuestionBank;
use Vctrs\Plugins\VbDepartureDebrief\Tests\Support\FakeStaffDirectory;

const EMP_ID = '33333333-3333-3333-3333-333333333333';

// No pluginRunMigrations() here — test-in-app.sh pre-migrates COMMITTED and the
// in-transaction ALTER TABLE would deadlock the app_user connection (Task 2).
beforeEach(function () {
    // The standalone harness may run with staff-hub DISABLED. Bind a fake —
    // test-only, no src change.
    app()->instance(StaffDirectory::class, new FakeStaffDirectory([[
        'id' => EMP_ID,
        'display_name' => 'Dana Ruiz',
        'employee_number' => 'E-4417',
        'title' => 'Service Advisor',
        'department_id' => '44444444-4444-4444-4444-444444444444',
        'department_name' => 'Service',
        'is_active' => true,
        'status' => 'active',
        'work_email' => 'dana@example.test',
    ]]));
});

it('snapshots the employee identity at open time', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);

    $debrief = app(DebriefService::class)->open([
        'employeeId' => EMP_ID,
        'lastDay' => now()->addDays(10)->toDateString(),
        'tenureYears' => 4.5,
        'departureReason' => 'voluntary',
    ], $ctx);

    expect($debrief->employee_id)->toBe(EMP_ID);
    expect($debrief->employee_name)->toBe('Dana Ruiz');
    expect($debrief->employee_number)->toBe('E-4417');
    expect($debrief->employee_title)->toBe('Service Advisor');
    expect($debrief->employee_department_name)->toBe('Service');
    expect($debrief->status)->toBe(Debrief::STATUS_DRAFT);
    expect($debrief->urgency)->toBe(Debrief::URGENCY_NORMAL);
    expect($debrief->owner_user_id)->toBe($ctx->userId());
    expect((float) $debrief->tenure_years)->toBe(4.5);
});

it('keeps the snapshot readable after the employee is terminated', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    $debrief = app(DebriefService::class)->open([
        'employeeId' => EMP_ID,
        'lastDay' => now()->addDays(10)->toDateString(),
    ], $ctx);

    // Simulate termination: the seam goes blind.
    app()->instance(StaffDirectory::class, new FakeStaffDirectory([[
        'id' => EMP_ID,
        'display_name' => 'Dana Ruiz',
        'is_active' => false,
        'status' => 'terminated',
    ]]));

    $reloaded = Debrief::findOrFail($debrief->id);
    expect($reloaded->employee_name)->toBe('Dana Ruiz');
});

it('seeds one response per bank question, in order', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    $debrief = app(DebriefService::class)->open([
        'employeeId' => EMP_ID,
        'lastDay' => now()->addDays(10)->toDateString(),
    ], $ctx);

    $responses = DebriefResponse::where('debrief_id', $debrief->id)
        ->orderBy('sort_order')->get();

    $expected = QuestionBank::questions(true);
    expect($responses)->toHaveCount(count($expected));
    expect($responses->first()->question_key)->toBe($expected[0]['key']);
    expect($responses->first()->question_text)->toBe($expected[0]['text']);
    expect($responses->first()->question_source)->toBe(DebriefResponse::SOURCE_BANK);
    expect($responses->pluck('sort_order')->all())->toBe(range(0, count($expected) - 1));
});

it('links the debrief to the staff employee and emits an opened event', function () {
    Event::fake([FeedEventRequested::class]);
    $ctx = pluginBindTenant(pluginTestUser()->id);

    $debrief = app(DebriefService::class)->open([
        'employeeId' => EMP_ID,
        'lastDay' => now()->addDays(10)->toDateString(),
    ], $ctx);

    $links = app(EntityReferenceService::class)->forSource(
        $ctx->activeTenantType(),
        $ctx->activeTenantId(),
        DebriefRelation::DEBRIEF_SOURCE_TYPE,
        $debrief->id,
    );
    expect($links)->toHaveCount(1);
    expect($links[0]['target_type'])->toBe(DebriefRelation::STAFF_TARGET_TYPE);
    expect($links[0]['target_id'])->toBe(EMP_ID);
    expect($links[0]['relation'])->toBe(DebriefRelation::DEBRIEFS);

    Event::assertDispatched(FeedEventRequested::class, fn ($e) =>
        $e->eventType === 'departure_debrief.opened'
        && $e->sourceType === 'vb-departure-debrief'
        && $e->sourceId === $debrief->id);
});

it('refuses to open a debrief for an employee the seam cannot resolve', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);

    expect(fn () => app(DebriefService::class)->open([
        'employeeId' => '99999999-9999-9999-9999-999999999999',
        'lastDay' => now()->addDays(10)->toDateString(),
    ], $ctx))->toThrow(EmployeeNotResolvableException::class);
});
```

- [ ] **Step 2: Run it to verify it fails**

```bash
bash scripts/test-in-app.sh tests/Feature/Plugins/VbDepartureDebrief/DebriefLifecycleTest.php
```

Expected: FAIL — class `DebriefService` not found.

- [ ] **Step 3: Write `DebriefService::open()`**

`src/Services/DebriefService.php`:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Services;

use App\Events\FeedEventRequested;
use App\Support\EntityReferenceService;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Models\DebriefResponse;
use Vctrs\Plugins\VbDepartureDebrief\Support\DebriefRelation;
use Vctrs\Plugins\VbDepartureDebrief\Support\DebriefSettings;
use Vctrs\Plugins\VbDepartureDebrief\Support\QuestionBank;
use Vctrs\Plugins\VbDepartureDebrief\Support\StaffLookup;

/**
 * Owns every debrief state transition. Controllers validate and delegate here;
 * the listener and the sweep job also come through here. This is the ONLY
 * writer of status / completed_at / urgency.
 */
class DebriefService
{
    public const PLUGIN_NAMESPACE = 'vb-departure-debrief';

    public const SOURCE_TYPE = 'vb-departure-debrief';

    /**
     * Open a debrief against a still-ACTIVE employee.
     *
     * The employee MUST be resolvable right now: StaffDirectory::lookup()
     * filters is_active AND status='active', so a terminated employee returns
     * null and there is no other sanctioned way to learn their name. That is
     * precisely why the debrief is opened before departure, and why we
     * snapshot identity here rather than resolving it on read.
     *
     * @param array{employeeId: string, lastDay?: ?string, tenureYears?: float|null, departureReason?: ?string} $input
     */
    public function open(array $input, TenantContext $ctx): Debrief
    {
        $employeeId = (string) $input['employeeId'];

        $employee = StaffLookup::lookup(
            $ctx->activeTenantType(),
            $ctx->activeTenantId(),
            $employeeId,
        );

        if ($employee === null) {
            // Narrow domain exception, NOT bare RuntimeException: QueryException
            // extends PDOException extends RuntimeException, so a controller
            // catching RuntimeException would answer a DB fault with a 422
            // carrying raw SQL. Lives in
            // src/Exceptions/EmployeeNotResolvableException.php.
            throw new EmployeeNotResolvableException(
                'That employee is not resolvable as an active staff record. A departure debrief must be opened before the employee is terminated.',
            );
        }

        $debrief = DB::transaction(function () use ($input, $ctx, $employeeId, $employee): Debrief {
            $debrief = Debrief::create([
                'employee_id' => $employeeId,
                'employee_name' => (string) ($employee['display_name'] ?? 'Unknown'),
                'employee_number' => $employee['employee_number'] ?? null,
                'employee_title' => $employee['title'] ?? null,
                'employee_department_id' => $employee['department_id'] ?? null,
                'employee_department_name' => $employee['department_name'] ?? null,
                'tenure_years' => $input['tenureYears'] ?? null,
                'last_day' => $input['lastDay'] ?? null,
                'departure_reason' => $input['departureReason'] ?? null,
                'status' => Debrief::STATUS_DRAFT,
                'urgency' => Debrief::URGENCY_NORMAL,
                'owner_user_id' => $ctx->userId(),
            ]);

            $this->seedResponses($debrief);

            return $debrief;
        });

        // Cross-domain edge. Never a FK — the target lives in another plugin.
        app(EntityReferenceService::class)->link(
            $ctx->activeTenantType(),
            $ctx->activeTenantId(),
            DebriefRelation::DEBRIEF_SOURCE_TYPE,
            $debrief->id,
            DebriefRelation::STAFF_TARGET_TYPE,
            $employeeId,
            DebriefRelation::DEBRIEFS,
            $ctx->userId() !== '' ? $ctx->userId() : null,
        );

        $this->emit($ctx, $debrief, 'departure_debrief.opened',
            "A departure debrief was opened for {$debrief->employee_name}.");

        return $debrief->refresh();
    }

    /** Seed one response row per bank question, preserving presentation order. */
    public function seedResponses(Debrief $debrief): void
    {
        $questions = QuestionBank::questions(DebriefSettings::includeCandidFeedback());

        foreach ($questions as $i => $q) {
            DebriefResponse::create([
                'debrief_id' => $debrief->id,
                'category' => $q['category'],
                'question_key' => $q['key'],
                // Copied, not referenced: revising the bank later must not
                // rewrite the meaning of an interview already conducted.
                'question_text' => $q['text'],
                'question_source' => DebriefResponse::SOURCE_BANK,
                'sort_order' => $i,
            ]);
        }
    }

    /** Fire-and-forget activity. A feed failure must never fail the write. */
    public function emit(TenantContext $ctx, Debrief $debrief, string $eventType, string $summary, string $priority = 'normal'): void
    {
        try {
            event(new FeedEventRequested(
                tenantType: $ctx->activeTenantType(),
                tenantId: $ctx->activeTenantId(),
                actorType: $ctx->userId() !== '' ? 'user' : 'system',
                actorId: $ctx->userId() !== '' ? $ctx->userId() : TenantContext::SYSTEM_ACTOR,
                sourceType: self::SOURCE_TYPE,
                sourceId: $debrief->id,
                pluginNamespace: self::PLUGIN_NAMESPACE,
                eventType: $eventType,
                summary: $summary,
                priority: $priority,
            ));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
```

- [ ] **Step 4: Run the lifecycle test to verify it passes**

```bash
bash scripts/test-in-app.sh tests/Feature/Plugins/VbDepartureDebrief/DebriefLifecycleTest.php
```

Expected: PASS, all five cases.

- [ ] **Step 5: Wire the controllers and routes**

`src/Http/Controllers/StaffPickerController.php`:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Http\Controllers;

use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vctrs\Plugins\VbDepartureDebrief\Support\StaffLookup;

class StaffPickerController
{
    /**
     * Assignable = still ACTIVE. That is the whole point: a debrief can only
     * be opened before termination. Returns [] with available=false when
     * staff-hub is not installed, so the UI can say so plainly.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => 'sometimes|string|max:120',
            'limit' => 'sometimes|integer|min:1|max:200',
        ]);

        $ctx = app(TenantContext::class);

        return ApiResponse::success([
            'available' => StaffLookup::available(),
            'staff' => StaffLookup::listAssignable(
                $ctx->activeTenantType(),
                $ctx->activeTenantId(),
                $validated['search'] ?? null,
                (int) ($validated['limit'] ?? 100),
            ),
        ]);
    }
}
```

Replace `src/Http/Controllers/DebriefController.php` with the real implementation:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Http\Controllers;

use App\Rbac\PermissionResolver;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Models\DebriefResponse;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefService;
use Vctrs\Plugins\VbDepartureDebrief\Support\StaffLookup;

class DebriefController
{
    public function __construct(private readonly DebriefService $service) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'sometimes|string|in:draft,in_progress,completed,cancelled',
            'limit' => 'sometimes|integer|min:1|max:100',
            'offset' => 'sometimes|integer|min:0',
        ]);

        $debriefs = Debrief::query()
            ->when(isset($validated['status']), fn ($q) => $q->where('status', $validated['status']))
            ->whereNull('deleted_at')
            ->orderByRaw('CASE WHEN urgency = ? THEN 0 ELSE 1 END', [Debrief::URGENCY_URGENT])
            ->orderByRaw('last_day IS NULL, last_day ASC')
            ->limit((int) ($validated['limit'] ?? 50))
            ->offset((int) ($validated['offset'] ?? 0))
            ->get()
            ->map(fn (Debrief $d) => $d->only(Debrief::SAFE_FIELDS))
            ->all();

        return ApiResponse::success(['debriefs' => $debriefs]);
    }

    public function show(string $id): JsonResponse
    {
        $ctx = app(TenantContext::class);

        $debrief = Debrief::query()->whereNull('deleted_at')->find($id);
        if ($debrief === null) {
            return ApiResponse::error('Debrief not found', 404);
        }

        $responses = DebriefResponse::query()
            ->where('debrief_id', $debrief->id)
            ->orderBy('sort_order')
            ->get()
            ->map(fn (DebriefResponse $r) => $r->only(DebriefResponse::SAFE_FIELDS))
            ->all();

        // PII gate: the SERVER decides. Import App\Rbac\PermissionResolver and
        // read TenantContext::permissions() — this is NOT $user->can().
        // Returns null once the employee is terminated; the snapshot carries on.
        $workEmail = null;
        if (app(PermissionResolver::class)->grants($ctx->permissions(), 'staff.pii.view.rooftop')) {
            $staff = StaffLookup::lookup(
                $ctx->activeTenantType(),
                $ctx->activeTenantId(),
                $debrief->employee_id,
                includePii: true,
            );
            $email = $staff['work_email'] ?? null;
            $workEmail = is_string($email) ? $email : null;
        }

        return ApiResponse::success([
            'debrief' => $debrief->only(Debrief::SAFE_FIELDS),
            'responses' => $responses,
            'workEmail' => $workEmail,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employeeId' => 'required|uuid',
            'lastDay' => 'sometimes|nullable|date',
            'tenureYears' => 'sometimes|nullable|numeric|min:0|max:99.9',
            'departureReason' => 'sometimes|nullable|string|in:voluntary,involuntary,retirement,other',
        ]);

        try {
            $debrief = $this->service->open($validated, app(TenantContext::class));
        } catch (EmployeeNotResolvableException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }

        return ApiResponse::success(['debrief' => $debrief->only(Debrief::SAFE_FIELDS)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'lastDay' => 'sometimes|nullable|date',
            'tenureYears' => 'sometimes|nullable|numeric|min:0|max:99.9',
            'departureReason' => 'sometimes|nullable|string|in:voluntary,involuntary,retirement,other',
            'status' => 'sometimes|string|in:cancelled',
        ]);

        $debrief = Debrief::query()->whereNull('deleted_at')->find($id);
        if ($debrief === null) {
            return ApiResponse::error('Debrief not found', 404);
        }

        $map = [
            'lastDay' => 'last_day',
            'tenureYears' => 'tenure_years',
            'departureReason' => 'departure_reason',
            'status' => 'status',
        ];
        foreach ($map as $in => $col) {
            if (array_key_exists($in, $validated)) {
                $debrief->{$col} = $validated[$in];
            }
        }
        $debrief->save();

        return ApiResponse::success(['debrief' => $debrief->refresh()->only(Debrief::SAFE_FIELDS)]);
    }
}
```

Route additions in `src/routes.php` (inside the existing group):

```php
        Route::post('/debriefs', [DebriefController::class, 'store'])
            ->middleware('can:vb-departure-debrief.debriefs.manage.rooftop')
            ->name('debriefs.store');

        Route::put('/debriefs/{id}', [DebriefController::class, 'update'])
            ->middleware('can:vb-departure-debrief.debriefs.manage.rooftop')
            ->where('id', '[0-9a-f-]+')
            ->name('debriefs.update');

        Route::get('/staff/assignable', [StaffPickerController::class, 'index'])
            ->middleware('can:vb-departure-debrief.debriefs.manage.rooftop')
            ->name('staff.assignable');
```

Add `use Vctrs\Plugins\VbDepartureDebrief\Http\Controllers\StaffPickerController;` to the top of `routes.php`.

- [ ] **Step 6: Run the FULL suite, prove the firewall, and commit**

```bash
bash scripts/test-in-app.sh
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
git add -A && git commit -m "feat: open a debrief with identity snapshot, seeded questions, and entity link"
```

---

## Task 6: Answer responses and complete the debrief

**Files:**
- Create: `src/Http/Controllers/ResponseController.php`
- Modify: `src/Services/DebriefService.php` (add `answer`, `addQuestion`, `complete`)
- Modify: `src/routes.php`
- Test: `tests/ResponsesTest.php`

**Interfaces:**
- Consumes: `DebriefService` (Task 5), `Debrief`/`DebriefResponse` (Task 2), and the exception namespace Task 5 established for `EmployeeNotResolvableException`.
- **Add `DebriefNotOpenException extends RuntimeException`** alongside Task 5's `EmployeeNotResolvableException`, in the same namespace/directory Task 5 chose. Never catch bare `RuntimeException` in a controller.
- Produces:
  - `DebriefService::answer(DebriefResponse $r, ?string $answer, TenantContext $ctx): DebriefResponse` — saves the answer and promotes `draft → in_progress` on the first non-empty one.
  - `DebriefService::addQuestion(Debrief $d, string $category, string $text, string $source): DebriefResponse` — appends an ad-hoc or accepted-AI question at the end of `sort_order`.
  - `DebriefService::complete(Debrief $d, string $summaryMarkdown, string $summarySource, TenantContext $ctx): Debrief`.

**First, close a naming trap the Task 2 review flagged.** `summary_source`'s only legal values are `ai_assisted` and `manual`, but `Debrief` has no constants for them — while `DebriefResponse::SOURCE_AI = 'ai'` exists for the *different* column `question_source`. An implementer reaching for the nearest available constant writes `'ai'` into `summary_source` and ships silently off-spec. Add to `src/Models/Debrief.php` before anything else in this task:

```php
    /** summary_source values. NOT DebriefResponse::SOURCE_* — that is question_source. */
    public const SUMMARY_SOURCE_AI_ASSISTED = 'ai_assisted';

    public const SUMMARY_SOURCE_MANUAL = 'manual';
```

and use them in `complete()`'s allowlist and in this task's tests instead of bare strings.

- [ ] **Step 1: Write the failing responses test**

`tests/ResponsesTest.php`:

```php
<?php

declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';
// tests/bootstrap.php maps the plugin namespace to src/ ONLY, so the
// Tests\Support namespace does NOT autoload (measured in Task 4).
require_once __DIR__.'/Support/FakeStaffDirectory.php';

use App\Events\FeedEventRequested;
use Illuminate\Support\Facades\Event;
use Vctrs\Plugins\StaffHub\StaffDirectory;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Models\DebriefResponse;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefService;
use Vctrs\Plugins\VbDepartureDebrief\Tests\Support\FakeStaffDirectory;

const RESP_EMP_ID = '55555555-5555-5555-5555-555555555555';

function openTestDebrief(): array
{
    $ctx = pluginBindTenant(pluginTestUser()->id);
    $debrief = app(DebriefService::class)->open([
        'employeeId' => RESP_EMP_ID,
        'lastDay' => now()->addDays(7)->toDateString(),
    ], $ctx);

    return [$debrief, $ctx];
}

// No pluginRunMigrations() here — test-in-app.sh pre-migrates COMMITTED and the
// in-transaction ALTER TABLE would deadlock the app_user connection (Task 2).
beforeEach(function () {
    app()->instance(StaffDirectory::class, new FakeStaffDirectory([[
        'id' => RESP_EMP_ID,
        'display_name' => 'Sam Okafor',
        'department_name' => 'Parts',
        'is_active' => true,
        'status' => 'active',
    ]]));
});

it('promotes draft to in_progress on the first real answer', function () {
    [$debrief, $ctx] = openTestDebrief();
    expect($debrief->status)->toBe(Debrief::STATUS_DRAFT);

    $response = DebriefResponse::where('debrief_id', $debrief->id)->orderBy('sort_order')->first();
    app(DebriefService::class)->answer($response, 'I ran the parts counter every morning.', $ctx);

    expect(Debrief::findOrFail($debrief->id)->status)->toBe(Debrief::STATUS_IN_PROGRESS);
    expect($response->refresh()->answer_text)->toBe('I ran the parts counter every morning.');
    expect($response->answered_at)->not->toBeNull();
    expect($response->answered_by_user_id)->toBe($ctx->userId());
});

it('does not promote on a blank or whitespace-only answer', function () {
    [$debrief, $ctx] = openTestDebrief();
    $response = DebriefResponse::where('debrief_id', $debrief->id)->orderBy('sort_order')->first();

    app(DebriefService::class)->answer($response, '   ', $ctx);

    expect(Debrief::findOrFail($debrief->id)->status)->toBe(Debrief::STATUS_DRAFT);
    expect($response->refresh()->answered_at)->toBeNull();
});

it('appends an ad-hoc question after every seeded question', function () {
    [$debrief] = openTestDebrief();
    $seeded = DebriefResponse::where('debrief_id', $debrief->id)->count();

    $added = app(DebriefService::class)->addQuestion(
        $debrief, 'Risks & Landmines', 'Who else knows the alarm code?', DebriefResponse::SOURCE_AI,
    );

    expect($added->sort_order)->toBe($seeded);
    expect($added->question_key)->toBeNull();
    expect($added->question_source)->toBe(DebriefResponse::SOURCE_AI);
    expect(DebriefResponse::where('debrief_id', $debrief->id)->count())->toBe($seeded + 1);
});

it('completes the debrief and stamps the summary source', function () {
    Event::fake([FeedEventRequested::class]);
    [$debrief, $ctx] = openTestDebrief();

    $completed = app(DebriefService::class)->complete(
        $debrief, '## Handover\n\nParts counter opens at 07:00.', 'ai_assisted', $ctx,
    );

    expect($completed->status)->toBe(Debrief::STATUS_COMPLETED);
    expect($completed->completed_at)->not->toBeNull();
    expect($completed->summary_source)->toBe('ai_assisted');
    expect($completed->summary_markdown)->toContain('Parts counter opens at 07:00.');

    Event::assertDispatched(FeedEventRequested::class, fn ($e) =>
        $e->eventType === 'departure_debrief.completed');
});

it('refuses to complete an already-completed debrief', function () {
    [$debrief, $ctx] = openTestDebrief();
    app(DebriefService::class)->complete($debrief, 'first', 'manual', $ctx);

    expect(fn () => app(DebriefService::class)->complete($debrief->refresh(), 'second', 'manual', $ctx))
        ->toThrow(\RuntimeException::class);
});
```

- [ ] **Step 2: Run it to verify it fails**

```bash
bash scripts/test-in-app.sh tests/Feature/Plugins/VbDepartureDebrief/ResponsesTest.php
```

Expected: FAIL — `Call to undefined method DebriefService::answer()`.

- [ ] **Step 3: Add the three service methods**

Append to `src/Services/DebriefService.php`:

```php
    /**
     * Save an answer. The first non-blank answer promotes the debrief out of
     * draft — a whitespace-only string is not an answer and must not promote.
     */
    public function answer(DebriefResponse $response, ?string $answer, TenantContext $ctx): DebriefResponse
    {
        $trimmed = $answer === null ? '' : trim($answer);
        $hasContent = $trimmed !== '';

        $response->answer_text = $hasContent ? $answer : null;
        $response->answered_at = $hasContent ? now() : null;
        $response->answered_by_user_id = $hasContent ? $ctx->userId() : null;
        $response->save();

        if ($hasContent) {
            $debrief = Debrief::find($response->debrief_id);
            if ($debrief !== null && $debrief->status === Debrief::STATUS_DRAFT) {
                $debrief->status = Debrief::STATUS_IN_PROGRESS;
                $debrief->save();
            }
        }

        return $response->refresh();
    }

    /**
     * Append an ad-hoc or accepted-AI question. question_key stays null —
     * only bank questions carry a stable key.
     */
    public function addQuestion(Debrief $debrief, string $category, string $text, string $source): DebriefResponse
    {
        $next = (int) DebriefResponse::query()
            ->where('debrief_id', $debrief->id)
            ->max('sort_order');

        $count = DebriefResponse::query()->where('debrief_id', $debrief->id)->count();

        return DebriefResponse::create([
            'debrief_id' => $debrief->id,
            'category' => $category,
            'question_key' => null,
            'question_text' => $text,
            'question_source' => $source,
            'sort_order' => $count === 0 ? 0 : $next + 1,
        ]);
    }

    /**
     * Finalise. The summary is always HR-approved text — an AI draft only
     * reaches here after a human has edited and accepted it, which is what
     * summary_source records.
     */
    public function complete(Debrief $debrief, string $summaryMarkdown, string $summarySource, TenantContext $ctx): Debrief
    {
        if (! $debrief->isOpen()) {
            // Narrow domain exception, NOT a bare RuntimeException. QueryException
            // extends PDOException extends RuntimeException, so a controller
            // catching RuntimeException would answer a DB fault with a 422
            // carrying raw SQL. Mirrors EmployeeNotResolvableException (Task 5).
            throw new DebriefNotOpenException('Only an open debrief can be completed.');
        }

        $debrief->status = Debrief::STATUS_COMPLETED;
        $debrief->completed_at = now();
        $debrief->summary_markdown = $summaryMarkdown;
        $debrief->summary_source = in_array($summarySource, ['ai_assisted', 'manual'], true)
            ? $summarySource
            : 'manual';
        $debrief->save();

        $this->emit($ctx, $debrief, 'departure_debrief.completed',
            "The departure debrief for {$debrief->employee_name} was completed.");

        return $debrief->refresh();
    }
```

- [ ] **Step 4: Run the responses test to verify it passes**

```bash
bash scripts/test-in-app.sh tests/Feature/Plugins/VbDepartureDebrief/ResponsesTest.php
```

Expected: PASS, all five cases.

- [ ] **Step 5: Write the response controller and routes**

`src/Http/Controllers/ResponseController.php`:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Http\Controllers;

use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vctrs\Plugins\VbDepartureDebrief\Exceptions\DebriefNotOpenException;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Models\DebriefResponse;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefService;
use Vctrs\Plugins\VbDepartureDebrief\Support\QuestionBank;

class ResponseController
{
    public function __construct(private readonly DebriefService $service) {}

    public function update(Request $request, string $id, string $responseId): JsonResponse
    {
        $validated = $request->validate([
            'answerText' => 'present|nullable|string|max:20000',
        ]);

        $response = DebriefResponse::query()
            ->where('debrief_id', $id)
            ->find($responseId);

        if ($response === null) {
            return ApiResponse::error('Response not found', 404);
        }

        $updated = $this->service->answer($response, $validated['answerText'], app(TenantContext::class));

        return ApiResponse::success(['response' => $updated->only(DebriefResponse::SAFE_FIELDS)]);
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'category' => ['required', 'string', 'in:'.implode(',', QuestionBank::categories())],
            'questionText' => 'required|string|max:2000',
            'questionSource' => 'sometimes|string|in:ai,manual',
        ]);

        $debrief = Debrief::query()->whereNull('deleted_at')->find($id);
        if ($debrief === null) {
            return ApiResponse::error('Debrief not found', 404);
        }

        $response = $this->service->addQuestion(
            $debrief,
            $validated['category'],
            $validated['questionText'],
            $validated['questionSource'] ?? DebriefResponse::SOURCE_MANUAL,
        );

        return ApiResponse::success(['response' => $response->only(DebriefResponse::SAFE_FIELDS)], 201);
    }

    public function complete(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'summaryMarkdown' => 'required|string|max:100000',
            'summarySource' => 'required|string|in:ai_assisted,manual',
        ]);

        $debrief = Debrief::query()->whereNull('deleted_at')->find($id);
        if ($debrief === null) {
            return ApiResponse::error('Debrief not found', 404);
        }

        try {
            $completed = $this->service->complete(
                $debrief,
                $validated['summaryMarkdown'],
                $validated['summarySource'],
                app(TenantContext::class),
            );
        } catch (DebriefNotOpenException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }

        return ApiResponse::success(['debrief' => $completed->only(Debrief::SAFE_FIELDS)]);
    }
}
```

Route additions in `src/routes.php`:

```php
        Route::put('/debriefs/{id}/responses/{responseId}', [ResponseController::class, 'update'])
            ->middleware('can:vb-departure-debrief.debriefs.manage.rooftop')
            ->where(['id' => '[0-9a-f-]+', 'responseId' => '[0-9a-f-]+'])
            ->name('responses.update');

        Route::post('/debriefs/{id}/responses', [ResponseController::class, 'store'])
            ->middleware('can:vb-departure-debrief.debriefs.manage.rooftop')
            ->where('id', '[0-9a-f-]+')
            ->name('responses.store');

        Route::post('/debriefs/{id}/complete', [ResponseController::class, 'complete'])
            ->middleware('can:vb-departure-debrief.debriefs.manage.rooftop')
            ->where('id', '[0-9a-f-]+')
            ->name('debriefs.complete');

        Route::get('/question-bank', function () {
            return \App\Support\ApiResponse::success([
                'categories' => QuestionBank::categories(),
                'questions' => QuestionBank::questions(
                    \Vctrs\Plugins\VbDepartureDebrief\Support\DebriefSettings::includeCandidFeedback(),
                ),
            ]);
        })
            ->middleware('can:vb-departure-debrief.debriefs.manage.rooftop')
            ->name('question-bank');
```

Add the `ResponseController` and `QuestionBank` imports at the top of `routes.php`.

- [ ] **Step 6: Run the FULL suite, prove the firewall, and commit**

```bash
bash scripts/test-in-app.sh
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
git add -A && git commit -m "feat: answer responses, ad-hoc questions, and debrief completion"
```

---

## Task 7: Export the finished debrief

Ships the artifact HR circulates. No Vault, no ObjectStore — that fork was deferred.

**Files:**
- Create: `src/Services/DebriefExporter.php`, `src/Http/Controllers/ExportController.php`
- Modify: `src/routes.php`
- Test: `tests/ExportTest.php`

**Interfaces:**
- Consumes: `Debrief`, `DebriefResponse` (Task 2).
- Produces: `DebriefExporter::toMarkdown(Debrief $d): string`, `DebriefExporter::toArray(Debrief $d): array`, `DebriefExporter::filename(Debrief $d, string $ext): string`.

- [ ] **Step 1: Write the failing export test**

`tests/ExportTest.php`:

```php
<?php

declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';
// tests/bootstrap.php maps the plugin namespace to src/ ONLY, so the
// Tests\Support namespace does NOT autoload (measured in Task 4).
require_once __DIR__.'/Support/FakeStaffDirectory.php';

use Vctrs\Plugins\StaffHub\StaffDirectory;
use Vctrs\Plugins\VbDepartureDebrief\Models\DebriefResponse;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefExporter;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefService;
use Vctrs\Plugins\VbDepartureDebrief\Tests\Support\FakeStaffDirectory;

const EXPORT_EMP_ID = '66666666-6666-6666-6666-666666666666';

// No pluginRunMigrations() here — test-in-app.sh pre-migrates COMMITTED and the
// in-transaction ALTER TABLE would deadlock the app_user connection (Task 2).
beforeEach(function () {
    app()->instance(StaffDirectory::class, new FakeStaffDirectory([[
        'id' => EXPORT_EMP_ID,
        'display_name' => 'Priya Nair',
        'title' => 'Finance Manager',
        'department_name' => 'Finance',
        'is_active' => true,
        'status' => 'active',
    ]]));
});

it('renders markdown carrying the snapshot, answers, and summary', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    $debrief = app(DebriefService::class)->open([
        'employeeId' => EXPORT_EMP_ID,
        'lastDay' => '2026-09-01',
        'tenureYears' => 6.0,
        'departureReason' => 'voluntary',
    ], $ctx);

    $first = DebriefResponse::where('debrief_id', $debrief->id)->orderBy('sort_order')->first();
    app(DebriefService::class)->answer($first, 'Month-end close is mine.', $ctx);
    app(DebriefService::class)->complete($debrief->refresh(), '## Handover\n\nClose the month.', 'manual', $ctx);

    $md = app(DebriefExporter::class)->toMarkdown($debrief->refresh());

    expect($md)->toContain('Priya Nair');
    expect($md)->toContain('Finance Manager');
    expect($md)->toContain('2026-09-01');
    expect($md)->toContain('Month-end close is mine.');
    expect($md)->toContain('Close the month.');
    // Unanswered questions are marked, not silently dropped.
    expect($md)->toContain('_Not answered_');
    // Category headings are present.
    expect($md)->toContain('## Role Reality');
});

it('renders json with the same content', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    $debrief = app(DebriefService::class)->open([
        'employeeId' => EXPORT_EMP_ID,
        'lastDay' => '2026-09-01',
    ], $ctx);

    $data = app(DebriefExporter::class)->toArray($debrief->refresh());

    expect($data['employee']['name'])->toBe('Priya Nair');
    expect($data['responses'])->toBeArray()->not->toBeEmpty();
    expect($data['responses'][0])->toHaveKeys(['category', 'question', 'answer', 'source']);
});

it('builds a safe filename from the employee name', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    $debrief = app(DebriefService::class)->open([
        'employeeId' => EXPORT_EMP_ID,
        'lastDay' => '2026-09-01',
    ], $ctx);

    $name = app(DebriefExporter::class)->filename($debrief, 'md');
    expect($name)->toMatch('/^departure-debrief-priya-nair-[0-9a-f]{8}\.md$/');
});
```

- [ ] **Step 2: Run it to verify it fails**

```bash
bash scripts/test-in-app.sh tests/Feature/Plugins/VbDepartureDebrief/ExportTest.php
```

Expected: FAIL — class `DebriefExporter` not found.

- [ ] **Step 3: Write the exporter**

`src/Services/DebriefExporter.php`:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Services;

use Illuminate\Support\Str;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Models\DebriefResponse;

/**
 * Renders a finished debrief to bytes. Pure: no HTTP, no storage, no Vault.
 *
 * Everything comes from the plugin's own tables — in particular the employee
 * identity SNAPSHOT, because by export time the employee is usually
 * terminated and StaffDirectory can no longer resolve them.
 */
class DebriefExporter
{
    public function toMarkdown(Debrief $debrief): string
    {
        $lines = [];
        $lines[] = "# Departure Debrief — {$debrief->employee_name}";
        $lines[] = '';
        $lines[] = '| Field | Value |';
        $lines[] = '| --- | --- |';
        $lines[] = '| Employee | '.$this->cell($debrief->employee_name).' |';
        $lines[] = '| Employee number | '.$this->cell($debrief->employee_number).' |';
        $lines[] = '| Title | '.$this->cell($debrief->employee_title).' |';
        $lines[] = '| Department | '.$this->cell($debrief->employee_department_name).' |';
        $lines[] = '| Tenure (years) | '.$this->cell($debrief->tenure_years).' |';
        $lines[] = '| Last day | '.$this->cell($debrief->last_day?->toDateString()).' |';
        $lines[] = '| Departure reason | '.$this->cell($debrief->departure_reason).' |';
        $lines[] = '| Status | '.$this->cell($debrief->status).' |';
        $lines[] = '| Completed | '.$this->cell($debrief->completed_at?->toDateTimeString()).' |';
        $lines[] = '';

        if (is_string($debrief->summary_markdown) && trim($debrief->summary_markdown) !== '') {
            $lines[] = '## Summary';
            $lines[] = '';
            $lines[] = $debrief->summary_markdown;
            $lines[] = '';
        }

        $currentCategory = null;
        foreach ($this->responses($debrief) as $response) {
            if ($response->category !== $currentCategory) {
                $currentCategory = $response->category;
                $lines[] = "## {$currentCategory}";
                $lines[] = '';
            }

            $lines[] = "### {$response->question_text}";
            $lines[] = '';
            $answer = is_string($response->answer_text) ? trim($response->answer_text) : '';
            $lines[] = $answer === '' ? '_Not answered_' : $answer;
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    /** @return array<string, mixed> */
    public function toArray(Debrief $debrief): array
    {
        return [
            'employee' => [
                'name' => $debrief->employee_name,
                'number' => $debrief->employee_number,
                'title' => $debrief->employee_title,
                'department' => $debrief->employee_department_name,
                'tenureYears' => $debrief->tenure_years,
            ],
            'debrief' => [
                'id' => $debrief->id,
                'lastDay' => $debrief->last_day?->toDateString(),
                'departureReason' => $debrief->departure_reason,
                'status' => $debrief->status,
                'urgency' => $debrief->urgency,
                'completedAt' => $debrief->completed_at?->toIso8601String(),
                'summaryMarkdown' => $debrief->summary_markdown,
                'summarySource' => $debrief->summary_source,
            ],
            'responses' => $this->responses($debrief)->map(fn (DebriefResponse $r): array => [
                'category' => $r->category,
                'question' => $r->question_text,
                'answer' => $r->answer_text,
                'source' => $r->question_source,
            ])->all(),
        ];
    }

    public function filename(Debrief $debrief, string $ext): string
    {
        $slug = Str::slug($debrief->employee_name) ?: 'employee';
        $short = substr(str_replace('-', '', (string) $debrief->id), 0, 8);

        return "departure-debrief-{$slug}-{$short}.{$ext}";
    }

    /** @return \Illuminate\Support\Collection<int, DebriefResponse> */
    private function responses(Debrief $debrief)
    {
        return DebriefResponse::query()
            ->where('debrief_id', $debrief->id)
            ->orderBy('sort_order')
            ->get();
    }

    /** Escape pipes so a free-text value cannot break the markdown table. */
    private function cell(mixed $value): string
    {
        $s = $value === null ? '—' : (string) $value;

        return str_replace(['|', "\n"], ['\\|', ' '], $s);
    }
}
```

- [ ] **Step 4: Run the export test to verify it passes**

```bash
bash scripts/test-in-app.sh tests/Feature/Plugins/VbDepartureDebrief/ExportTest.php
```

Expected: PASS, all three cases.

- [ ] **Step 5: Write the export controller and route**

`src/Http/Controllers/ExportController.php`:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Http\Controllers;

use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefExporter;

class ExportController
{
    public function __construct(private readonly DebriefExporter $exporter) {}

    /**
     * Server-rendered so the artifact is byte-identical regardless of UI
     * state. Gated on the separate export ability: this file concentrates the
     * tenant's tribal knowledge plus candid feedback about the employer.
     */
    public function show(Request $request, string $id): Response
    {
        $validated = $request->validate([
            'format' => 'sometimes|string|in:md,json',
        ]);
        $format = $validated['format'] ?? 'md';

        $debrief = Debrief::query()->whereNull('deleted_at')->find($id);
        if ($debrief === null) {
            return ApiResponse::error('Debrief not found', 404);
        }

        [$body, $contentType] = $format === 'json'
            ? [json_encode($this->exporter->toArray($debrief), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), 'application/json']
            : [$this->exporter->toMarkdown($debrief), 'text/markdown'];

        $filename = $this->exporter->filename($debrief, $format);

        return response((string) $body, 200, [
            'Content-Type' => $contentType.'; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ]);
    }
}
```

Route addition:

```php
        Route::get('/debriefs/{id}/export', [ExportController::class, 'show'])
            ->middleware('can:vb-departure-debrief.debriefs.export.rooftop')
            ->where('id', '[0-9a-f-]+')
            ->name('debriefs.export');
```

- [ ] **Step 6: Run the FULL suite, prove the firewall, and commit**

```bash
bash scripts/test-in-app.sh
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
git add -A && git commit -m "feat: server-rendered markdown and json debrief export"
```

---

## Task 8: The terminated-event listener

**Files:**
- Create: `src/Listeners/StaffHubEventListener.php`
- Modify: `src/Services/DebriefService.php` (add `escalate`)
- Modify: `src/VbDepartureDebriefServiceProvider.php` (register the listener)
- Test: `tests/TerminatedEventListenerTest.php`

**Interfaces:**
- Consumes: `Debrief`, `DebriefReminder`, `DebriefService`.
- Produces: `DebriefService::escalate(Debrief $d, int $threshold, string $reason, TenantContext $ctx): bool` — claims the ledger slot, fires `TaskRequested`, returns false when the slot was already claimed.

- [ ] **Step 1: Write the failing listener test**

`tests/TerminatedEventListenerTest.php`:

```php
<?php

declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';
// tests/bootstrap.php maps the plugin namespace to src/ ONLY, so the
// Tests\Support namespace does NOT autoload (measured in Task 4).
require_once __DIR__.'/Support/FakeStaffDirectory.php';

use App\Events\FeedEventRequested;
use App\Events\TaskRequested;
use Illuminate\Support\Facades\Event;
use Vctrs\Plugins\StaffHub\StaffDirectory;
use Vctrs\Plugins\VbDepartureDebrief\Listeners\StaffHubEventListener;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Models\DebriefReminder;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefService;
use Vctrs\Plugins\VbDepartureDebrief\Tests\Support\FakeStaffDirectory;

const TERM_EMP_ID = '77777777-7777-7777-7777-777777777777';

function terminatedEvent(string $tenantId, string $employeeId): FeedEventRequested
{
    return new FeedEventRequested(
        tenantType: 'rooftop',
        tenantId: $tenantId,
        actorType: 'user',
        actorId: '00000000-0000-0000-0000-0000000000aa',
        sourceType: 'staff-hub',
        sourceId: $employeeId,
        pluginNamespace: 'staff-hub',
        eventType: 'staff.employee.terminated',
        summary: 'Alex Vance has been marked as terminated.',
    );
}

// No pluginRunMigrations() here — test-in-app.sh pre-migrates COMMITTED and the
// in-transaction ALTER TABLE would deadlock the app_user connection (Task 2).
beforeEach(function () {
    app()->instance(StaffDirectory::class, new FakeStaffDirectory([[
        'id' => TERM_EMP_ID,
        'display_name' => 'Alex Vance',
        'department_name' => 'Sales',
        'is_active' => true,
        'status' => 'active',
    ]]));
});

it('flips an open debrief to urgent and fires a high-priority task', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    $debrief = app(DebriefService::class)->open([
        'employeeId' => TERM_EMP_ID,
        'lastDay' => now()->addDays(3)->toDateString(),
    ], $ctx);

    Event::fake([TaskRequested::class, FeedEventRequested::class]);
    app(StaffHubEventListener::class)->handle(terminatedEvent($ctx->activeTenantId(), TERM_EMP_ID));

    $reloaded = Debrief::findOrFail($debrief->id);
    expect($reloaded->urgency)->toBe(Debrief::URGENCY_URGENT);
    expect($reloaded->terminated_event_at)->not->toBeNull();

    Event::assertDispatched(TaskRequested::class, fn ($e) =>
        $e->priority === 'high' && $e->assignedTo === $ctx->userId());
    Event::assertDispatched(FeedEventRequested::class, fn ($e) =>
        $e->eventType === 'departure_debrief.escalated');
});

it('never creates a debrief for an employee with none', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);

    Event::fake([TaskRequested::class]);
    app(StaffHubEventListener::class)->handle(terminatedEvent($ctx->activeTenantId(), TERM_EMP_ID));

    expect(Debrief::count())->toBe(0);
    Event::assertNotDispatched(TaskRequested::class);
});

it('escalates exactly once even if the event is redelivered', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    app(DebriefService::class)->open([
        'employeeId' => TERM_EMP_ID,
        'lastDay' => now()->addDays(3)->toDateString(),
    ], $ctx);

    Event::fake([TaskRequested::class]);
    $listener = app(StaffHubEventListener::class);
    $listener->handle(terminatedEvent($ctx->activeTenantId(), TERM_EMP_ID));
    $listener->handle(terminatedEvent($ctx->activeTenantId(), TERM_EMP_ID));

    Event::assertDispatchedTimes(TaskRequested::class, 1);
    expect(DebriefReminder::where('threshold_days', DebriefReminder::THRESHOLD_TERMINATED)->count())->toBe(1);
});

it('ignores an already-completed debrief', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    $debrief = app(DebriefService::class)->open([
        'employeeId' => TERM_EMP_ID,
        'lastDay' => now()->addDays(3)->toDateString(),
    ], $ctx);
    app(DebriefService::class)->complete($debrief, 'done', 'manual', $ctx);

    Event::fake([TaskRequested::class]);
    app(StaffHubEventListener::class)->handle(terminatedEvent($ctx->activeTenantId(), TERM_EMP_ID));

    Event::assertNotDispatched(TaskRequested::class);
    expect(Debrief::findOrFail($debrief->id)->urgency)->toBe(Debrief::URGENCY_NORMAL);
});

it('ignores events from other plugins and other event types', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    app(DebriefService::class)->open([
        'employeeId' => TERM_EMP_ID,
        'lastDay' => now()->addDays(3)->toDateString(),
    ], $ctx);

    Event::fake([TaskRequested::class]);
    $listener = app(StaffHubEventListener::class);

    $hired = new FeedEventRequested(
        tenantType: 'rooftop', tenantId: $ctx->activeTenantId(),
        actorType: 'user', actorId: '00000000-0000-0000-0000-0000000000aa',
        sourceType: 'staff-hub', sourceId: TERM_EMP_ID,
        pluginNamespace: 'staff-hub', eventType: 'staff.employee.hired',
        summary: 'hired',
    );
    $listener->handle($hired);

    $otherPlugin = new FeedEventRequested(
        tenantType: 'rooftop', tenantId: $ctx->activeTenantId(),
        actorType: 'user', actorId: '00000000-0000-0000-0000-0000000000aa',
        sourceType: 'inventory-hub', sourceId: TERM_EMP_ID,
        pluginNamespace: 'inventory-hub', eventType: 'staff.employee.terminated',
        summary: 'not staff-hub',
    );
    $listener->handle($otherPlugin);

    Event::assertNotDispatched(TaskRequested::class);
});
```

- [ ] **Step 2: Run it to verify it fails**

```bash
bash scripts/test-in-app.sh tests/Feature/Plugins/VbDepartureDebrief/TerminatedEventListenerTest.php
```

Expected: FAIL — class `StaffHubEventListener` not found.

- [ ] **Step 3: Add `DebriefService::escalate()`**

Append to `src/Services/DebriefService.php`:

```php
    /**
     * Claim a ledger slot and fire the chase/escalation task.
     *
     * The ledger INSERT comes first and its unique index is the idempotency
     * guard — a duplicate-key violation means another run (or a redelivered
     * event) already handled this threshold, so we return false rather than
     * double-firing. Read-then-write would be racy; this is not.
     */
    public function escalate(Debrief $debrief, int $threshold, string $reason, TenantContext $ctx): bool
    {
        try {
            // Wrap the guarded INSERT in its own (possibly nested) transaction.
            // Postgres aborts the WHOLE transaction on a constraint violation
            // until it is rolled back, so a bare INSERT here would poison an
            // enclosing transaction (the request/test transaction, or Task 9's
            // sweep) the moment the unique index fires on a redelivery, and the
            // NEXT statement would fail 25P02. DB::transaction opens a SAVEPOINT
            // when already inside a transaction, so the 23505 rolls back to that
            // savepoint and the caller's transaction survives. Measured in Task 8.
            DB::transaction(function () use ($debrief, $threshold): void {
                DebriefReminder::create([
                    'debrief_id' => $debrief->id,
                    'threshold_days' => $threshold,
                    'fired_at' => now(),
                ]);
            });
        } catch (QueryException $e) {
            // 23505 = unique_violation: already fired for this threshold.
            if (($e->errorInfo[0] ?? null) === '23505') {
                return false;
            }
            throw $e;
        }

        $urgent = $threshold <= 1;

        event(new TaskRequested(
            pluginNamespace: self::PLUGIN_NAMESPACE,
            tenantType: $ctx->activeTenantType(),
            tenantId: $ctx->activeTenantId(),
            requestedBy: TenantContext::SYSTEM_ACTOR,
            title: "Departure debrief for {$debrief->employee_name}",
            description: $reason,
            priority: $urgent ? 'high' : 'normal',
            assignedTo: $debrief->owner_user_id,
            department: $debrief->employee_department_name,
            dueAt: $debrief->last_day?->toDateString(),
        ));

        return true;
    }
```

Add these imports to `DebriefService`:

```php
use App\Events\TaskRequested;
use Illuminate\Database\QueryException;
use Vctrs\Plugins\VbDepartureDebrief\Models\DebriefReminder;
```

- [ ] **Step 4: Write the listener**

`src/Listeners/StaffHubEventListener.php`:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Listeners;

use App\Events\FeedEventRequested;
use App\Support\SystemContext;
use App\Support\TenantContext;
use Throwable;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Models\DebriefReminder;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefService;

/**
 * staff-hub publishes employee lifecycle facts on the shared feed event.
 *
 * Only staff.employee.terminated is actionable here, and it ESCALATES an
 * already-open debrief — it is never the identity source. By the time this
 * fires, StaffDirectory::lookup() already filters the employee out
 * (is_active=false, status='terminated') and the payload carries only
 * sourceId plus a prose summary. So: no matching debrief means no-op. We
 * never create a record we could not name.
 */
final class StaffHubEventListener
{
    public function __construct(private readonly DebriefService $service) {}

    public function handle(FeedEventRequested $event): void
    {
        if ($event->sourceType !== 'staff-hub') {
            return;
        }

        try {
            match ($event->eventType) {
                'staff.employee.terminated' => $this->onTerminated($event),
                default => null,
            };
        } catch (Throwable $e) {
            // A listener failure must never break the originating staff-hub
            // write. The daily sweep still chases the debrief regardless.
            report($e);
        }
    }

    private function onTerminated(FeedEventRequested $event): void
    {
        SystemContext::runAsTenant($event->tenantType, $event->tenantId, function () use ($event): void {
            $debrief = Debrief::withoutTenantScope()
                ->where('tenant_type', $event->tenantType)
                ->where('tenant_id', $event->tenantId)
                ->whereNull('deleted_at')
                ->where('employee_id', $event->sourceId)
                ->whereIn('status', Debrief::OPEN_STATUSES)
                ->orderByDesc('created_at')
                ->first();

            if ($debrief === null) {
                return; // no open debrief for this employee — nothing to escalate
            }

            $ctx = new TenantContext(
                TenantContext::SYSTEM_ACTOR,
                $event->tenantType,
                $event->tenantId,
                $event->traceId,
            );

            $debrief->urgency = Debrief::URGENCY_URGENT;
            $debrief->terminated_event_at = now();
            $debrief->save();

            $fired = $this->service->escalate(
                $debrief,
                DebriefReminder::THRESHOLD_TERMINATED,
                "{$debrief->employee_name} has been terminated and their departure debrief is still open. Capture the remaining answers now.",
                $ctx,
            );

            if ($fired) {
                $this->service->emit(
                    $ctx,
                    $debrief,
                    'departure_debrief.escalated',
                    "The departure debrief for {$debrief->employee_name} was escalated: the employee has been terminated.",
                    'high',
                );
            }
        });
    }
}
```

- [ ] **Step 5: Register the listener**

In `src/VbDepartureDebriefServiceProvider.php`, add to `register()`:

```php
        Event::listen(FeedEventRequested::class, [StaffHubEventListener::class, 'handle']);
```

with imports:

```php
use App\Events\FeedEventRequested;
use Illuminate\Support\Facades\Event;
use Vctrs\Plugins\VbDepartureDebrief\Listeners\StaffHubEventListener;
```

- [ ] **Step 6: Run the listener test to verify it passes**

```bash
bash scripts/test-in-app.sh tests/Feature/Plugins/VbDepartureDebrief/TerminatedEventListenerTest.php
```

Expected: PASS, all five cases.

- [ ] **Step 7: Run the FULL suite, prove the firewall, and commit**

```bash
bash scripts/test-in-app.sh
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
git add -A && git commit -m "feat: escalate an open debrief when staff-hub reports termination"
```

---

## Task 9: The daily chase sweep

**Files:**
- Create: `src/Jobs/ChaseOpenDebriefsJob.php`
- Modify: `src/VbDepartureDebriefServiceProvider.php` (implement `ProvidesScheduledTasks`)
- Test: `tests/ChaseSweepTest.php`

**Interfaces:**
- Consumes: `DebriefService::escalate()` (Task 8), `DebriefSettings::thresholds()` / `::chaseEnabled()` (Task 4).
- Produces: `ChaseOpenDebriefsJob extends App\Plugins\Scheduling\PluginScheduledJob`, registered at key `vb-departure-debrief/chase-open-debriefs`, cron `0 7 * * *`, `perTenant: true`.

**Verified host contract — read this before writing the job.** `PluginScheduledJob` is an **abstract class, not an interface** (`vctrbase-php/app/Plugins/Scheduling/PluginScheduledJob.php`):

```php
abstract class PluginScheduledJob implements ShouldQueue
{
    public function __construct(
        public readonly ?string $tenantType = null,
        public readonly ?string $tenantId = null,
    ) {}

    public function handle(): void
    {
        if ($this->tenantType !== null && $this->tenantId !== null) {
            SystemContext::runAsTenant($this->tenantType, $this->tenantId, fn () => $this->run());
            return;
        }
        $this->run();
    }

    abstract protected function run(): void;
}
```

Three consequences that are easy to get wrong:
1. `extends`, never `implements`.
2. The constructor is **taken** — you cannot inject `DebriefService`. Resolve it with `app(DebriefService::class)` inside `run()`.
3. `handle()` **already** establishes the tenant frame. Do **not** wrap `run()` in another `SystemContext::runAsTenant` — the platform dispatches one instance per enabled tenant with `(tenantType, tenantId)` already set.

- [ ] **Step 1: Write the failing sweep test**

`tests/ChaseSweepTest.php`:

```php
<?php

declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';
// tests/bootstrap.php maps the plugin namespace to src/ ONLY, so the
// Tests\Support namespace does NOT autoload (measured in Task 4).
require_once __DIR__.'/Support/FakeStaffDirectory.php';

use App\Events\TaskRequested;
use Illuminate\Support\Facades\Event;
use Vctrs\Plugins\StaffHub\StaffDirectory;
use Vctrs\Plugins\VbDepartureDebrief\Jobs\ChaseOpenDebriefsJob;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Models\DebriefReminder;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefService;
use Vctrs\Plugins\VbDepartureDebrief\Tests\Support\FakeStaffDirectory;

const SWEEP_EMP_ID = '88888888-8888-8888-8888-888888888888';

function openDebriefDueIn(int $days, $ctx): Debrief
{
    return app(DebriefService::class)->open([
        'employeeId' => SWEEP_EMP_ID,
        'lastDay' => now()->addDays($days)->toDateString(),
    ], $ctx);
}

// No pluginRunMigrations() here — test-in-app.sh pre-migrates COMMITTED and the
// in-transaction ALTER TABLE would deadlock the app_user connection (Task 2).
beforeEach(function () {
    app()->instance(StaffDirectory::class, new FakeStaffDirectory([[
        'id' => SWEEP_EMP_ID,
        'display_name' => 'Jo Meyer',
        'department_name' => 'Service',
        'is_active' => true,
        'status' => 'active',
    ]]));
});

it('fires a chase task once the 14-day threshold is crossed', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    $debrief = openDebriefDueIn(14, $ctx);

    Event::fake([TaskRequested::class]);
    (new ChaseOpenDebriefsJob($ctx->activeTenantType(), $ctx->activeTenantId()))->handle();

    Event::assertDispatched(TaskRequested::class, fn ($e) =>
        $e->assignedTo === $debrief->owner_user_id
        && $e->department === 'Service'
        && $e->priority === 'normal');
});

it('is idempotent across repeated runs on the same day', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    openDebriefDueIn(14, $ctx);

    Event::fake([TaskRequested::class]);
    // A fresh instance each time: the platform re-dispatches, it does not reuse.
    foreach (range(1, 3) as $ignored) {
        (new ChaseOpenDebriefsJob($ctx->activeTenantType(), $ctx->activeTenantId()))->handle();
    }

    Event::assertDispatchedTimes(TaskRequested::class, 1);
});

it('fires every threshold already crossed, each exactly once', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    // Due tomorrow: 14, 7 and 1 have all been crossed.
    openDebriefDueIn(1, $ctx);

    Event::fake([TaskRequested::class]);
    (new ChaseOpenDebriefsJob($ctx->activeTenantType(), $ctx->activeTenantId()))->handle();

    Event::assertDispatchedTimes(TaskRequested::class, 3);
    expect(DebriefReminder::count())->toBe(3);
    expect(DebriefReminder::pluck('threshold_days')->sort()->values()->all())->toBe([1, 7, 14]);
});

it('marks the innermost threshold high priority', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    openDebriefDueIn(1, $ctx);

    Event::fake([TaskRequested::class]);
    (new ChaseOpenDebriefsJob($ctx->activeTenantType(), $ctx->activeTenantId()))->handle();

    Event::assertDispatched(TaskRequested::class, fn ($e) => $e->priority === 'high');
});

it('ignores completed, cancelled, and null-last_day debriefs', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);

    $completed = openDebriefDueIn(1, $ctx);
    app(DebriefService::class)->complete($completed, 'done', 'manual', $ctx);

    $cancelled = openDebriefDueIn(1, $ctx);
    $cancelled->status = Debrief::STATUS_CANCELLED;
    $cancelled->save();

    $noDate = app(DebriefService::class)->open(['employeeId' => SWEEP_EMP_ID], $ctx);
    expect($noDate->last_day)->toBeNull();

    Event::fake([TaskRequested::class]);
    (new ChaseOpenDebriefsJob($ctx->activeTenantType(), $ctx->activeTenantId()))->handle();

    Event::assertNotDispatched(TaskRequested::class);
});

it('does nothing at all when chasing is disabled', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    openDebriefDueIn(1, $ctx);

    // Bind a container-level PluginSettings double. In a job/unit test no install
    // registered this plugin's manifest with the PluginManager singleton, so
    // resolve() returns bare manifest defaults and a config()/PluginNamespace
    // override would never be read back. Overriding resolve() directly is the
    // real seam DebriefSettings reads. (Solved in Task 9.)
    app()->instance(PluginSettings::class, new class extends PluginSettings
    {
        public function resolve(string $slug): array
        {
            return ['chaseEnabled' => false];
        }
    });

    Event::fake([TaskRequested::class]);
    (new ChaseOpenDebriefsJob($ctx->activeTenantType(), $ctx->activeTenantId()))->handle();

    // No tasks AND no ledger rows: re-enabling later must not retro-fire.
    Event::assertNotDispatched(TaskRequested::class);
    expect(DebriefReminder::count())->toBe(0);
});
```

The final case is NOT skipped: Task 9 found the clean settings double shown above — a container-bound anonymous `PluginSettings` subclass overriding `resolve()`, which is the exact seam `DebriefSettings` reads. `config()`/`PluginNamespace` overrides do not work in a job/unit test because no install registered the manifest with the `PluginManager` singleton, so `resolve()` returns bare defaults.

- [ ] **Step 2: Run it to verify it fails**

```bash
bash scripts/test-in-app.sh tests/Feature/Plugins/VbDepartureDebrief/ChaseSweepTest.php
```

Expected: FAIL — class `ChaseOpenDebriefsJob` not found.

- [ ] **Step 3: Write the sweep job**

`src/Jobs/ChaseOpenDebriefsJob.php`:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Jobs;

use App\Plugins\Scheduling\PluginScheduledJob;
use App\Support\TenantContext;
use Throwable;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefService;
use Vctrs\Plugins\VbDepartureDebrief\Support\DebriefSettings;

/**
 * Daily per-tenant sweep that chases unfinished debriefs as the employee's
 * last day approaches.
 *
 * Hand-rolled rather than registered with the core ExpiringDatasetRegistry:
 * that contract offers 90/60/30/0-day thresholds (meaningless against a
 * two-week notice period), emits UNASSIGNED tasks (so it cannot route back to
 * the HR owner), does no status write-back, and emits no feed event.
 *
 * The parent's handle() already established the tenant frame via
 * SystemContext::runAsTenant, so run() must NOT wrap itself again. The parent
 * also owns the constructor, so DebriefService is resolved from the container
 * rather than injected.
 */
class ChaseOpenDebriefsJob extends PluginScheduledJob
{
    protected function run(): void
    {
        $tenantType = $this->tenantType;
        $tenantId = $this->tenantId;

        // perTenant => true, so a null pair means the platform dispatched this
        // as a global job. Nothing to sweep without a tenant.
        if ($tenantType === null || $tenantId === null) {
            return;
        }

        if (! DebriefSettings::chaseEnabled()) {
            // Return before reading or writing anything, so re-enabling later
            // does not retro-fire every threshold that elapsed while off.
            return;
        }

        $service = app(DebriefService::class);
        $thresholds = DebriefSettings::thresholds();
        $ctx = new TenantContext(TenantContext::SYSTEM_ACTOR, $tenantType, $tenantId, '');

        $debriefs = Debrief::withoutTenantScope()
            ->where('tenant_type', $tenantType)
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->whereIn('status', Debrief::OPEN_STATUSES)
            ->whereNotNull('last_day')
            ->get();

        foreach ($debriefs as $debrief) {
            try {
                $this->chase($service, $debrief, $thresholds, $ctx);
            } catch (Throwable $e) {
                // One bad row must not kill the rest of the tenant's sweep.
                report($e);
            }
        }
    }

    /** @param array<int, int> $thresholds */
    private function chase(DebriefService $service, Debrief $debrief, array $thresholds, TenantContext $ctx): void
    {
        $days = (int) now()->startOfDay()->diffInDays($debrief->last_day->startOfDay(), false);

        foreach ($thresholds as $threshold) {
            if ($days > $threshold) {
                continue;
            }

            $service->escalate(
                $debrief,
                $threshold,
                $days < 0
                    ? "{$debrief->employee_name}'s last day has passed and their departure debrief is still open."
                    : "{$debrief->employee_name} leaves in {$days} day(s) and their departure debrief is still open.",
                $ctx,
            );
        }
    }
}
```

Note `escalate()` already returns false on a claimed slot, so no extra idempotency logic belongs here. It also opens its own SAVEPOINT around the ledger INSERT (Task 8), so calling it in the per-debrief `try/catch` loop is safe even when a threshold was already fired — the unique-violation rolls back to the savepoint without poisoning the sweep.

- [ ] **Step 4: Register the scheduled task**

In `src/VbDepartureDebriefServiceProvider.php`, add `ProvidesScheduledTasks` to the `implements` list and add:

```php
    /**
     * @return array<int, array{key: string, cron: string, perTenant: bool, job: class-string<PluginScheduledJob>}>
     */
    public function scheduledTasks(): array
    {
        return [
            [
                'key' => 'vb-departure-debrief/chase-open-debriefs',
                'cron' => '0 7 * * *',
                'perTenant' => true,
                'job' => Jobs\ChaseOpenDebriefsJob::class,
            ],
        ];
    }
```

Use the fully-qualified `<slug>/<task>` key form in **both** the provider and `manifest.json` — vb-oem-cert drifted between the two and that is the bug to avoid.

- [ ] **Step 5: Run the sweep test to verify it passes**

```bash
bash scripts/test-in-app.sh tests/Feature/Plugins/VbDepartureDebrief/ChaseSweepTest.php
```

Expected: PASS (five passing, one skipped).

- [ ] **Step 6: Run the FULL suite, prove the firewall, and commit**

```bash
bash scripts/test-in-app.sh
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
git add -A && git commit -m "feat: daily per-tenant chase sweep with race-safe reminder ledger"
```

---

## Task 10: Widgets and HTTP gate coverage

**Files:**
- Modify: `manifest.json` and `plugin.spec.json` (**add** the `widgets` block — see below)
- Modify: `src/VbDepartureDebriefServiceProvider.php` (`widgets()`)
- Test: `tests/WidgetsTest.php`, `tests/HttpEndpointsTest.php`
- Modify: `tests/SignedInstallBootTest.php` (add the widget assertion)

**Owner decision, post-Task-1 review:** the `widgets` block was deliberately removed
from `manifest.json` and `plugin.spec.json` in Task 1, because declaring cards whose
resolvers return `[]` means "the card renders, then 404s". **This task adds both halves
together.** Re-add to `manifest.json`:

```json
  "widgets": [
    { "key": "vb-departure-debrief.openDebriefs", "title": "Open departure debriefs", "permission": "vb-departure-debrief.debriefs.read.rooftop" },
    { "key": "vb-departure-debrief.overdueDebriefs", "title": "Overdue departure debriefs", "permission": "vb-departure-debrief.debriefs.read.rooftop" },
    { "key": "vb-departure-debrief.recentCompletions", "title": "Recently completed debriefs", "permission": "vb-departure-debrief.debriefs.read.rooftop" }
  ],
```

and the matching **unprefixed-key** form to `plugin.spec.json` (the generator prepends
`<slug>.`):

```json
  "widgets": [
    { "key": "openDebriefs", "title": "Open departure debriefs", "type": "metric", "permission": "vb-departure-debrief.debriefs.read.rooftop" },
    { "key": "overdueDebriefs", "title": "Overdue departure debriefs", "type": "metric", "permission": "vb-departure-debrief.debriefs.read.rooftop" },
    { "key": "recentCompletions", "title": "Recently completed debriefs", "type": "list", "permission": "vb-departure-debrief.debriefs.read.rooftop" }
  ],
```

`tests/WidgetsTest.php`'s first case asserts manifest keys and resolver keys are the
same set — that test is what keeps the two halves from drifting apart again.

**Interfaces:**
- Consumes: `Debrief` (Task 2), the provider (Task 1).
- Produces: three widget resolvers keyed `vb-departure-debrief.openDebriefs`, `vb-departure-debrief.overdueDebriefs`, `vb-departure-debrief.recentCompletions`.

- [ ] **Step 1: Write the failing widgets test**

`tests/WidgetsTest.php`:

```php
<?php

declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';
// tests/bootstrap.php maps the plugin namespace to src/ ONLY, so the
// Tests\Support namespace does NOT autoload (measured in Task 4).
require_once __DIR__.'/Support/FakeStaffDirectory.php';

use App\Plugins\PluginManifest;
use Vctrs\Plugins\StaffHub\StaffDirectory;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Services\DebriefService;
use Vctrs\Plugins\VbDepartureDebrief\Tests\Support\FakeStaffDirectory;
use Vctrs\Plugins\VbDepartureDebrief\VbDepartureDebriefServiceProvider;

const WIDGET_EMP_ID = '99999999-9999-9999-9999-99999999aaaa';

function widgetProvider(): VbDepartureDebriefServiceProvider
{
    $manifest = json_decode(file_get_contents(pluginSrc().'/manifest.json'), true);

    return new VbDepartureDebriefServiceProvider(
        PluginManifest::fromArray($manifest),
        pluginSrc(),
    );
}

// No pluginRunMigrations() here — test-in-app.sh pre-migrates COMMITTED and the
// in-transaction ALTER TABLE would deadlock the app_user connection (Task 2).
beforeEach(function () {
    app()->instance(StaffDirectory::class, new FakeStaffDirectory([[
        'id' => WIDGET_EMP_ID,
        'display_name' => 'Robin Cole',
        'is_active' => true,
        'status' => 'active',
    ]]));
});

it('declares exactly the widget keys the manifest declares', function () {
    $manifest = json_decode(file_get_contents(pluginSrc().'/manifest.json'), true);
    $manifestKeys = array_column($manifest['widgets'], 'key');
    $resolverKeys = array_keys(widgetProvider()->widgets());

    sort($manifestKeys);
    sort($resolverKeys);

    // A key in one but not the other renders a dashboard card that then 404s.
    expect($resolverKeys)->toBe($manifestKeys);
});

it('counts open debriefs', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    app(DebriefService::class)->open(['employeeId' => WIDGET_EMP_ID, 'lastDay' => now()->addDays(5)->toDateString()], $ctx);
    $done = app(DebriefService::class)->open(['employeeId' => WIDGET_EMP_ID, 'lastDay' => now()->addDays(5)->toDateString()], $ctx);
    app(DebriefService::class)->complete($done, 'done', 'manual', $ctx);

    [$ability, $resolver] = widgetProvider()->widgets()['vb-departure-debrief.openDebriefs'];

    expect($ability)->toBe('vb-departure-debrief.debriefs.read.rooftop');
    $result = $resolver();
    expect($result['type'])->toBe('metric');
    expect($result['payload']['value'])->toBe(1);
});

it('counts only debriefs whose last day has passed as overdue', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    app(DebriefService::class)->open(['employeeId' => WIDGET_EMP_ID, 'lastDay' => now()->subDays(2)->toDateString()], $ctx);
    app(DebriefService::class)->open(['employeeId' => WIDGET_EMP_ID, 'lastDay' => now()->addDays(9)->toDateString()], $ctx);

    [, $resolver] = widgetProvider()->widgets()['vb-departure-debrief.overdueDebriefs'];
    expect($resolver()['payload']['value'])->toBe(1);
});

it('lists recent completions newest first', function () {
    $ctx = pluginBindTenant(pluginTestUser()->id);
    $a = app(DebriefService::class)->open(['employeeId' => WIDGET_EMP_ID, 'lastDay' => now()->toDateString()], $ctx);
    app(DebriefService::class)->complete($a, 'done', 'manual', $ctx);

    [, $resolver] = widgetProvider()->widgets()['vb-departure-debrief.recentCompletions'];
    $result = $resolver();

    expect($result['type'])->toBe('list');
    expect($result['payload']['rows'][0]['label'])->toBe('Robin Cole');
});
```

- [ ] **Step 2: Run it to verify it fails**

```bash
bash scripts/test-in-app.sh tests/Feature/Plugins/VbDepartureDebrief/WidgetsTest.php
```

Expected: FAIL — `widgets()` returns `[]`.

- [ ] **Step 3: Implement the widget resolvers**

Replace `widgets()` in `src/VbDepartureDebriefServiceProvider.php`:

```php
    /**
     * WIDGET CONTRACT: every key here must also appear in manifest.json
     * widgets[], and vice versa. Tenant context is resolved AT CALL TIME
     * inside each resolver, never captured at registration; BelongsToTenant
     * scopes each query, so there is never a hand-written tenant filter.
     */
    public function widgets(): array
    {
        return [
            'vb-departure-debrief.openDebriefs' => [
                'vb-departure-debrief.debriefs.read.rooftop',
                function (): array {
                    $count = Debrief::query()
                        ->whereNull('deleted_at')
                        ->whereIn('status', Debrief::OPEN_STATUSES)
                        ->count();

                    return [
                        'type' => 'metric',
                        'payload' => ['label' => 'Open departure debriefs', 'value' => $count],
                    ];
                },
            ],
            'vb-departure-debrief.overdueDebriefs' => [
                'vb-departure-debrief.debriefs.read.rooftop',
                function (): array {
                    $count = Debrief::query()
                        ->whereNull('deleted_at')
                        ->whereIn('status', Debrief::OPEN_STATUSES)
                        ->whereNotNull('last_day')
                        ->whereDate('last_day', '<', now()->toDateString())
                        ->count();

                    return [
                        'type' => 'metric',
                        'payload' => ['label' => 'Overdue departure debriefs', 'value' => $count],
                    ];
                },
            ],
            'vb-departure-debrief.recentCompletions' => [
                'vb-departure-debrief.debriefs.read.rooftop',
                function (): array {
                    $rows = Debrief::query()
                        ->whereNull('deleted_at')
                        ->where('status', Debrief::STATUS_COMPLETED)
                        ->orderByDesc('completed_at')
                        ->limit(5)
                        ->get()
                        ->map(fn (Debrief $d): array => [
                            // The SNAPSHOT is what makes this renderable at
                            // all — the employee is long gone from the seam.
                            'label' => $d->employee_name,
                            'sublabel' => $d->employee_department_name,
                            'value' => $d->completed_at?->toDateString() ?? '',
                        ])
                        ->all();

                    return [
                        'type' => 'list',
                        'payload' => ['label' => 'Recently completed debriefs', 'rows' => $rows],
                    ];
                },
            ],
        ];
    }
```

Add `use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;` to the provider.

- [ ] **Step 4: Write the HTTP gate coverage test**

`tests/HttpEndpointsTest.php` — one case per route asserting that a user WITHOUT the ability is refused and a user WITH it succeeds. Follow `vb-gratitude/tests/Feature/HttpEndpointsTest.php` for the exact helper used to mint a user with a given permission set, then cover:

| Route | Denied without | Allowed with |
|---|---|---|
| `GET /debriefs` | `debriefs.read.rooftop` | same |
| `GET /debriefs/{id}` | `debriefs.read.rooftop` | same |
| `POST /debriefs` | `debriefs.manage.rooftop` | same |
| `PUT /debriefs/{id}` | `debriefs.manage.rooftop` | same |
| `PUT /debriefs/{id}/responses/{rid}` | `debriefs.manage.rooftop` | same |
| `POST /debriefs/{id}/responses` | `debriefs.manage.rooftop` | same |
| `POST /debriefs/{id}/complete` | `debriefs.manage.rooftop` | same |
| `GET /debriefs/{id}/export` | `debriefs.export.rooftop` | same |
| `GET /staff/assignable` | `debriefs.manage.rooftop` | same |
| `GET /question-bank` | `debriefs.manage.rooftop` | same |

Additionally assert that a user holding only `debriefs.read.rooftop` is **refused** the export route — that separation is the whole reason export has its own ability.

Also assert the envelope on one success path: `$response->json('status') === 'success'` and `$response->json('traceId')` is present.

- [ ] **Step 5: Extend the boot test with the widget assertion**

Append to `tests/SignedInstallBootTest.php`, inside the existing test:

```php
    // PluginManager has no per-slug accessor. widgets() merges every enabled
    // plugin's resolvers into one full-key registry (verified Task 10).
    $widgets = app(PluginManager::class)->widgets();
    expect($widgets)->toHaveKeys([
        'vb-departure-debrief.openDebriefs',
        'vb-departure-debrief.overdueDebriefs',
        'vb-departure-debrief.recentCompletions',
    ]);
```

The accessor is `PluginManager::widgets()` (there is no per-slug `widgetsFor()` — verified Task 10).

- [ ] **Step 6: Run the FULL suite, prove the firewall, and commit**

```bash
bash scripts/test-in-app.sh
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
git add -A && git commit -m "feat: dashboard widgets and full HTTP permission-gate coverage"
```

---

## Task 11: The UI bundle

**Files:**
- Modify: `ui/entry.tsx`
- Create: `ui/views/DebriefList.tsx`, `ui/views/DebriefInterview.tsx`, `ui/views/DebriefSummary.tsx`, `ui/ai.ts`
- Modify: `ui/__tests__/entry.test.tsx`

**Interfaces:**
- Consumes: every route from Tasks 5–7.
- Produces: the built `dist/entry.js`.

- [ ] **Step 1: Write the AI client with bounded payloads**

`ui/ai.ts`:

```ts
import { apiClient } from './plugin-ui/client';

export type AiOutcome<T> =
  | { ok: true; value: T }
  | { ok: false; reason: 'not_configured' | 'too_long' | 'rate_limited' | 'upstream' | 'unknown'; message: string };

// The proxy rejects bodies over 200 KB with 413. Bound the prompt well under
// that so a long debrief degrades gracefully instead of erroring.
const MAX_PROMPT_CHARS = 120_000;
const MAX_ANSWER_CHARS = 4_000;

export function buildSummaryPrompt(
  rows: Array<{ category: string; question: string; answer: string | null }>,
): string | null {
  const parts: string[] = [];
  for (const row of rows) {
    const answer = (row.answer ?? '').trim();
    if (!answer) continue;
    parts.push(`## ${row.category}\nQ: ${row.question}\nA: ${answer.slice(0, MAX_ANSWER_CHARS)}`);
  }
  const prompt = parts.join('\n\n');
  if (!prompt) return null;
  // Refuse rather than send something the proxy will reject.
  return prompt.length > MAX_PROMPT_CHARS ? null : prompt;
}

export async function askAi(
  provider: string,
  system: string,
  user: string,
): Promise<AiOutcome<string>> {
  // The proxy has NO server-side default provider; an empty one is a 422.
  if (!provider) {
    return { ok: false, reason: 'not_configured', message: 'AI is not configured for this tenant.' };
  }

  try {
    const { data } = // Relative path on apiClient's '/api/v1' base -> resolves to
    // /api/v1/ai/proxy. A leading '/api/v1' here would DOUBLE-prefix to
    // /api/v1/api/v1/ai/proxy (404). Verified in Task 11.
    await apiClient.post('/ai/proxy', {
      provider,
      messages: [
        { role: 'system', content: system },
        { role: 'user', content: user },
      ],
    });
    return { ok: true, value: String(data?.data?.content ?? '') };
  } catch (e: any) {
    const status = e?.response?.status;
    if (status === 400 || status === 422) {
      return { ok: false, reason: 'not_configured', message: 'AI is not configured for this tenant.' };
    }
    if (status === 413) {
      return { ok: false, reason: 'too_long', message: 'This debrief is too long to summarise automatically.' };
    }
    if (status === 429) {
      return { ok: false, reason: 'rate_limited', message: 'AI is busy right now. Try again in a moment.' };
    }
    if (status === 502 || status === 504) {
      return { ok: false, reason: 'upstream', message: 'The AI provider did not respond. Try again.' };
    }
    return { ok: false, reason: 'unknown', message: 'AI assistance is unavailable.' };
  }
}
```

- [ ] **Step 2: Write the three views and the entry switch**

`ui/entry.tsx` — replace the Task 1 stub with this. The host contract is unchanged; the body becomes a view switch.

```tsx
import { createApiClient } from './plugin-ui/client';
import { DebriefList } from './views/DebriefList';
import { DebriefInterview } from './views/DebriefInterview';
import { DebriefSummary } from './views/DebriefSummary';

type Host = {
  React: typeof import('react');
  ReactDOM: typeof import('react-dom/client');
  ui: Record<string, any>;
};

type PluginModule = {
  mount(el: HTMLElement, host: Host, props: any): (() => void) | void;
};

export type View = 'list' | 'interview' | 'summary';

export type ViewProps = {
  R: typeof import('react');
  ui: Record<string, any>;
  api: ReturnType<typeof createApiClient>;
  debriefId: string | null;
  go: (view: View, debriefId?: string | null) => void;
};

// React is NEVER imported here — the host supplies it at mount. Importing it
// would bundle a second React instance and break hooks.
function App({ R, ui }: { R: typeof import('react'); ui: Record<string, any> }) {
  const [view, setView] = R.useState<View>('list');
  const [debriefId, setDebriefId] = R.useState<string | null>(null);

  const api = R.useMemo(() => createApiClient('/api/v1/vb-departure-debrief'), []);

  const go = R.useCallback((next: View, id: string | null = null) => {
    setDebriefId(id);
    setView(next);
  }, []);

  const props: ViewProps = { R, ui, api, debriefId, go };

  switch (view) {
    case 'interview':
      return R.createElement(DebriefInterview, props);
    case 'summary':
      return R.createElement(DebriefSummary, props);
    default:
      return R.createElement(DebriefList, props);
  }
}

const plugin: PluginModule = {
  mount(el, host) {
    const R = host.React;
    const root = host.ReactDOM.createRoot(el);
    root.render(
      R.createElement(
        'div',
        { 'data-testid': 'vb-departure-debrief-root' },
        R.createElement(App, { R, ui: host.ui ?? {} }),
      ),
    );
    return () => root.unmount();
  },
};

export default plugin;
```

Each view is a function component taking `ViewProps` and building elements with `props.R.createElement` — never JSX that would require an imported React. Take shadcn primitives off `ui` with a plain-DOM fallback so an older host cannot crash the bundle:

```tsx
const Card = ui.Card ?? 'div';
const Button = ui.Button ?? 'button';
```

The three views must:
- never `import` react;
- take primitives off `host.ui` (`Card`, `CardHeader`, `CardContent`, `CardTitle`, `Badge`, `Button`, `Input`, `Textarea`, `Select`), falling back to plain DOM elements when a primitive is absent so the bundle cannot crash on an older host;
- build its API client with `createApiClient('/api/v1/vb-departure-debrief')`;
- render an "AI is not configured for this tenant" inline notice — never a modal, never a blocking state — whenever `askAi` returns `ok: false`;
- hide both AI affordances entirely when the `aiEnabled` setting is false or `aiProvider` is empty.

`DebriefList.tsx` — table of debriefs with urgency badge, employee name, department, last day, status; an **Open a debrief** action that loads `/staff/assignable` into a searchable picker plus last-day, tenure, and reason inputs; and an empty state that says plainly when staff-hub is unavailable (`available: false` from the picker route).

`DebriefInterview.tsx` — grouped by category, one textarea per response, saving each on blur via `PUT /debriefs/{id}/responses/{rid}`. Includes the **Suggest more questions** affordance: calls `askAi`, renders each returned question with accept/dismiss, and POSTs accepted ones to `/debriefs/{id}/responses` with `questionSource: 'ai'`.

`DebriefSummary.tsx` — **Draft summary** button calling `buildSummaryPrompt` then `askAi`; the result lands in an editable textarea. Completing POSTs `/debriefs/{id}/complete` with `summarySource: 'ai_assisted'` when the text originated from AI (even if edited) and `'manual'` otherwise. Also offers the two export links.

- [ ] **Step 3: Extend the vitest suite**

Keep the Task 1 mount test and add cases for:
- `buildSummaryPrompt` returns `null` for an all-blank answer set;
- `buildSummaryPrompt` truncates an over-long single answer to `MAX_ANSWER_CHARS`;
- `buildSummaryPrompt` returns `null` when the assembled prompt would exceed `MAX_PROMPT_CHARS`;
- `askAi('')` resolves to `{ ok: false, reason: 'not_configured' }` **without issuing a request** (assert the axios mock was never called);
- a mocked 400 maps to `not_configured`, 413 to `too_long`, 429 to `rate_limited`, 504 to `upstream`.

- [ ] **Step 4: Build and test the bundle**

```bash
npm run test
npm run build
test -f dist/entry.js && echo "BUNDLE OK"
```

Expected: all vitest cases pass; `BUNDLE OK`.

Then confirm nothing external leaked into the bundle — react/react-dom must be the only externals:

```bash
grep -o 'from"[^"]*"' dist/entry.js | sort -u
```

Expected: only `react`, `react-dom`, `react-dom/client`. Any other bare import means axios or the client kit failed to inline and the plugin will fail to load on the host.

- [ ] **Step 5: Run the FULL suite, prove the firewall, and commit**

```bash
bash scripts/test-in-app.sh
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
git add -A && git commit -m "feat: list, interview, and summary views with optional AI assistance"
```

---

## Task 12: Full gate, docs, and handoff

**Files:**
- Create: `README.md` (full), `CHANGELOG.md`, `assets/icon.svg`
- Create: `docs/HANDOFF.md`
- Test: the whole suite

- [ ] **Step 1: Run the complete release gate**

```bash
cd /home/carmelo/Work/VCTRS/vctrbase-plugins/vb-departure-debrief
npm run test
npm run build
php tools/plugin-lint.php
bash scripts/test-in-app.sh
```

All four must pass. `plugin-lint.php` specifically checks that every migration containing `('tenant_id')` also contains `ENABLE ROW LEVEL SECURITY`, `FORCE ROW LEVEL SECURITY` (after stripping `NO FORCE`), `CREATE POLICY`, `tenant_isolation`, and `app.tenant_id`.

- [ ] **Step 2: Verify the packaged artifact**

```bash
bash scripts/build-zip.sh 0.1.0
unzip -l dist/vb-departure-debrief-0.1.0.zip | head -30
```

Expected: the archive root contains **only** `manifest.json`, `src/`, `database/`, and `dist/`. Anything else means `build-zip.sh`'s file filter disagrees with the `preg_match('#^(manifest\.json|src/|database/|dist/)#', $rel)` in `tests/bootstrap.php`'s `pluginZip()`, which would make the local digest diverge from the signed one.

- [ ] **Step 3: Write the README and CHANGELOG**

`README.md` sections, following `vb-gratitude/README.md`: Architecture (PHP / UI / Migrations / Trust), Development loop, Publishing, License. State explicitly: tables are prefixed `vb_departure_debrief_`; each migration reproduces fail-closed tenant RLS; React comes from the host at mount and is never bundled; **use CI's digest and signature, never a local build's**.

Add a **Design constraints** section capturing the two findings, because they are the first thing a future maintainer will otherwise rediscover the hard way:
1. A debrief must be opened while the employee is still active — `StaffDirectory::lookup()` filters `is_active AND status='active'`, so a terminated employee is unresolvable.
2. `SAFE_FIELDS` carries neither `hire_date` nor `termination_date`, so tenure and last day are HR-entered on our own record.

`CHANGELOG.md`: a single `## 0.1.0 — unreleased` entry listing the shipped surface.

- [ ] **Step 4: Write the handoff**

`docs/HANDOFF.md` covering:
- **What was built** — surface summary, per-task commit list (`git log --oneline`).
- **Firewall proof** — the `git -C vctrbase-php status --porcelain` output (empty) plus the core commit it was built against (`f7ad1f7`).
- **Gate results** — verbatim Pest / vitest / build / plugin-lint output, with counts.
- **Deferred items** — Vault archival (`VaultService::addDocument` needs `ObjectStore` bytes and a `keyResolver`); any `StaffDirectory` extension; promotion of `DebriefRelation::DEBRIEFS` into core `EntityRelation`.
- **First-consumer note** — this plugin is the first caller of `/api/v1/ai/proxy` anywhere in the tree.
- **Exact release steps the owner would run**, unexecuted:

```bash
# 1. Create the public repo and push the branch (owner action)
gh repo create VCTRSio/vb-departure-debrief --public
git remote add origin git@github.com:VCTRSio/vb-departure-debrief.git
git push -u origin feat/departure-debrief-v1

# 2. Merge to main after review
# 3. Set the signing secret
gh secret set PLUGIN_SIGNING_KEY -R VCTRSio/vb-departure-debrief \
  < ~/Work/VCTRS/.plugin-signing-keys/vctrs.privkey.b64

# 4. Tag to trigger the release workflow
git tag v0.1.0 && git push origin v0.1.0

# 5. Copy the artifact block CI prints in its job summary into
#    marketplace-repository/plugins/vb-departure-debrief/manifest.json
#    and open that PR by hand. NEVER use a locally computed digest —
#    CI ZIP bytes differ from local ZIP bytes.
```

- [ ] **Step 5: Final firewall proof and commit**

```bash
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
git add -A && git commit -m "docs: README, changelog, and release handoff"
git log --oneline
```

- [ ] **Step 6: STOP**

Do **not** merge, push, tag, publish, or submit to marketplace-repository. Report completion with the gate output and the handoff path, and wait for owner approval.

---

## Requirements Checklist

Every spec section maps to at least one task.

| Spec section | Task |
|---|---|
| §1.1 open-while-active resolution | 5 (`open()` rejects unresolvable), 8 (listener never creates) |
| §1.2 HR-entered tenure and last day | 2 (columns), 5 (validated input) |
| §1.3 mandatory identity snapshot | 2 (columns), 5 (snapshot test), 10 (widget renders from it) |
| §3 identity, repo shape, no composer.json | 1 |
| §4 three FORCE-RLS tables, `WITH CHECK` | 2 |
| §5.1 lifecycle | 5, 6 |
| §5.2 hand-rolled chase, `chaseEnabled` semantics | 9 |
| §5.3 terminated listener | 8 |
| §5.4 EntityReference linking | 4 (vocab), 5 (link + assertion) |
| §5.5 own feed events | 5 (opened/completed), 8 (escalated) |
| §6.1 slug-prefixed abilities and grants | 1 (manifest), 10 (gate coverage) |
| §6.2 routes and PII gate | 5, 6, 7, 10 |
| §6.3 export | 7 |
| §6.4 UI, AI enhancement-only, 400/413/429 handling | 11 |
| §6.5 settings | 1 (manifest), 4 (reader) |
| §6.6 widgets | 10 |
| §7 question bank | 4 |
| §8 out of scope (no Vault, no seam extension) | 12 (recorded as deferred) |
| §9 error handling matrix | 4 (StaffLookup guards), 8 (listener try/catch), 9 (per-row try/catch), 11 (AI states) |
| §10 testing and harness | 1 (harness), every task |
| §11 guardrails | every task's firewall step; 12 (halt) |

