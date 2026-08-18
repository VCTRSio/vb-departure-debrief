// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import * as React from 'react';
import * as ReactDOM from 'react-dom/client';
import { act } from 'react';
import plugin from '../entry';
import { buildSummaryPrompt, askAi } from '../ai';
import { apiClient } from '../plugin-ui/client';

describe('vb-departure-debrief entry', () => {
  it('mounts into the supplied element and returns an unmount function', async () => {
    const el = document.createElement('div');
    document.body.appendChild(el);

    let unmount: (() => void) | void;
    await act(async () => {
      unmount = plugin.mount(el, { React, ReactDOM, ui: {} }, {});
    });

    expect(el.querySelector('[data-testid="vb-departure-debrief-root"]')).not.toBeNull();
    expect(typeof unmount).toBe('function');

    await act(async () => {
      (unmount as () => void)();
    });
    expect(el.innerHTML).toBe('');
  });
});

describe('buildSummaryPrompt', () => {
  it('returns null when every answer is blank', () => {
    const prompt = buildSummaryPrompt([
      { category: 'process', question: 'Q1', answer: '' },
      { category: 'process', question: 'Q2', answer: '   ' },
      { category: 'process', question: 'Q3', answer: null },
    ]);
    expect(prompt).toBeNull();
  });

  it('truncates an over-long single answer to MAX_ANSWER_CHARS (4000)', () => {
    const answer = 'x'.repeat(5000);
    const prompt = buildSummaryPrompt([{ category: 'process', question: 'Q', answer }]);
    expect(prompt).not.toBeNull();
    // Exactly 4000 x's survive; the 4001st does not.
    expect(prompt).toContain('x'.repeat(4000));
    expect(prompt).not.toContain('x'.repeat(4001));
  });

  it('returns null when the assembled prompt would exceed MAX_PROMPT_CHARS (120000)', () => {
    // 40 rows × ~4000-char answers ≈ 160k chars, over the 120k ceiling.
    const rows = Array.from({ length: 40 }, (_, i) => ({
      category: 'process',
      question: `Q${i}`,
      answer: 'y'.repeat(4000),
    }));
    expect(buildSummaryPrompt(rows)).toBeNull();
  });
});

describe('askAi', () => {
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('resolves to not_configured WITHOUT issuing a request for an empty provider', async () => {
    const post = vi.spyOn(apiClient, 'post');
    const outcome = await askAi('', 'sys', 'user');
    expect(outcome).toEqual({ ok: false, reason: 'not_configured', message: expect.any(String) });
    expect(post).not.toHaveBeenCalled();
  });

  it('returns the content on success and hits the /ai/proxy path (relative to the /api/v1 baseURL)', async () => {
    const post = vi.spyOn(apiClient, 'post').mockResolvedValue({ data: { data: { content: 'hello' } } } as any);
    const outcome = await askAi('anthropic', 'sys', 'user');
    expect(outcome).toEqual({ ok: true, value: 'hello' });
    // Pin the resolved proxy path so a double-prefix regression (/api/v1/api/v1/ai/proxy) fails here.
    expect(post).toHaveBeenCalledWith(
      '/ai/proxy',
      expect.objectContaining({
        provider: 'anthropic',
        messages: [
          { role: 'system', content: 'sys' },
          { role: 'user', content: 'user' },
        ],
      }),
    );
  });

  it.each([
    [400, 'not_configured'],
    [413, 'too_long'],
    [429, 'rate_limited'],
    [504, 'upstream'],
  ])('maps HTTP %i to reason %s', async (status, reason) => {
    vi.spyOn(apiClient, 'post').mockRejectedValue({ response: { status } });
    const outcome = await askAi('anthropic', 'sys', 'user');
    expect(outcome.ok).toBe(false);
    if (!outcome.ok) expect(outcome.reason).toBe(reason);
  });
});
