import { apiClient } from './http';

export interface PlanData {
  id: string;
  name: string;
  slug: string;
  price_monthly: number;
  max_staff_users: number;
  description: string;
  features: Record<string, boolean> | string[];
}

export interface SubscriptionData {
  id: string;
  status: string;
  billing_cycle: string;
  amount: number;
  currency: string;
  starts_at?: string;
  current_period_ends_at?: string;
  trial_ends_at?: string;
  payment_method?: string;
  plan: PlanData | null;
}

export interface SubscriptionResponse {
  subscription: SubscriptionData;
  usage: {
    staff_users: {
      used: number;
      max: number;
      available: number;
    };
  };
}

export const subscriptionApi = {
  getSubscription: async (): Promise<SubscriptionResponse> => {
    const res = await apiClient<{ success: boolean; data: SubscriptionResponse }>('/subscription');
    return res.data;
  },

  getPlans: async (): Promise<{ plans: PlanData[] }> => {
    const res = await apiClient<{ success: boolean; data: { plans: PlanData[] } }>('/subscription/plans');
    return res.data;
  },
};
