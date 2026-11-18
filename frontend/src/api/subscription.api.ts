import { apiClient } from './http';
import type { FeatureEntitlement } from '../types';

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
  /** null when a legacy restaurant has no subscription row (status 'none'); 'payg-…' for a PAYG restaurant. */
  id: string | null;
  /** 'payg' or 'legacy_weekly' (Phase 6). A PAYG restaurant has no plan and no recurring fee. */
  billing_model?: 'payg' | 'legacy_weekly';
  /** Includes 'none' when a legacy restaurant has no subscription row (nothing is invented). */
  status: string;
  billing_cycle: string | null;
  amount: number;
  currency: string;
  starts_at?: string;
  current_period_ends_at?: string | null;
  trial_ends_at?: string | null;
  payment_method?: string | null;
  plan: PlanData | null;
  note?: string;
}

export interface SubscriptionResponse {
  subscription: SubscriptionData;
  usage: {
    staff_users: {
      used: number;
      /** null when no legacy plan defines a limit (PAYG has none; it is not enforced). */
      max: number | null;
      available: number | null;
    };
  };
  /** Phase 6: the canonical entitlement of each feature. */
  entitlements?: FeatureEntitlement[];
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
