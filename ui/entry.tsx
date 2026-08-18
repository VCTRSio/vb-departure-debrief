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
