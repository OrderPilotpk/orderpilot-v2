import { beforeEach, describe, expect, it, vi } from 'vitest';
import { kdsApi } from '../api/kds.api';

describe('KDS API client', () => {
  beforeEach(() => { vi.restoreAllMocks(); });

  it('uses the HttpOnly-cookie request path without owner business headers or bearer tokens', async () => {
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, json: async () => ({ data: { station: { id: 's1', name: 'Main', active: true }, business: { id: 'b1', name: 'Cafe' } } }) });
    vi.stubGlobal('fetch', fetchMock);
    await kdsApi.session();
    expect(fetchMock.mock.calls[0][0]).toMatch(/\/api\/v1\/kds\/session$/); // relative locally, absolute when VITE_API_URL is set (production)
    expect(fetchMock.mock.calls[0][1]).toEqual(expect.objectContaining({ credentials: 'include' }));
    const options = fetchMock.mock.calls[0][1];
    expect(options.headers).not.toHaveProperty('X-Business-Id');
    expect(options.headers).not.toHaveProperty('Authorization');
  });

  it('submits only the pairing code and never handles a station credential', async () => {
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, json: async () => ({ data: { station: { id: 's1', name: 'Main', active: true }, business: { id: 'b1', name: 'Cafe' } } }) });
    vi.stubGlobal('fetch', fetchMock);
    await kdsApi.pair('ABCDEFGH');
    expect(fetchMock.mock.calls[0][0]).toMatch(/\/api\/v1\/kds\/pair$/);
    expect(fetchMock.mock.calls[0][1].body).toBe(JSON.stringify({ pairingCode: 'ABCDEFGH' }));
  });
});
