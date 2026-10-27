import { describe, expect, it, vi } from 'vitest';

const { apiClient } = vi.hoisted(() => ({ apiClient: vi.fn() }));

vi.mock('./http', () => ({ apiClient }));

import { subscriptionBillingApi } from './subscription-billing.api';

describe('subscriptionBillingApi.publicPlans', () => {
  it('loads the public plan-version catalog without tenant context', async () => {
    const plans = [{ plan_id: 'starter', version_id: 'version-1', version: 1, name: 'Starter', description: null, price_minor: 9900, currency: 'PKR', staff_limit: 3, features: [] }];
    apiClient.mockResolvedValueOnce({ data: plans });

    await expect(subscriptionBillingApi.publicPlans()).resolves.toEqual(plans);
    expect(apiClient).toHaveBeenCalledWith('/subscription-billing/plans');
  });
});
