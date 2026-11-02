import { apiBlob, apiClient } from './http';

export type SubscriptionPaymentStatus = 'pending_verification' | 'verified' | 'rejected' | 'reversed';
export type SubscriptionPaymentMethod = 'bank_transfer' | 'easypaisa' | 'jazzcash' | 'raast';

export type BillingStatusState =
  | 'FREE_TRIAL'
  | 'UPCOMING'
  | 'DUE'
  | 'OVERDUE'
  | 'AWAITING_VERIFICATION'
  | 'PAID'
  | 'RESTRICTED';

export interface BillingStatusBreakdown {
  billed_minor: number;
  collected_minor: number;
  outstanding_minor: number;
  due_today_minor: number;
  upcoming_minor: number;
}

export interface BillingStatusPendingPayment {
  id: string;
  amount_minor: number;
  currency: string;
  payment_method: SubscriptionPaymentMethod;
  status: string;
  submitted_at: string | null;
}

export interface BillingStatus {
  state: BillingStatusState | string;
  state_label: string;
  is_restricted: boolean;
  billed_minor: number;
  collected_minor: number;
  outstanding_minor: number;
  due_today_minor: number;
  upcoming_minor: number;
  currency: string;
  paid_through_at: string | null;
  next_payment_due_at: string | null;
  trial_ends_at: string | null;
  breakdown: BillingStatusBreakdown;
  current_invoice: SubscriptionInvoice | null;
  pending_payment: BillingStatusPendingPayment | null;
  policy_version: string | null;
}

export interface SubscriptionPlanSummary extends PublicSubscriptionPlanVersion {}

export interface SubscriptionBillingOverview {
  billing_model: 'pay_per_order' | 'monthly_subscription' | 'unclassified';
  subscription: {
    id: string;
    status: 'trialing' | 'active' | 'grace_period' | 'suspended' | 'cancelled' | string;
    plan: SubscriptionPlanSummary | null;
    trial_started_at: string | null;
    trial_ends_at: string | null;
    current_period_start: string | null;
    current_period_end: string | null;
    grace_ends_at: string | null;
    cancel_at_period_end: boolean;
  } | null;
  billing_status?: BillingStatus | null;
  next_payment_due_at: string | null;
  currency: string | null;
  outstanding_minor: number;
  outstanding_balances: Array<{ currency: string; outstanding_minor: number }>;
  access: {
    new_managed_orders_allowed: boolean;
    ai_automation_allowed: boolean;
    restriction_reason: string | null;
    restriction_codes?: string[];
  };
  payment_submission: { eligible: boolean; reason_code: string | null };
}

export interface SubscriptionInvoice {
  id: string;
  invoice_number: string;
  subscription_id: string;
  plan_version_id: string;
  period_start: string | null;
  period_end: string | null;
  amount_minor: number;
  adjustments_minor: number;
  final_payable_minor: number;
  settled_minor: number;
  outstanding_minor: number;
  currency: string;
  invoice_status: 'finalized' | 'void' | 'superseded' | string;
  collection_status: 'unpaid' | 'partial' | 'paid' | 'superseded' | string;
  issued_at: string | null;
  due_at: string | null;
  finalized_at: string | null;
  plan_snapshot: Record<string, unknown> | null;
  receiving_accounts_snapshot?: Array<Record<string, unknown>>;
}

export interface SubscriptionPage<T> { data: T[]; meta: { current_page: number; last_page: number; per_page: number; total: number } }

export interface SubscriptionReceivingAccount {
  method: SubscriptionPaymentMethod;
  label: string;
  provider_name?: string | null;
  account_title?: string | null;
  account_number?: string | null;
  iban?: string | null;
  raast_id?: string | null;
  instructions?: string | null;
}

export interface SubscriptionPayment {
  id: string;
  amount_minor: number;
  currency: string;
  payment_method: SubscriptionPaymentMethod;
  external_reference: string | null;
  notes: string | null;
  status: SubscriptionPaymentStatus;
  submitted_at: string | null;
  verified_at: string | null;
  rejected_at: string | null;
  reversed_at: string | null;
  rejection_reason?: string | null;
  reversal_reason?: string | null;
  has_proof: boolean;
  proof?: { id: string; mime_type: string; file_size_bytes: number; original_name: string; uploaded_at: string } | null;
  allocations?: Array<{ id: string; invoice_id: string; invoice_number: string; amount_minor: number; created_at: string }>;
}

const page = <T>(data: T[], meta: Partial<SubscriptionPage<T>['meta']> | undefined, fallbackPage: number): SubscriptionPage<T> => ({
  data,
  meta: { current_page: meta?.current_page ?? fallbackPage, last_page: meta?.last_page ?? fallbackPage, per_page: meta?.per_page ?? 20, total: meta?.total ?? data.length },
});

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
  overview: async (): Promise<SubscriptionBillingOverview> => (await apiClient<{ data: SubscriptionBillingOverview }>('/subscription-billing/overview')).data,
  invoices: async (pageNumber = 1, filters: { invoice_status?: string; collection_status?: string; period_start?: string; period_end?: string } = {}): Promise<SubscriptionPage<SubscriptionInvoice>> => {
    const params = new URLSearchParams({ page: String(pageNumber), per_page: '12' });
    Object.entries(filters).forEach(([key, value]) => { if (value) params.set(key, value); });
    const response = await apiClient<{ data: SubscriptionInvoice[]; meta?: SubscriptionPage<SubscriptionInvoice>['meta'] }>(`/subscription-billing/invoices?${params}`);
    return page(response.data, response.meta, pageNumber);
  },
  invoice: async (id: string): Promise<SubscriptionInvoice> => (await apiClient<{ data: SubscriptionInvoice }>(`/subscription-billing/invoices/${id}`)).data,
  receivingAccounts: async (): Promise<SubscriptionReceivingAccount[]> => (await apiClient<{ data: SubscriptionReceivingAccount[] }>('/subscription-billing/receiving-accounts')).data,
  payments: async (pageNumber = 1, status?: SubscriptionPaymentStatus): Promise<SubscriptionPage<SubscriptionPayment>> => {
    const params = new URLSearchParams({ page: String(pageNumber), per_page: '12' });
    if (status) params.set('status', status);
    const response = await apiClient<{ data: SubscriptionPayment[]; meta?: SubscriptionPage<SubscriptionPayment>['meta'] }>(`/subscription-billing/payments?${params}`);
    return page(response.data, response.meta, pageNumber);
  },
  payment: async (id: string): Promise<SubscriptionPayment> => (await apiClient<{ data: SubscriptionPayment }>(`/subscription-billing/payments/${id}`)).data,
  submitPayment: async (payload: { amount_minor: number; currency: string; payment_method: SubscriptionPaymentMethod; external_reference?: string | null; notes?: string | null; idempotency_key: string }): Promise<SubscriptionPayment> => (
    await apiClient<{ data: SubscriptionPayment }>('/subscription-billing/payments', { method: 'POST', body: JSON.stringify(payload) })
  ).data,
  uploadPaymentProof: async (id: string, file: File): Promise<void> => {
    const body = new FormData(); body.append('file', file);
    await apiClient(`/subscription-billing/payments/${id}/proof`, { method: 'POST', body });
  },
  paymentProof: (id: string): Promise<Blob> => apiBlob(`/subscription-billing/payments/${id}/proof`),
};
