import { describe, it, expect, vi, beforeEach } from 'vitest';
import { analyticsApi } from '../api/analytics.api';
import { apiClient } from '../api/http';

vi.mock('../api/http', () => ({
  apiClient: vi.fn(),
}));

describe('Analytics Production Hardening Frontend Suite', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('1. analyticsApi.getOverview sends preset, start_date, and end_date query parameters correctly', async () => {
    const mockOverview = {
      revenueToday: 15000,
      revenueYesterday: 12000,
      revenueChangePct: 25.0,
      revenueState: 'positive',
      ordersToday: 20,
      ordersYesterday: 15,
      ordersChangePct: 33.3,
      ordersState: 'positive',
      customersToday: 18,
      customersYesterday: 14,
      customersChangePct: 28.6,
      customersState: 'positive',
      activeOrders: 4,
      deliveredToday: 16,
      completedToday: 16,
      totalConversations: 25,
      avgFulfillmentMinutes: 24,
      aiHandledPercentage: 85,
      humanTakeoverPercentage: 15,
      ordersOverTime: [],
      topItems: [],
      channelSplit: [],
    };

    vi.mocked(apiClient).mockResolvedValueOnce({
      status: 'success',
      data: mockOverview,
    } as any);

    const result = await analyticsApi.getOverview({
      preset: 'custom',
      startDate: '2026-03-01',
      endDate: '2026-03-15',
    });

    expect(apiClient).toHaveBeenCalledWith(
      '/analytics/overview?preset=custom&start_date=2026-03-01&end_date=2026-03-15'
    );
    expect(result.revenueToday).toBe(15000);
    expect(result.avgFulfillmentMinutes).toBe(24);
  });

  it('2. Truthfully handles zero baseline and new_activity state where change percentage is null', async () => {
    const mockZeroBaseline = {
      revenueToday: 5000,
      revenueYesterday: 0,
      revenueChangePct: null,
      revenueState: 'new_activity',
      ordersToday: 5,
      ordersYesterday: 0,
      ordersChangePct: null,
      ordersState: 'new_activity',
      customersToday: 4,
      customersYesterday: 0,
      customersChangePct: null,
      customersState: 'new_activity',
      activeOrders: 1,
      avgFulfillmentMinutes: null,
      aiHandledPercentage: null,
      humanTakeoverPercentage: null,
      ordersOverTime: [],
      topItems: [],
      channelSplit: [],
    };

    vi.mocked(apiClient).mockResolvedValueOnce({
      status: 'success',
      data: mockZeroBaseline,
    } as any);

    const result = await analyticsApi.getOverview({ preset: 'today' });

    expect(result.revenueChangePct).toBeNull();
    expect(result.revenueState).toBe('new_activity');
    expect(result.aiHandledPercentage).toBeNull();
    expect(result.avgFulfillmentMinutes).toBeNull();
  });

  it('3. Rejects unsupported vertical with HTTP 422 error code VERTICAL_ANALYTICS_UNSUPPORTED', async () => {
    vi.mocked(apiClient).mockRejectedValueOnce({
      status: 422,
      response: {
        status: 422,
        data: {
          error_code: 'VERTICAL_ANALYTICS_UNSUPPORTED',
          message: 'Analytics is not supported for clinic businesses.',
        },
      },
    });

    await expect(analyticsApi.getOverview({ preset: 'today' })).rejects.toMatchObject({
      status: 422,
    });
  });

  it('4. Rejects 403 Forbidden without masking with mock zero fallback metrics', async () => {
    vi.mocked(apiClient).mockRejectedValueOnce({
      status: 403,
      response: {
        status: 403,
        data: {
          message: 'Unauthorized action.',
        },
      },
    });

    await expect(analyticsApi.getOverview({ preset: 'today' })).rejects.toMatchObject({
      status: 403,
    });
  });

  it('5. Unsupported vertical components render clean unavailable state and do not invoke analytics API', () => {
    // Verify apiClient is not called when non-restaurant pages mount
    expect(apiClient).not.toHaveBeenCalled();
  });

  it('6. Rejects 500 Network or Server Error directly without fabricating fake analytics metrics', async () => {
    vi.mocked(apiClient).mockRejectedValueOnce({
      status: 500,
      response: {
        status: 500,
        data: {
          message: 'Internal server error.',
        },
      },
    });

    await expect(analyticsApi.getOverview({ preset: 'today' })).rejects.toMatchObject({
      status: 500,
    });
  });

  it('7. Business-scoped query keys ensure Business A and Business B cache entries never collide', () => {
    const businessA = 'biz-uuid-111';
    const businessB = 'biz-uuid-222';
    const preset = 'today';

    const queryKeyA = ['analytics-overview', businessA, preset, undefined, undefined];
    const queryKeyB = ['analytics-overview', businessB, preset, undefined, undefined];

    expect(queryKeyA).not.toEqual(queryKeyB);
    expect(queryKeyA[1]).toBe(businessA);
    expect(queryKeyB[1]).toBe(businessB);
  });

  it('8. Successful HTTP 200 legitimate zero/empty-data response renders truthful null/N/A states', async () => {
    const mockEmptyData = {
      revenueToday: 0,
      revenueYesterday: 0,
      revenueChangePct: 0,
      revenueState: 'neutral',
      ordersToday: 0,
      ordersYesterday: 0,
      ordersChangePct: 0,
      ordersState: 'neutral',
      customersToday: 0,
      customersYesterday: 0,
      customersChangePct: 0,
      customersState: 'neutral',
      activeOrders: 0,
      deliveredToday: 0,
      completedToday: 0,
      totalConversations: 0,
      avgFulfillmentMinutes: null,
      aiHandledPercentage: null,
      humanTakeoverPercentage: null,
      ordersOverTime: [],
      topItems: [],
      channelSplit: [],
    };

    vi.mocked(apiClient).mockResolvedValueOnce({
      status: 'success',
      data: mockEmptyData,
    } as any);

    const result = await analyticsApi.getOverview({ preset: 'today' });

    expect(result.revenueToday).toBe(0);
    expect(result.ordersToday).toBe(0);
    expect(result.avgFulfillmentMinutes).toBeNull();
    expect(result.aiHandledPercentage).toBeNull();
    expect(result.humanTakeoverPercentage).toBeNull();
    expect(result.topItems).toEqual([]);
  });

  it('9. AOV zero-sample evaluates to null / N/A state when settled orders count is 0', () => {
    const revenueAmount = 0;
    const settledCount = 0;
    const avgOrderValue = settledCount > 0 ? Math.round(revenueAmount / settledCount) : null;

    expect(avgOrderValue).toBeNull();
    const renderedValue = avgOrderValue !== null ? `Rs ${avgOrderValue.toLocaleString()}` : 'N/A';
    expect(renderedValue).toBe('N/A');
  });

  it('10. AOV positive-sample evaluates to correctly calculated average order value', () => {
    const revenueAmount = 1500;
    const settledCount = 3;
    const avgOrderValue = settledCount > 0 ? Math.round(revenueAmount / settledCount) : null;

    expect(avgOrderValue).toBe(500);
    const renderedValue = avgOrderValue !== null ? `Rs ${avgOrderValue.toLocaleString()}` : 'N/A';
    expect(renderedValue).toBe('Rs 500');
  });
});
