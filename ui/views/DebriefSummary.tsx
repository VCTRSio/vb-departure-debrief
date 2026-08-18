import type { ViewProps } from '../entry';
import { apiGet } from '../plugin-ui/client';
import { askAi, buildSummaryPrompt } from '../ai';
import { aiIsAvailable, fetchAiSettings, type AiSettings } from '../aiSettings';

type ResponseRow = {
  id: string;
  category: string;
  question_text?: string | null;
  answer_text?: string | null;
};

type DebriefRow = {
  id: string;
  employee_name?: string | null;
  status?: string | null;
  summary_markdown?: string | null;
  summary_source?: string | null;
};

/**
 * The closing surface: optionally draft a summary with AI, edit it freely, then
 * complete the debrief. `summary_source` is 'ai_assisted' whenever the text came
 * from AI (even after edits), else 'manual'. Export links sit alongside.
 */
export function DebriefSummary({ R, ui, api, debriefId, go }: ViewProps) {
  const h = R.createElement;

  const Card = ui.Card ?? 'div';
  const CardHeader = ui.CardHeader ?? 'div';
  const CardContent = ui.CardContent ?? 'div';
  const CardTitle = ui.CardTitle ?? 'h3';
  const Button = ui.Button ?? 'button';
  const Textarea = ui.Textarea ?? 'textarea';

  const [debrief, setDebrief] = R.useState<DebriefRow | null>(null);
  const [responses, setResponses] = R.useState<ResponseRow[]>([]);
  const [loading, setLoading] = R.useState<boolean>(true);
  const [loadError, setLoadError] = R.useState<string | null>(null);

  const [summary, setSummary] = R.useState<string>('');
  // Sticky: once AI drafts the text, it stays 'ai' through subsequent edits.
  const [fromAi, setFromAi] = R.useState<boolean>(false);

  const [drafting, setDrafting] = R.useState<boolean>(false);
  const [aiNotice, setAiNotice] = R.useState<string | null>(null);

  const [completing, setCompleting] = R.useState<boolean>(false);
  const [completeError, setCompleteError] = R.useState<string | null>(null);
  const [completed, setCompleted] = R.useState<boolean>(false);

  const [ai, setAi] = R.useState<AiSettings>({ aiEnabled: false, aiProvider: '' });

  R.useEffect(() => {
    let alive = true;
    void fetchAiSettings().then((s) => {
      if (alive) setAi(s);
    });
    return () => {
      alive = false;
    };
  }, []);

  R.useEffect(() => {
    let alive = true;
    if (!debriefId) return;
    setLoading(true);
    setLoadError(null);
    void apiGet<{ debrief: DebriefRow; responses: ResponseRow[] }>(`/debriefs/${debriefId}`, api)
      .then((data) => {
        if (!alive) return;
        setDebrief(data.debrief ?? null);
        setResponses(data.responses ?? []);
        if (data.debrief?.summary_markdown) {
          setSummary(data.debrief.summary_markdown);
          setFromAi(data.debrief.summary_source === 'ai_assisted');
        }
        setCompleted((data.debrief?.status ?? '') === 'completed');
      })
      .catch(() => {
        if (alive) setLoadError('Could not load this debrief. Try again.');
      })
      .finally(() => {
        if (alive) setLoading(false);
      });
    return () => {
      alive = false;
    };
  }, [api, debriefId]);

  const draft = async () => {
    setDrafting(true);
    setAiNotice(null);
    const prompt = buildSummaryPrompt(
      responses.map((r) => ({ category: r.category, question: r.question_text ?? '', answer: r.answer_text ?? null })),
    );
    if (prompt === null) {
      setDrafting(false);
      setAiNotice('There are no answers to summarise yet, or the debrief is too long to summarise automatically.');
      return;
    }
    const system =
      'You are writing a concise, well-structured Markdown summary of a departure ' +
      'debrief (exit interview) for the HR record. Organise by theme, preserve ' +
      'concrete operational detail, and do not invent anything not present in the answers.';
    const outcome = await askAi(ai.aiProvider, system, prompt);
    setDrafting(false);
    if (!outcome.ok) {
      setAiNotice(outcome.message);
      return;
    }
    setSummary(outcome.value);
    setFromAi(true);
  };

  const complete = async () => {
    if (!summary.trim()) {
      setCompleteError('Write or draft a summary before completing.');
      return;
    }
    setCompleting(true);
    setCompleteError(null);
    try {
      await api.post(`/debriefs/${debriefId}/complete`, {
        summaryMarkdown: summary,
        summarySource: fromAi ? 'ai_assisted' : 'manual',
      });
      setCompleted(true);
    } catch (e: any) {
      const status = e?.response?.status;
      const msg = e?.response?.data?.error;
      setCompleteError(
        status === 422
          ? msg || 'This debrief can no longer be completed.'
          : 'Could not complete the debrief. Try again.',
      );
    } finally {
      setCompleting(false);
    }
  };

  const exportBase = `/api/v1/vb-departure-debrief/debriefs/${debriefId}/export`;

  if (loading) {
    return h(Card, { style: { padding: 16 } }, h('p', null, 'Loading debrief…'));
  }
  if (loadError) {
    return h(
      Card,
      { style: { padding: 16 } },
      h('p', { role: 'alert', style: { color: 'var(--destructive, #b91c1c)' } }, loadError),
      h(Button, { onClick: () => go('list') }, 'Back to list'),
    );
  }

  return h(
    Card,
    { style: { padding: 16 } },
    h(
      CardHeader,
      { style: { display: 'flex', flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', gap: 12 } },
      h(CardTitle, null, debrief?.employee_name ? `Summary · ${debrief.employee_name}` : 'Summary'),
      h(
        'div',
        { style: { display: 'flex', gap: 8 } },
        h(Button, { onClick: () => go('interview', debriefId) }, 'Back to answers'),
        h(Button, { onClick: () => go('list') }, 'All debriefs'),
      ),
    ),
    h(
      CardContent,
      { style: { display: 'flex', flexDirection: 'column', gap: 12 } },
      aiIsAvailable(ai)
        ? h(
            'div',
            { style: { display: 'flex', alignItems: 'center', gap: 12, flexWrap: 'wrap' } },
            h(Button, { onClick: draft, disabled: drafting }, drafting ? 'Drafting…' : 'Draft summary'),
            aiNotice ? h('span', { role: 'alert', style: { color: 'var(--muted-foreground, #6b7280)' } }, aiNotice) : null,
          )
        : null,
      h(Textarea, {
        value: summary,
        rows: 14,
        placeholder: 'Write the debrief summary, or draft one with AI and edit it here…',
        onChange: (e: any) => setSummary(e.target.value),
        style: { width: '100%', padding: 8, borderRadius: 6, border: '1px solid var(--border, #e5e7eb)', fontFamily: 'inherit' },
      }),
      completeError ? h('p', { role: 'alert', style: { color: 'var(--destructive, #b91c1c)', margin: 0 } }, completeError) : null,
      completed
        ? h('p', { style: { color: 'var(--success, #15803d)', margin: 0 } }, 'This debrief is complete.')
        : null,
      h(
        'div',
        { style: { display: 'flex', gap: 12, alignItems: 'center', flexWrap: 'wrap' } },
        h(
          Button,
          { onClick: complete, disabled: completing || completed },
          completing ? 'Completing…' : completed ? 'Completed' : 'Complete debrief',
        ),
        h('span', { style: { flex: 1 } }),
        h('a', { href: `${exportBase}?format=md`, style: linkStyle }, 'Export Markdown'),
        h('a', { href: `${exportBase}?format=json`, style: linkStyle }, 'Export JSON'),
      ),
    ),
  );
}

const linkStyle = { fontSize: 14, textDecoration: 'underline', color: 'var(--primary, #2563eb)' } as const;
