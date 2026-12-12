import { apiClient } from './http';

/** Monthly onboarding (Phase 4). Public reads for sign-up, SuperAdmin read for the approval dialog. */

export interface OnboardingConfig {
  monthly_onboarding_enabled: boolean;
  pricing_terms_version: string | null;
}

export interface PublicPlan {
  slug: string;
  version: number;
  name: string;
  description: string | null;
  price: { amount_minor: number; currency: string; interval: string };
  features: Array<{ key: string; label: string }>;
  limits: Array<{ key: string; label: string; value: number; unit: string }>;
  is_recommended: boolean;
  display_order: number;
}

/** The public pay-as-you-go option (every figure comes from the backend PAYG terms in force). */
export interface PublicPayg {
  model: 'payg';
  currency: string;
  trial_days: number;
  commission_basis_points: number;
  commission_percent: string;
  max_fee_minor: number | null;
  minimum_topup_minor: number;
  terms_version: string;
}

export interface ApprovalPlanOption {
  plan_id: string;
  slug: string;
  visibility: 'public' | 'private';
  plan_version_id: string;
  version: number;
  name: string;
  price_minor: number;
  currency: string;
}

export interface ApprovalContext {
  business_id: string;
  approval_status: string;
  monthly_onboarding_enabled: boolean;
  requested: {
    plan_version_id: string;
    plan_slug: string | null;
    name: string | null;
    version: number | null;
    price_minor: number;
    currency: string;
    terms_version: string;
    consented_at: string | null;
    still_available: boolean;
  } | null;
  plan_options: ApprovalPlanOption[];
  models: Array<'monthly_subscription' | 'payg'>;
  trial_days: number;
}

export type CommercialModelChoice = 'monthly_subscription' | 'payg';

export interface MonthlyApprovalInput {
  commercial_model: CommercialModelChoice;
  plan_version_id?: string;
  reason?: string;
  reconsent_required?: boolean;
}

export const onboardingApi = {
  getConfig: async (): Promise<OnboardingConfig> => {
    const res = await apiClient<{ data: OnboardingConfig }>('/public/onboarding-config');
    return res.data;
  },

  getPublicPlans: async (): Promise<PublicPlan[]> => {
    const res = await apiClient<{ data: { plans: PublicPlan[] } }>('/public/subscription-plans');
    return res.data.plans;
  },

  /** The public PAYG option, or null when it is not offered (or the API does not list it). */
  getPublicPayg: async (): Promise<PublicPayg | null> => {
    const res = await apiClient<{ data: { payg?: PublicPayg | null } }>('/public/subscription-plans');
    return res.data.payg ?? null;
  },

  getApprovalContext: async (businessId: string): Promise<ApprovalContext> => {
    const res = await apiClient<{ data: ApprovalContext }>(`/superadmin/businesses/${businessId}/approval-context`);
    return res.data;
  },
};
