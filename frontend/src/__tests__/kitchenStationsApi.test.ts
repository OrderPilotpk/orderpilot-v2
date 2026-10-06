import { beforeEach, describe, expect, it, vi } from 'vitest';
import { apiClient } from '../api/http';
import { kitchenStationsApi } from '../api/kitchenStations.api';

vi.mock('../api/http', () => ({ apiClient: vi.fn() }));
const client = vi.mocked(apiClient);

describe('Kitchen Stations dashboard API', () => {
  beforeEach(() => vi.clearAllMocks());

  it('uses the normal authenticated dashboard client for list and create', async () => {
    client
      .mockResolvedValueOnce({ data: [] })
      .mockResolvedValueOnce({ data: { id: 's1', name: 'Main Kitchen' } });

    await kitchenStationsApi.list();
    await kitchenStationsApi.create('Main Kitchen');

    expect(client).toHaveBeenNthCalledWith(1, '/kitchen-stations');
    expect(client).toHaveBeenNthCalledWith(2, '/kitchen-stations', {
      method: 'POST',
      body: JSON.stringify({ name: 'Main Kitchen' }),
    });
  });

  it('uses the same station ID for pairing, re-pairing, and revocation', async () => {
    client.mockResolvedValue({ data: {} });

    await kitchenStationsApi.pair('station-7');
    await kitchenStationsApi.revoke('station-7');

    expect(client).toHaveBeenNthCalledWith(1, '/kitchen-stations/station-7/pairing-code', { method: 'POST' });
    expect(client).toHaveBeenNthCalledWith(2, '/kitchen-stations/station-7/revoke', { method: 'POST' });
  });
});
