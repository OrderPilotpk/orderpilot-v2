import { apiClient } from './http';

export interface PublicSubscriptionPlanVersion {
  plan_id: string;
  version_id: string;
  version: number;
  name: string | null;
  description: string | null;
  price_minor: number;
  currency: string;
  staff_limit: number;
  features: Record<string, unknown> | string[];
}

export const subscriptionBillingApi = {
  publicPlans: async (): Promise<PublicSubscriptionPlanVersion[]> => {
    const response = await apiClient<{ data: PublicSubscriptionPlanVersion[] }>('/subscription-billing/plans');
    return response.data;
  },
};
