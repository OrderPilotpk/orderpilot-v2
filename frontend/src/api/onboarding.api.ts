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
  /** The model the customer chose and accepted at sign-up, if any. */
  selected_model?: CommercialModelChoice | null;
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
  /** Approval is blocked while the customer has not accepted updated terms. */
  fresh_consent?: ApprovalFreshConsent | null;
}

export type CommercialModelChoice = 'monthly_subscription' | 'payg';

export interface MonthlyApprovalInput {
  commercial_model: CommercialModelChoice;
  plan_version_id?: string;
  reason?: string;
  reconsent_required?: boolean;
}

/** What a customer waiting for approval is asked to accept again (the server's own description; the consent IP is never sent). */
export interface TermsSummary {
  model: 'payg' | 'monthly_subscription';
  plan_name?: string | null;
  plan_version?: number | null;
  price_minor?: number | null;
  commission_percent?: string | null;
  max_fee_minor?: number | null;
  minimum_topup_minor?: number | null;
  currency: string;
  trial_days: number;
}

export interface PendingTermsView {
  business: { id: string; name: string };
  required: boolean;
  reason: 'model_changed' | 'package_changed' | 'terms_updated' | 'pricing_text_changed' | null;
  previous: TermsSummary | null;
  proposed: TermsSummary | null;
  fingerprint: string | null;
  available: boolean | null;
}

export interface ApprovalFreshConsent {
  required: boolean;
  reason: PendingTermsView['reason'];
  previous: TermsSummary | null;
  proposed: TermsSummary | null;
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

  /** A restaurant waiting for approval cannot sign in: the owner proves themselves with the sign-up email and password. `businessId` is needed only when several of their restaurants are waiting. */
  getPendingTerms: async (email: string, password: string, businessId?: string): Promise<PendingTermsView> => {
    const res = await apiClient<{ data: PendingTermsView }>('/auth/pending-terms', { method: 'POST', body: JSON.stringify({ email, password, ...(businessId ? { business_id: businessId } : {}) }) });
    return res.data;
  },

  acceptPendingTerms: async (email: string, password: string, fingerprint: string, businessId?: string): Promise<{ already_accepted: boolean; view: PendingTermsView }> => {
    const res = await apiClient<{ data: { already_accepted: boolean; view: PendingTermsView } }>('/auth/pending-terms/accept', {
      method: 'POST',
      body: JSON.stringify({ email, password, fingerprint, accept: true, ...(businessId ? { business_id: businessId } : {}) }),
    });
    return res.data;
  },
};
