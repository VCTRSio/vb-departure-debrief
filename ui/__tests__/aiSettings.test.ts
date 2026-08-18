import { afterEach, describe, expect, it, vi } from 'vitest';

// The module captures its client at import time via createApiClient, so the mock
// must be in place before ../aiSettings is imported. Both vi.mock and vi.hoisted
// lift above the static imports below; using vi.hoisted for `get` avoids the
// "cannot access before initialization" TDZ error a plain const would hit when
// the hoisted mock factory runs during import.
const { get } = vi.hoisted(() => ({ get: vi.fn() }));
vi.mock('../plugin-ui/client', () => ({ createApiClient: () => ({ get }) }));

import { fetchAiSettings } from '../aiSettings';

// AI_OFF is module-private; assert its literal value here.
const AI_OFF = { aiEnabled: false, aiProvider: '' };

describe('fetchAiSettings', () => {
  afterEach(() => {
    vi.restoreAllMocks();
    get.mockReset();
  });

  it('returns the flags from a successful /config read and hits the /config path', async () => {
    get.mockResolvedValue({ data: { data: { aiEnabled: true, aiProvider: 'anthropic' } } });

    const settings = await fetchAiSettings();

    expect(settings).toEqual({ aiEnabled: true, aiProvider: 'anthropic' });
    // Pin the path so a base/prefix regression fails here.
    expect(get).toHaveBeenCalledWith('/config');
  });

  it('normalises an unknown provider to an empty string', async () => {
    get.mockResolvedValue({ data: { data: { aiEnabled: true, aiProvider: 'grok' } } });

    const settings = await fetchAiSettings();

    expect(settings).toEqual({ aiEnabled: true, aiProvider: '' });
  });

  it('resolves to AI_OFF when the GET rejects (e.g. a 403) — never throws', async () => {
    get.mockRejectedValue({ response: { status: 403 } });

    const settings = await fetchAiSettings();

    expect(settings).toEqual(AI_OFF);
    expect(settings).toEqual({ aiEnabled: false, aiProvider: '' });
  });
});
