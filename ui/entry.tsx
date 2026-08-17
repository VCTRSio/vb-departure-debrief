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
