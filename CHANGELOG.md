# Changelog

## 0.1.0 — unreleased

First release. Structured, AI-assisted exit interview for capturing tribal knowledge
before an employee departs.

### Data
- Three tenant tables (`vb_departure_debrief_debriefs`, `_responses`, `_reminders`), each
  with fail-closed FORCE row-level security and a `tenant_isolation` policy.
- Immutable identity snapshot on each debrief, so it survives the employee leaving the
  `StaffDirectory` seam.

### Workflow
- Open a debrief from an active-staff picker, with a captured identity snapshot, seeded
  baseline questions, and an `EntityReferenceService` link to the `staff.employee`.
- Answer seeded and ad-hoc questions; draft promotes to in-progress on the first real
  answer; complete with a handover summary (AI-assisted or manual, source recorded).
- Escalation: a `staff.employee.terminated` event flips an open debrief to urgent and
  fires a high-priority HR task — it never creates a debrief.
- Daily per-tenant chase sweep with a race-safe reminder ledger (thresholds configurable,
  default 14/7/1 days before the last day).
- Plain-download export (markdown + JSON) of a finished debrief, behind its own
  `debriefs.export` ability.

### AI
- Client-side question generation and summarisation via the host `POST /api/v1/ai/proxy`
  (BYOK). First consumer of the AI proxy in the tree.
- Read-gated `GET /config` exposes `{aiEnabled, aiProvider}` so non-admin managers get the
  AI affordances without the admin settings surface.

### Surface
- Session-authed client-fetch API under `api/v1/vb-departure-debrief`, every route behind
  a coarse `can:` gate; PII behind a server-side `staff.pii.view.rooftop` check.
- Three dashboard widgets (open / overdue / recent completions).
- Four abilities: `debriefs.read`, `debriefs.manage`, `debriefs.export`, `admin.manage`.

### Trust
- Signed with the Ed25519 key `angusfox-ed25519-2026`; ships a provider, so installs
  require a trusted marketplace signature.
