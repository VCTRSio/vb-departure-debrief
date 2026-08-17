# Departure Debrief

A structured, AI-assisted exit interview that captures a departing employee's tribal
knowledge before they leave. HR opens the debrief while the employee is still active;
a termination event escalates any unfinished debrief.

An **external** VCTRbase marketplace plugin (`vb-departure-debrief`) — it lives outside
the host repo and installs as a signed ZIP. It ships no `composer.json`: the host's
`RuntimeAutoloader` provides PSR-4 at runtime and `tests/bootstrap.php` provides it at
test time.

> **Status: 0.1.0, draft — under active development.** The scaffold (manifest, signing
> tooling, build, test harness) is in place; the domain model, services, and UI are not
> yet implemented. This README gets its full treatment once the feature work lands.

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

## Development loop

```bash
npm install
npm run test              # vitest
npm run build             # → dist/entry.js
php tools/plugin-lint.php # RLS + import-boundary gate
bash scripts/test-in-app.sh
```

`scripts/test-in-app.sh` runs the Pest suite inside the app container against a
throwaway `vctrbase-php` worktree pinned to core `f7ad1f7`, using a private test
database. It mounts this repo read-only at `/plugin-src`.

## Trust

Release artifacts are signed with the Ed25519 key `angusfox-ed25519-2026`.
Publish with the digest and signature **printed by release CI**, never a local build's.

## License

AGPL-3.0 — see [LICENSE](LICENSE).
