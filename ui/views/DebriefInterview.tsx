import type { ViewProps } from '../entry';
import { apiGet } from '../plugin-ui/client';
import { askAi } from '../ai';
import { aiIsAvailable, fetchAiSettings, type AiSettings } from '../aiSettings';

type ResponseRow = {
  id: string;
  category: string;
  question_text?: string | null;
  question_source?: string | null;
  answer_text?: string | null;
  sort_order?: number | null;
};

type DebriefRow = {
  id: string;
  employee_name?: string | null;
  employee_department_name?: string | null;
  status?: string | null;
};

type SaveState = 'idle' | 'saving' | 'saved' | 'error';

/**
 * The answering surface: bank + AI questions grouped by category, each saved on
 * blur. The "Suggest more questions" affordance is optional AI — it renders a
 * clean inline notice on any failure and never blocks a save.
 */
export function DebriefInterview({ R, ui, api, debriefId, go }: ViewProps) {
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
  const [saveStates, setSaveStates] = R.useState<Record<string, SaveState>>({});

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

  const load = R.useCallback(async () => {
    if (!debriefId) return;
    setLoading(true);
    setLoadError(null);
    try {
      const data = await apiGet<{ debrief: DebriefRow; responses: ResponseRow[] }>(`/debriefs/${debriefId}`, api);
      setDebrief(data.debrief ?? null);
      setResponses(data.responses ?? []);
    } catch {
      setLoadError('Could not load this debrief. Try again.');
    } finally {
      setLoading(false);
    }
  }, [api, debriefId]);

  R.useEffect(() => {
    void load();
  }, [load]);

  const saveAnswer = async (responseId: string, answerText: string) => {
    setSaveStates((m) => ({ ...m, [responseId]: 'saving' }));
    try {
      await api.put(`/debriefs/${debriefId}/responses/${responseId}`, { answerText });
      setResponses((rows) => rows.map((r) => (r.id === responseId ? { ...r, answer_text: answerText } : r)));
      setSaveStates((m) => ({ ...m, [responseId]: 'saved' }));
    } catch {
      setSaveStates((m) => ({ ...m, [responseId]: 'error' }));
    }
  };

  // Distinct categories, in the order responses present them — the canonical set
  // an AI-suggested question may be filed under (each came from the bank, so each
  // is guaranteed valid at POST time).
  const categories = R.useMemo(() => {
    const seen: string[] = [];
    for (const r of responses) {
      if (!seen.includes(r.category)) seen.push(r.category);
    }
    return seen;
  }, [responses]);

  const grouped = R.useMemo(() => {
    const map: Record<string, ResponseRow[]> = {};
    for (const r of responses) {
      (map[r.category] ??= []).push(r);
    }
    return map;
  }, [responses]);

  const onAccepted = (row: ResponseRow) => {
    setResponses((rows) => [...rows, row]);
  };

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

  const categoryBlocks = categories.map((cat) =>
    h(
      'section',
      { key: cat, style: { marginBottom: 20 } },
      h('h4', { style: { textTransform: 'capitalize', margin: '0 0 8px' } }, cat.replace(/_/g, ' ')),
      (grouped[cat] ?? []).map((r) =>
        h(
          'div',
          { key: r.id, style: { marginBottom: 12 } },
          h(
            'label',
            { style: { display: 'block', fontWeight: 600, marginBottom: 4, fontSize: 14 } },
            r.question_text ?? '',
            r.question_source === 'ai'
              ? h('span', { style: aiTagStyle }, 'AI')
              : null,
          ),
          h(Textarea, {
            defaultValue: r.answer_text ?? '',
            rows: 3,
            style: { width: '100%', padding: 8, borderRadius: 6, border: '1px solid var(--border, #e5e7eb)' },
            onBlur: (e: any) => {
              const next = e.target.value;
              if (next !== (r.answer_text ?? '')) void saveAnswer(r.id, next);
            },
          }),
          h('div', { style: { fontSize: 12, height: 16 } }, saveLabel(saveStates[r.id])),
        ),
      ),
    ),
  );

  return h(
    Card,
    { style: { padding: 16 } },
    h(
      CardHeader,
      { style: { display: 'flex', flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', gap: 12 } },
      h(
        CardTitle,
        null,
        debrief?.employee_name ? `Debrief · ${debrief.employee_name}` : 'Debrief',
      ),
      h(
        'div',
        { style: { display: 'flex', gap: 8 } },
        h(Button, { onClick: () => go('list') }, 'Back'),
        h(Button, { onClick: () => go('summary', debriefId) }, 'Continue to summary'),
      ),
    ),
    h(
      CardContent,
      null,
      categoryBlocks,
      aiIsAvailable(ai)
        ? h(SuggestMoreQuestions, {
            R,
            api,
            Button,
            debriefId: debriefId as string,
            provider: ai.aiProvider,
            categories,
            debrief,
            answered: responses,
            onAccepted,
          })
        : null,
    ),
  );
}

/** The optional AI affordance. Fully self-contained; degrades to an inline notice. */
function SuggestMoreQuestions({
  R,
  api,
  Button,
  debriefId,
  provider,
  categories,
  debrief,
  answered,
  onAccepted,
}: {
  R: ViewProps['R'];
  api: ViewProps['api'];
  Button: any;
  debriefId: string;
  provider: string;
  categories: string[];
  debrief: DebriefRow | null;
  answered: ResponseRow[];
  onAccepted: (row: ResponseRow) => void;
}) {
  const h = R.createElement;

  const [busy, setBusy] = R.useState<boolean>(false);
  const [notice, setNotice] = R.useState<string | null>(null);
  const [suggestions, setSuggestions] = R.useState<string[]>([]);
  const [category, setCategory] = R.useState<string>(categories[0] ?? '');

  R.useEffect(() => {
    if (!category && categories[0]) setCategory(categories[0]);
  }, [categories, category]);

  const suggest = async () => {
    setBusy(true);
    setNotice(null);
    setSuggestions([]);
    const system =
      'You are helping an HR lead run a departure debrief (exit interview). ' +
      'Suggest additional, specific follow-up questions that would capture the ' +
      "departing employee's tribal knowledge. Return ONE question per line, with " +
      'no numbering, bullets, or preamble.';
    const already = answered
      .map((r) => `- [${r.category}] ${r.question_text ?? ''}`)
      .join('\n');
    const user =
      `Employee: ${debrief?.employee_name ?? 'unknown'}\n` +
      `Department: ${debrief?.employee_department_name ?? 'unknown'}\n` +
      `Questions already on the debrief:\n${already}\n\n` +
      'Suggest up to 8 more questions.';

    const outcome = await askAi(provider, system, user);
    setBusy(false);

    if (!outcome.ok) {
      setNotice(outcome.message);
      return;
    }
    const parsed = outcome.value
      .split('\n')
      .map((line) => line.replace(/^\s*(?:[-*•]|\d+[.)])\s*/, '').trim())
      .filter((line) => line.length > 0)
      .slice(0, 8);
    if (parsed.length === 0) {
      setNotice('The AI did not return any usable questions. Try again.');
      return;
    }
    setSuggestions(parsed);
  };

  const dismiss = (idx: number) => {
    setSuggestions((s) => s.filter((_, i) => i !== idx));
  };

  const accept = async (idx: number, questionText: string) => {
    const cat = category || categories[0];
    if (!cat) {
      setNotice('No category is available to file this question under.');
      return;
    }
    try {
      const res = await api.post(`/debriefs/${debriefId}/responses`, {
        category: cat,
        questionText,
        questionSource: 'ai',
      });
      const row = res?.data?.data?.response;
      if (row) onAccepted(row as ResponseRow);
      dismiss(idx);
    } catch {
      setNotice('Could not add that question. Try again.');
    }
  };

  return h(
    'section',
    { style: { marginTop: 8, paddingTop: 16, borderTop: '1px solid var(--border, #e5e7eb)' } },
    h(
      'div',
      { style: { display: 'flex', alignItems: 'center', gap: 12, flexWrap: 'wrap' } },
      h(Button, { onClick: suggest, disabled: busy }, busy ? 'Thinking…' : 'Suggest more questions'),
      categories.length > 1
        ? h(
            'label',
            { style: { fontSize: 12 } },
            'File under: ',
            h(
              'select',
              { value: category, onChange: (e: any) => setCategory(e.target.value), style: { padding: '4px 6px', borderRadius: 6 } },
              categories.map((c) => h('option', { key: c, value: c }, c.replace(/_/g, ' '))),
            ),
          )
        : null,
    ),
    notice ? h('p', { role: 'alert', style: { color: 'var(--muted-foreground, #6b7280)', marginTop: 8 } }, notice) : null,
    suggestions.length > 0
      ? h(
          'ul',
          { style: { listStyle: 'none', padding: 0, marginTop: 12, display: 'flex', flexDirection: 'column', gap: 8 } },
          suggestions.map((q, i) =>
            h(
              'li',
              {
                key: `${i}-${q.slice(0, 24)}`,
                style: {
                  display: 'flex',
                  alignItems: 'center',
                  gap: 8,
                  padding: 8,
                  border: '1px solid var(--border, #e5e7eb)',
                  borderRadius: 6,
                },
              },
              h('span', { style: { flex: 1 } }, q),
              h(Button, { onClick: () => void accept(i, q) }, 'Accept'),
              h(Button, { onClick: () => dismiss(i) }, 'Dismiss'),
            ),
          ),
        )
      : null,
  );
}

function saveLabel(state: SaveState | undefined): string {
  switch (state) {
    case 'saving':
      return 'Saving…';
    case 'saved':
      return 'Saved';
    case 'error':
      return 'Could not save — edit and leave the field to retry.';
    default:
      return '';
  }
}

const aiTagStyle = {
  marginLeft: 6,
  fontSize: 10,
  fontWeight: 700,
  padding: '1px 4px',
  borderRadius: 4,
  background: 'var(--accent, #eef2ff)',
  color: 'var(--accent-foreground, #3730a3)',
  verticalAlign: 'middle',
} as const;
