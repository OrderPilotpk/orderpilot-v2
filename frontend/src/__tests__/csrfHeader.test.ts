// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { apiClient } from '../api/http';

describe('every API request carries the header a plain HTML form cannot send (CSRF defence for the session cookie)', () => {
  afterEach(() => vi.unstubAllGlobals());

  it('apiClient sends X-Requested-With on state-changing and read requests', async () => {
    const fetchMock = vi.fn().mockImplementation(async () => new Response(JSON.stringify({ data: {} }), { status: 200, headers: { 'Content-Type': 'application/json' } }));
    vi.stubGlobal('fetch', fetchMock);
    await apiClient('/billing/subscription/cancel', { method: 'POST' });
    await apiClient('/billing/subscription/overview');
    for (const call of fetchMock.mock.calls) {
      const headers = (call[1] as RequestInit).headers as Record<string, string>;
      expect(headers['X-Requested-With']).toBe('XMLHttpRequest');
      expect((call[1] as RequestInit).credentials).toBe('include');
    }
    expect(fetchMock).toHaveBeenCalledTimes(2);
  });
});
