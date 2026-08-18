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
    const { data } = await apiClient.post('/api/v1/ai/proxy', {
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
