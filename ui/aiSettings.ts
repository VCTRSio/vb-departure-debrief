import { createApiClient } from './plugin-ui/client';

/**
 * The two manifest settings that gate the AI affordances. `aiEnabled` is the
 * tenant toggle; `aiProvider` is the enum the proxy REQUIRES (an empty provider
 * is a guaranteed 422, so an empty string here means "hide AI entirely").
 */
export type AiSettings = { aiEnabled: boolean; aiProvider: string };

// Mirrors DebriefSettings::aiProvider() server-side — anything outside this set
// normalises to '' (AI disabled), so a stale/invalid stored value hides AI too.
const PROVIDERS = ['openai', 'anthropic', 'openrouter', 'xai'];

// AI is off unless we can positively confirm it is on. Every failure path — a
// non-admin viewer (403), a network blip, a disabled plugin — resolves here and
// hides the affordances rather than surfacing a broken button.
const AI_OFF: AiSettings = { aiEnabled: false, aiProvider: '' };

// The AI flags come from the plugin's own read-gated `/config` route, under the
// /api/v1/vb-departure-debrief base (mirrors entry.tsx). It is gated on
// debriefs.read.rooftop, so a department_manager who lacks admin.manage — and
// thus 403s on the host's admin settings surface — can still learn whether the
// AI affordances should show.
const client = createApiClient('/api/v1/vb-departure-debrief');

/**
 * Best-effort read of the tenant's AI settings. Never throws: any failure yields
 * AI_OFF so the caller can simply hide the affordances. AI is strictly an
 * enhancement, so being conservative here can only ever suppress a button — it
 * can never block a save.
 */
export async function fetchAiSettings(): Promise<AiSettings> {
  try {
    // Flat shape under `data`: { aiEnabled, aiProvider } — the canonical
    // ApiResponse envelope, not the settings-descriptor `.value` shape.
    const { data } = await client.get('/config');
    const cfg = data?.data ?? {};

    // aiEnabled defaults true in the manifest; only an explicit false disables it.
    const aiEnabled = cfg?.aiEnabled !== false;

    const rawProvider = String(cfg?.aiProvider ?? '');
    const aiProvider = PROVIDERS.includes(rawProvider) ? rawProvider : '';

    return { aiEnabled: !!aiEnabled, aiProvider };
  } catch {
    return AI_OFF;
  }
}

/** True only when both gates are open: enabled AND a valid provider. */
export function aiIsAvailable(settings: AiSettings): boolean {
  return settings.aiEnabled && settings.aiProvider !== '';
}
