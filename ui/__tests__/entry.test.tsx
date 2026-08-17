// @vitest-environment jsdom
import { describe, expect, it } from 'vitest';
import * as React from 'react';
import * as ReactDOM from 'react-dom/client';
import { act } from 'react';
import plugin from '../entry';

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
