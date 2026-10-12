import { describe, expect, it, vi, beforeEach } from 'vitest';
import { adminAiApi } from '../features/superadmin/ai/api/adminAiApi';
import { apiClient } from '../api/http';

vi.mock('../api/http', () => ({
  apiClient: vi.fn(),
}));

const mockedApiClient = vi.mocked(apiClient);

describe('Admin AI Cost API Contract', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('serializes date_from and date_to for getOverview', async () => {
    mockedApiClient.mockResolvedValueOnce({
      data: {
        period: { start: '2026-06-01T00:00:00Z', end: '2026-07-01T00:00:00Z', semantics: '[start,end)' },
        calls: { total: 10, successful: 8, failed: 2, fallbacks: 1, incomplete_metering: 0 },
        tokens: { input: 100, output: 200, thinking: 0, cached: 0, audio: 0 },
        internal_provider_cost: {
          usd: { amount: '1.500000000000', currency: 'USD', display_minor: 150 },
          pkr: { amount: '420.000000000000', currency: 'PKR', display_minor: 42000 },
        },
        provider_costs: {
          total: {
            usd: { amount: '1.500000000000', currency: 'USD', display_minor: 150 },
            pkr: { amount: '420.000000000000', currency: 'PKR', display_minor: 42000 },
          },
          managed: {
            usd: { amount: '1.000000000000', currency: 'USD', display_minor: 100 },
            pkr: { amount: '280.000000000000', currency: 'PKR', display_minor: 28000 },
          },
          byok: {
            usd: { amount: '0.500000000000', currency: 'USD', display_minor: 50 },
            pkr: { amount: '140.000000000000', currency: 'PKR', display_minor: 14000 },
          },
          unclassified: {
            usd: { amount: '0.000000000000', currency: 'USD', display_minor: 0 },
            pkr: { amount: '0.000000000000', currency: 'PKR', display_minor: 0 },
          },
          calculated_call_count: 8,
          unresolved_call_count: 2,
        },
        unresolved_cost_calls: 2,
        latency_ms: { p50: 250, p95: 500 },
      },
    } as any);

    const result = await adminAiApi.getOverview({
      date_from: '2026-06-01T00:00:00Z',
      date_to: '2026-07-01T00:00:00Z',
    });

    expect(mockedApiClient).toHaveBeenCalledWith(
      '/superadmin/ai/overview?date_from=2026-06-01T00%3A00%3A00Z&date_to=2026-07-01T00%3A00%3A00Z'
    );
    expect(result.provider_costs?.managed.pkr?.display_minor).toBe(28000);
    expect(result.provider_costs?.byok.pkr?.display_minor).toBe(14000);
    expect(result.provider_costs?.total.pkr?.display_minor).toBe(42000);
    expect(result.provider_costs?.calculated_call_count).toBe(8);
    expect(result.provider_costs?.unresolved_call_count).toBe(2);
  });

  it('serializes sort, direction, dates and search for getBusinesses', async () => {
    mockedApiClient.mockResolvedValueOnce({
      data: [
        {
          id: 'biz-1',
          name: 'Burger Lab',
          type: 'restaurant',
          ai_enabled: true,
          provider_mode: 'managed',
          effective_model: 'gemini-1.5-flash',
          model_inheritance: 'global',
          calls: 15,
          success_rate: 93.33,
          tokens: 5000,
          provider_cost: { amount: '450.000000000000', currency: 'PKR', display_minor: 45000 },
          provider_costs: {
            total: {
              usd: { amount: '1.500000000000', currency: 'USD', display_minor: 150 },
              pkr: { amount: '450.000000000000', currency: 'PKR', display_minor: 45000 },
              pkr_unconverted_call_count: 0,
            },
            managed: {
              usd: { amount: '1.200000000000', currency: 'USD', display_minor: 120 },
              pkr: { amount: '350.000000000000', currency: 'PKR', display_minor: 35000 },
              pkr_unconverted_call_count: 0,
            },
            byok: {
              usd: { amount: '0.300000000000', currency: 'USD', display_minor: 30 },
              pkr: { amount: '100.000000000000', currency: 'PKR', display_minor: 10000 },
              pkr_unconverted_call_count: 0,
            },
            unclassified: {
              usd: { amount: '0.000000000000', currency: 'USD', display_minor: 0 },
              pkr: { amount: '0.000000000000', currency: 'PKR', display_minor: 0 },
              pkr_unconverted_call_count: 0,
            },
          },
          pkr_unconverted_call_count: 0,
          unresolved_cost_calls: 1,
          last_activity: '2026-06-15T12:00:00Z',
          health: 'healthy',
          credential_configured: false,
        },
      ],
      meta: { current_page: 1, last_page: 3, per_page: 15, total: 35 },
    } as any);

    const response = await adminAiApi.getBusinesses({
      search: 'burger',
      sort: 'managed_cost',
      direction: 'desc',
      date_from: '2026-06-01T00:00:00Z',
      date_to: '2026-07-01T00:00:00Z',
      page: 2,
      per_page: 15,
    });

    expect(mockedApiClient).toHaveBeenCalledWith(
      '/superadmin/ai/businesses?search=burger&sort=managed_cost&direction=desc&date_from=2026-06-01T00%3A00%3A00Z&date_to=2026-07-01T00%3A00%3A00Z&page=2&per_page=15'
    );
    expect(response.data[0].provider_costs?.managed?.pkr?.display_minor).toBe(35000);
    expect(response.data[0].provider_costs?.byok?.pkr?.display_minor).toBe(10000);
    expect(response.data[0].pkr_unconverted_call_count).toBe(0);
    expect(response.data[0].unresolved_cost_calls).toBe(1);
  });

  it('correctly handles unconverted PKR calls where PKR is null and count > 0', async () => {
    mockedApiClient.mockResolvedValueOnce({
      data: {
        provider_costs: {
          total: {
            usd: { amount: '2.500000000000', currency: 'USD', display_minor: 250 },
            pkr: null,
            pkr_unconverted_call_count: 2,
          },
          managed: {
            usd: { amount: '2.500000000000', currency: 'USD', display_minor: 250 },
            pkr: null,
            pkr_unconverted_call_count: 2,
          },
          byok: {
            usd: { amount: '0.000000000000', currency: 'USD', display_minor: 0 },
            pkr: { amount: '0.000000000000', currency: 'PKR', display_minor: 0 },
            pkr_unconverted_call_count: 0,
          },
          unclassified: {
            usd: { amount: '0.000000000000', currency: 'USD', display_minor: 0 },
            pkr: { amount: '0.000000000000', currency: 'PKR', display_minor: 0 },
            pkr_unconverted_call_count: 0,
          },
          calculated_call_count: 5,
          unresolved_call_count: 0,
          pkr_unconverted_call_count: 2,
        },
      },
    } as any);

    const result = await adminAiApi.getOverview();
    expect(result.provider_costs?.total.pkr).toBeNull();
    expect(result.provider_costs?.total.pkr_unconverted_call_count).toBe(2);
    expect(result.provider_costs?.pkr_unconverted_call_count).toBe(2);
    expect(result.provider_costs?.total.usd?.amount).toBe('2.500000000000');
  });
});
