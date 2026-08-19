# `vb-departure-debrief` — Departure Debrief

A structured, AI-assisted exit interview that captures a departing employee's tribal
knowledge before they leave. HR opens the debrief while the employee is still active,
works through a baseline question bank (optionally AI-assisted), and completes it with a
handover summary; a `staff.employee.terminated` event escalates any debrief still open.

An **external** VCTRbase marketplace plugin — it lives outside the host repo and installs
as a signed ZIP. It ships no `composer.json`: the host's `RuntimeAutoloader` provides
PSR-4 at runtime and `tests/bootstrap.php` provides it at test time.

## Architecture

- **PHP** — `src/VbDepartureDebriefServiceProvider.php` implements
  `App\Plugins\Contracts\PluginModule`. Routes in `src/routes.php` (a session-authed
  client-fetch API under `api/v1/vb-departure-debrief`, each route behind a coarse `can:`
  gate); models in `src/Models/`; state transitions concentrated in
  `src/Services/DebriefService.php` (the only writer of `status`); namespace
  `Vctrs\Plugins\VbDepartureDebrief`.
- **UI** — `ui/entry.tsx` builds to a single ESM bundle at `dist/entry.js`. React comes
  from the host at mount; it is **never** bundled (a second React instance would break
  hooks). The bundle client-fetches its own API; it is not Inertia.
- **Migrations** — `database/migrations/`, three tables prefixed `vb_departure_debrief_`
  (`debriefs`, `responses`, `reminders`). Each migration reproduces **fail-closed tenant
  RLS**: `ENABLE` + `FORCE ROW LEVEL SECURITY`, a `tenant_isolation` policy keyed on
  `app.tenant_type`/`app.tenant_id` with an `app.bypass_rls` escape, and `OWNER TO
  postgres`. `php tools/plugin-lint.php` enforces this on every migration that carries a
  `tenant_id`.
- **Trust** — ships a `provider`, so the artifact must be signed by a trusted marketplace
  key to install. Release artifacts are signed with the Ed25519 key
  `angusfox-ed25519-2026`.

## Cross-plugin seams consumed

- `StaffDirectory::listAssignable` / `lookup($includePii)` (staff-hub) — the picker and
  the identity snapshot, funnelled through the single choke-point `src/Support/StaffLookup.php`.
- `FeedEventRequested` / `staff.employee.terminated` — escalation trigger
  (`src/Listeners/StaffHubEventListener.php`); it escalates an open debrief, it never
  creates one.
- `EntityReferenceService::link()` — links a debrief to its `staff.employee`.
- `TaskRequested` — HR task on escalation; `FeedEventRequested` — activity-feed events.
- `POST /api/v1/ai/proxy` (BYOK) — question generation and summarisation, called
  client-side from the UI bundle. **This plugin is the first caller of the AI proxy
  anywhere in the tree.**

## Design constraints

Two findings drove the design; a future maintainer would otherwise rediscover them the
hard way.

1. **A debrief must be opened while the employee is still active.**
   `StaffDirectory::lookup()` filters `is_active = true AND status = 'active'`, so the
   moment a termination event fires the departing employee is *unresolvable* through the
   sanctioned seam. The `terminated` event therefore **escalates** an already-open
   debrief; it is never the identity source. Opening captures an immutable identity
   snapshot on the row so the debrief survives the employee's disappearance from the seam.
2. **`SAFE_FIELDS` carries neither `hire_date` nor `termination_date`.** Tenure and last
   day cannot come from the staff seam; they are HR-entered on our own record.

## Layout

| Path | Contents |
| --- | --- |
| `manifest.json` | Host-facing manifest: abilities, nav, widgets, settings, jobs |
| `plugin.spec.json` | Generator source-of-truth that the manifest mirrors |
| `marketplace/manifest.json` | Marketplace submission block (artifact url/digest/signature) |
| `src/` | PHP, namespace root `Vctrs\Plugins\VbDepartureDebrief\` |
| `database/migrations/` | Plugin tables, prefixed `vb_departure_debrief_` |
| `ui/` | Single-file ESM bundle source; builds to `dist/entry.js` |
| `tools/` | Standalone signer, verifier, and safety-kit lint |
| `scripts/` | Deterministic ZIP builder and the containerised Pest harness |

## Development

```bash
npm install
npm run test              # vitest
npm run build             # → dist/entry.js
php tools/plugin-lint.php # RLS + import-boundary gate
bash scripts/test-in-app.sh
```

`scripts/test-in-app.sh` runs the Pest suite inside the app container against a throwaway
`vctrbase-php` worktree pinned to core `f7ad1f7`, using a private test database. It mounts
this repo read-only at `/plugin-src`. The pest step runs `docker compose run … --no-deps`
so it connects to the already-running shared `postgres` rather than recreating it —
without that flag, concurrent harness runs against the shared stack race into a dangling
network endpoint that downs postgres.

## Publishing

Tag `v<version>` to build, sign, and release via `.github/workflows/release.yml`. Copy the
`artifact` block that CI prints to the job summary into
`marketplace-repository/plugins/vb-departure-debrief/manifest.json`.

**Use CI's digest and signature, never a local build's.** Local ZIP bytes differ from CI
ZIP bytes, so locally computed values fail verification on every install.

## License

AGPL-3.0 — see [LICENSE](LICENSE).
