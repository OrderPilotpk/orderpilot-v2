import { beforeEach, describe, expect, it, vi } from 'vitest';
import { apiClient } from '../api/http';
import {
  aiUsageApi,
  formatDecimal,
  formatMoney,
} from '../features/settings/api/aiUsageApi';

vi.mock('../api/http', () => ({
  apiClient: vi.fn(),
}));

describe('owner AI usage API contract', () => {
  beforeEach(() => {
    vi.resetAllMocks();
  });

  it('formats authoritative decimal strings for display without floating-point arithmetic', () => {
    expect(formatDecimal('9900.123456789012')).toBe('9,900.12');
    expect(formatDecimal('0.005')).toBe('0.01');
    expect(formatDecimal('-12.505')).toBe('-12.51');
    expect(formatMoney({ amount: '9900.123456789012', currency: 'PKR', display_minor: 990012 })).toBe('9,900.12 PKR');
  });

  it('loads the real owner overview and approved model catalog endpoints', async () => {
    vi.mocked(apiClient)
      .mockResolvedValueOnce({ data: { business: { id: 'business-1' } } })
      .mockResolvedValueOnce({ data: [{ id: 'model-1', display_name: 'Gemini Flash' }] });

    await aiUsageApi.getOwnerUsage();
    await aiUsageApi.getApprovedModels();

    expect(vi.mocked(apiClient)).toHaveBeenNthCalledWith(1, '/ai/usage');
    expect(vi.mocked(apiClient)).toHaveBeenNthCalledWith(2, '/ai/models');
  });

  it('sends provider updates and credential writes only to Task 10A endpoints', async () => {
    vi.mocked(apiClient)
      .mockResolvedValueOnce({ data: { provider_mode: 'business_api' } })
      .mockResolvedValueOnce({ data: { configured: true, last_four: '1234' } })
      .mockResolvedValueOnce({ data: { configured: false } });

    await aiUsageApi.updateProviderConfiguration({ provider_mode: 'business_api', selected_model_id: 'model-1' });
    await aiUsageApi.saveBusinessCredential('secret-value');
    await aiUsageApi.removeBusinessCredential();

    expect(vi.mocked(apiClient)).toHaveBeenNthCalledWith(1, '/ai/provider', {
      method: 'PATCH',
      body: JSON.stringify({ provider_mode: 'business_api', selected_model_id: 'model-1' }),
    });
    expect(vi.mocked(apiClient)).toHaveBeenNthCalledWith(2, '/ai/credential', {
      method: 'PUT',
      body: JSON.stringify({ api_key: 'secret-value' }),
    });
    expect(vi.mocked(apiClient)).toHaveBeenNthCalledWith(3, '/ai/credential', { method: 'DELETE' });
  });

  it('does not fabricate data when the overview request fails', async () => {
    vi.mocked(apiClient).mockRejectedValue(new Error('Forbidden'));
    await expect(aiUsageApi.getOwnerUsage()).rejects.toThrow('Forbidden');
  });
});
