import type { ViewProps } from '../entry';
import { apiGet } from '../plugin-ui/client';

// SAFE_FIELDS projection of a debrief row (only the fields this view renders).
type DebriefRow = {
  id: string;
  employee_name?: string | null;
  employee_department_name?: string | null;
  last_day?: string | null;
  status?: string | null;
  urgency?: string | null;
};

// staff-hub seam projection (display_name / department_name / title / number).
type StaffRow = {
  id: string;
  display_name?: string | null;
  department_name?: string | null;
  title?: string | null;
  employee_number?: string | null;
};

const REASONS: Array<{ value: string; label: string }> = [
  { value: 'voluntary', label: 'Voluntary' },
  { value: 'involuntary', label: 'Involuntary' },
  { value: 'retirement', label: 'Retirement' },
  { value: 'other', label: 'Other' },
];

/**
 * The HR worklist: every open debrief, urgent first, plus the "Open a debrief"
 * flow that resolves an active employee off the staff-hub seam and POSTs a new
 * debrief. No AI here — this view never touches askAi.
 */
export function DebriefList({ R, ui, api, go }: ViewProps) {
  const h = R.createElement;

  const Card = ui.Card ?? 'div';
  const CardHeader = ui.CardHeader ?? 'div';
  const CardContent = ui.CardContent ?? 'div';
  const CardTitle = ui.CardTitle ?? 'h3';
  const Badge = ui.Badge ?? 'span';
  const Button = ui.Button ?? 'button';
  const Input = ui.Input ?? 'input';

  const [debriefs, setDebriefs] = R.useState<DebriefRow[]>([]);
  const [loading, setLoading] = R.useState<boolean>(true);
  const [loadError, setLoadError] = R.useState<string | null>(null);

  const [showForm, setShowForm] = R.useState<boolean>(false);

  const load = R.useCallback(async () => {
    setLoading(true);
    setLoadError(null);
    try {
      const data = await apiGet<{ debriefs: DebriefRow[] }>('/debriefs', api);
      setDebriefs(data.debriefs ?? []);
    } catch (e: any) {
      setLoadError('Could not load debriefs. Try again.');
    } finally {
      setLoading(false);
    }
  }, [api]);

  R.useEffect(() => {
    void load();
  }, [load]);

  const urgencyBadge = (urgency?: string | null) =>
    h(
      Badge,
      { 'data-urgency': urgency ?? 'normal', style: { textTransform: 'capitalize' } },
      urgency === 'urgent' ? 'Urgent' : 'Normal',
    );

  const rows = debriefs.map((d) =>
    h(
      'tr',
      {
        key: d.id,
        onClick: () => go('interview', d.id),
        style: { cursor: 'pointer', borderTop: '1px solid var(--border, #e5e7eb)' },
      },
      h('td', { style: cellStyle }, urgencyBadge(d.urgency)),
      h('td', { style: cellStyle }, d.employee_name ?? '—'),
      h('td', { style: cellStyle }, d.employee_department_name ?? '—'),
      h('td', { style: cellStyle }, d.last_day ?? '—'),
      h('td', { style: { ...cellStyle, textTransform: 'capitalize' } }, (d.status ?? '').replace('_', ' ') || '—'),
    ),
  );

  const table = h(
    'table',
    { style: { width: '100%', borderCollapse: 'collapse', fontSize: 14 } },
    h(
      'thead',
      null,
      h(
        'tr',
        { style: { textAlign: 'left' } },
        h('th', { style: headStyle }, 'Urgency'),
        h('th', { style: headStyle }, 'Employee'),
        h('th', { style: headStyle }, 'Department'),
        h('th', { style: headStyle }, 'Last day'),
        h('th', { style: headStyle }, 'Status'),
      ),
    ),
    h('tbody', null, rows),
  );

  const body = loading
    ? h('p', { style: { color: 'var(--muted-foreground, #6b7280)' } }, 'Loading debriefs…')
    : loadError
      ? h('p', { role: 'alert', style: { color: 'var(--destructive, #b91c1c)' } }, loadError)
      : debriefs.length === 0
        ? h('p', { style: { color: 'var(--muted-foreground, #6b7280)' } }, 'No open debriefs yet. Open one to get started.')
        : table;

  return h(
    Card,
    { style: { padding: 16 } },
    h(
      CardHeader,
      { style: { display: 'flex', flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', gap: 12 } },
      h(CardTitle, null, 'Departure debriefs'),
      h(
        Button,
        { onClick: () => setShowForm((v: boolean) => !v) },
        showForm ? 'Close' : 'Open a debrief',
      ),
    ),
    h(
      CardContent,
      { style: { display: 'flex', flexDirection: 'column', gap: 16 } },
      showForm
        ? h(OpenDebriefForm, {
            R,
            api,
            Input,
            Button,
            onOpened: (id: string) => {
              setShowForm(false);
              go('interview', id);
            },
          })
        : null,
      body,
    ),
  );
}

/** The picker + inputs that POST /debriefs. Split out to keep its own state. */
function OpenDebriefForm({
  R,
  api,
  Input,
  Button,
  onOpened,
}: {
  R: ViewProps['R'];
  api: ViewProps['api'];
  Input: any;
  Button: any;
  onOpened: (id: string) => void;
}) {
  const h = R.createElement;

  const [search, setSearch] = R.useState<string>('');
  const [available, setAvailable] = R.useState<boolean>(true);
  const [staff, setStaff] = R.useState<StaffRow[]>([]);
  const [pickerLoading, setPickerLoading] = R.useState<boolean>(false);

  const [selected, setSelected] = R.useState<StaffRow | null>(null);
  const [lastDay, setLastDay] = R.useState<string>('');
  const [tenureYears, setTenureYears] = R.useState<string>('');
  const [reason, setReason] = R.useState<string>('');

  const [submitting, setSubmitting] = R.useState<boolean>(false);
  const [submitError, setSubmitError] = R.useState<string | null>(null);

  const loadStaff = R.useCallback(
    async (q: string) => {
      setPickerLoading(true);
      try {
        const data = await apiGet<{ available: boolean; staff: StaffRow[] }>(
          `/staff/assignable${q ? `?search=${encodeURIComponent(q)}` : ''}`,
          api,
        );
        setAvailable(data.available !== false);
        setStaff(data.staff ?? []);
      } catch {
        // A failed picker load is not fatal to the page; treat as unavailable.
        setAvailable(false);
        setStaff([]);
      } finally {
        setPickerLoading(false);
      }
    },
    [api],
  );

  R.useEffect(() => {
    void loadStaff('');
  }, [loadStaff]);

  // Debounce the search so each keystroke does not fire a request.
  R.useEffect(() => {
    const t = setTimeout(() => void loadStaff(search), 250);
    return () => clearTimeout(t);
  }, [search, loadStaff]);

  const submit = async () => {
    if (!selected) {
      setSubmitError('Choose an employee first.');
      return;
    }
    setSubmitting(true);
    setSubmitError(null);
    try {
      const res = await api.post('/debriefs', {
        employeeId: selected.id,
        lastDay: lastDay || null,
        tenureYears: tenureYears === '' ? null : Number(tenureYears),
        departureReason: reason || null,
      });
      const id = res?.data?.data?.debrief?.id;
      if (id) {
        onOpened(id);
      } else {
        setSubmitError('The debrief was created but could not be opened. Refresh the list.');
      }
    } catch (e: any) {
      const status = e?.response?.status;
      const msg = e?.response?.data?.error;
      setSubmitError(
        status === 422
          ? msg || 'That employee could not be resolved. They may already be inactive.'
          : 'Could not open the debrief. Try again.',
      );
    } finally {
      setSubmitting(false);
    }
  };

  if (!available) {
    return h(
      'div',
      { style: panelStyle, role: 'alert' },
      h(
        'p',
        { style: { margin: 0 } },
        'The staff directory is unavailable, so a debrief cannot be opened right now. Install or enable staff-hub and try again.',
      ),
    );
  }

  const staffList = h(
    'div',
    { style: { display: 'flex', flexDirection: 'column', gap: 4, maxHeight: 200, overflowY: 'auto' } },
    pickerLoading
      ? h('p', { style: { color: 'var(--muted-foreground, #6b7280)', margin: 0 } }, 'Searching…')
      : staff.length === 0
        ? h('p', { style: { color: 'var(--muted-foreground, #6b7280)', margin: 0 } }, 'No matching active staff.')
        : staff.map((s) =>
            h(
              'button',
              {
                key: s.id,
                type: 'button',
                onClick: () => setSelected(s),
                'aria-pressed': selected?.id === s.id,
                style: {
                  textAlign: 'left',
                  padding: '6px 8px',
                  borderRadius: 6,
                  border: '1px solid var(--border, #e5e7eb)',
                  background: selected?.id === s.id ? 'var(--accent, #eef2ff)' : 'transparent',
                  cursor: 'pointer',
                },
              },
              h('strong', null, s.display_name ?? 'Unnamed'),
              s.department_name ? h('span', { style: { color: 'var(--muted-foreground, #6b7280)' } }, ` · ${s.department_name}`) : null,
              s.title ? h('span', { style: { color: 'var(--muted-foreground, #6b7280)' } }, ` · ${s.title}`) : null,
            ),
          ),
  );

  return h(
    'div',
    { style: panelStyle },
    h('label', { style: labelStyle }, 'Find an employee'),
    h(Input, {
      value: search,
      placeholder: 'Search active staff…',
      onChange: (e: any) => setSearch(e.target.value),
      style: inputStyle,
    }),
    staffList,
    selected
      ? h(
          'p',
          { style: { margin: '4px 0', fontSize: 13 } },
          'Selected: ',
          h('strong', null, selected.display_name ?? selected.id),
        )
      : null,
    h(
      'div',
      { style: { display: 'grid', gridTemplateColumns: '1fr 1fr 1fr', gap: 8 } },
      h(
        'div',
        null,
        h('label', { style: labelStyle }, 'Last day'),
        h(Input, { type: 'date', value: lastDay, onChange: (e: any) => setLastDay(e.target.value), style: inputStyle }),
      ),
      h(
        'div',
        null,
        h('label', { style: labelStyle }, 'Tenure (years)'),
        h(Input, {
          type: 'number',
          min: '0',
          step: '0.1',
          value: tenureYears,
          onChange: (e: any) => setTenureYears(e.target.value),
          style: inputStyle,
        }),
      ),
      h(
        'div',
        null,
        h('label', { style: labelStyle }, 'Departure reason'),
        h(
          'select',
          { value: reason, onChange: (e: any) => setReason(e.target.value), style: inputStyle },
          h('option', { value: '' }, '—'),
          REASONS.map((r) => h('option', { key: r.value, value: r.value }, r.label)),
        ),
      ),
    ),
    submitError ? h('p', { role: 'alert', style: { color: 'var(--destructive, #b91c1c)', margin: '4px 0' } }, submitError) : null,
    h(
      'div',
      null,
      h(
        Button,
        { onClick: submit, disabled: submitting || !selected },
        submitting ? 'Opening…' : 'Open debrief',
      ),
    ),
  );
}

const cellStyle = { padding: '8px 6px' } as const;
const headStyle = { padding: '6px', borderBottom: '2px solid var(--border, #e5e7eb)', fontWeight: 600 } as const;
const panelStyle = {
  display: 'flex',
  flexDirection: 'column',
  gap: 8,
  padding: 12,
  border: '1px solid var(--border, #e5e7eb)',
  borderRadius: 8,
} as const;
const labelStyle = { fontSize: 12, fontWeight: 600, display: 'block', marginBottom: 2 } as const;
const inputStyle = { width: '100%', padding: '6px 8px', borderRadius: 6, border: '1px solid var(--border, #e5e7eb)' } as const;
