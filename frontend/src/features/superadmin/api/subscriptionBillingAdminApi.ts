import { apiBlob, apiClient } from '../../../api/http';

export interface PageMeta { current_page: number; last_page: number; per_page: number; total: number }
export interface Page<T> { data: T[]; meta: PageMeta }
export interface MoneyBalance { currency: string; outstanding_minor: number }
export interface PlanVersion {
  plan_id: string; version_id: string; version: number; name: string | null; description: string | null;
  price_minor: number; currency: string; staff_limit: number; features: Record<string, unknown>;
  plan_active: boolean; plan_public: boolean; effective_from: string | null; effective_until: string | null;
}
export type PlanSummary = Pick<PlanVersion, 'plan_id' | 'version_id' | 'version' | 'name' | 'description' | 'price_minor' | 'currency' | 'staff_limit' | 'features'>;
export interface SubscriptionSummary {
  id: string; status: 'trialing' | 'active' | 'grace_period' | 'suspended' | 'expired' | 'cancelled';
  plan: PlanSummary | null; trial_started_at: string | null; trial_ends_at: string | null;
  current_period_start: string | null; current_period_end: string | null; grace_ends_at: string | null;
  cancel_at_period_end: boolean;
}
export interface SubscriptionBusiness extends SubscriptionSummary {
  business: { id: string; name: string; slug: string };
  amount_due_minor: number;
}
export interface SubscriptionBusinessDetail {
  business: { id: string; name: string; slug: string };
  billing_model: 'monthly_subscription' | 'pay_per_order' | 'unclassified';
  subscription: SubscriptionBusiness | null;
  pending_verification_payments: number;
  outstanding_balances: MoneyBalance[];
}
export interface SubscriptionInvoice {
  id: string; invoice_number: string; subscription_id: string; plan_version_id: string;
  period_start: string | null; period_end: string | null; amount_minor: number; adjustments_minor: number;
  final_payable_minor: number; settled_minor: number; outstanding_minor: number; currency: string;
  invoice_status: 'finalized' | 'void'; collection_status: 'unpaid' | 'partial' | 'paid';
  issued_at: string | null; due_at: string | null; finalized_at: string | null;
  plan_snapshot: { plan_id?: string; version?: number; price_minor?: number; currency?: string; staff_limit?: number; features?: Record<string, unknown> };
  receiving_accounts_snapshot?: Array<{ method?: string; label?: string; provider_name?: string; account_title?: string; account_number?: string; iban?: string; raast_id?: string; instructions?: string }>;
}
export interface SubscriptionOverview {
  subscriptions_by_status: Record<string, number>;
  effective_monthly_businesses: number; current_subscriptions: number;
  outstanding_receivables: Array<{ currency: string; outstanding_minor: number; invoice_count: number }>;
  unpaid_invoices: number; pending_verification_payments: number; suspended_subscriptions: number;
}
export interface SubscriptionBusinessFilters { page?: number; per_page?: number; search?: string; status?: string; plan_id?: string; payment_status?: 'unpaid' | 'partial' | 'paid'; renewal_from?: string; renewal_to?: string; sort?: 'created_at' | 'current_period_end' | 'status'; direction?: 'asc' | 'desc' }
export interface InvoiceFilters { page?: number; per_page?: number; invoice_status?: 'finalized' | 'void'; collection_status?: 'unpaid' | 'partial' | 'paid'; outstanding_only?: boolean; period_start?: string; period_end?: string }
export type SubscriptionPaymentStatus = 'pending_verification' | 'verified' | 'rejected' | 'reversed';
export type SubscriptionPaymentMethod = 'bank_transfer' | 'easypaisa' | 'jazzcash' | 'raast';
export interface SubscriptionPayment {
  id: string; amount_minor: number; currency: string; payment_method: SubscriptionPaymentMethod; external_reference: string | null;
  status: SubscriptionPaymentStatus; submitted_at: string | null; verified_at: string | null; rejected_at: string | null;
  rejection_reason: string | null; reversed_at: string | null; reversal_reason: string | null; has_proof: boolean;
  business?: { id: string; name: string }; allocations: Array<{ invoice_id: string; amount_minor: number }>;
  proof?: { id: string; mime_type: 'image/jpeg' | 'image/png' | 'image/webp' | 'application/pdf'; file_size_bytes: number; original_name: string | null } | null;
}
export interface SubscriptionPaymentFilters { page?: number; per_page?: number; business_id?: string; status?: SubscriptionPaymentStatus; payment_method?: SubscriptionPaymentMethod; submitted_from?: string; submitted_to?: string; search?: string }

const query = (values: Record<string, unknown>) => {
  const params = new URLSearchParams();
  Object.entries(values).forEach(([key, value]) => {
    if (value !== '' && value !== undefined && value !== null && value !== false) params.set(key, value === true ? '1' : String(value));
  });
  return params.toString();
};
export const paymentDateBoundary = (value: string | undefined, end: boolean) => {
  if (!value || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return value;
  const localTime = end ? '23:59:59.999' : '00:00:00.000';
  return new Date(`${value}T${localTime}+05:00`).toISOString();
};

export const subscriptionBillingAdminApi = {
  overview: async () => (await apiClient<{ data: SubscriptionOverview }>('/superadmin/subscription-billing/overview')).data,
  businesses: async (filters: SubscriptionBusinessFilters = {}) => apiClient<Page<SubscriptionBusiness>>(`/superadmin/subscription-billing/businesses?${query({ ...filters, per_page: filters.per_page ?? 20 })}`),
  business: async (businessId: string) => (await apiClient<{ data: SubscriptionBusinessDetail }>(`/superadmin/subscription-billing/businesses/${businessId}`)).data,
  invoices: async (businessId: string, filters: InvoiceFilters = {}) => apiClient<Page<SubscriptionInvoice>>(`/superadmin/subscription-billing/businesses/${businessId}/invoices?${query({ ...filters, per_page: filters.per_page ?? 20 })}`),
  invoice: async (businessId: string, invoiceId: string) => (await apiClient<{ data: SubscriptionInvoice }>(`/superadmin/subscription-billing/businesses/${businessId}/invoices/${invoiceId}`)).data,
  plans: async () => (await apiClient<{ data: PlanVersion[] }>('/superadmin/subscription-billing/plans')).data,
  payments: async (filters: SubscriptionPaymentFilters = {}) => apiClient<Page<SubscriptionPayment>>(`/superadmin/subscription-billing/payments?${query({ ...filters, submitted_from: paymentDateBoundary(filters.submitted_from, false), submitted_to: paymentDateBoundary(filters.submitted_to, true), per_page: filters.per_page ?? 20 })}`),
  payment: async (paymentId: string) => (await apiClient<{ data: SubscriptionPayment }>(`/superadmin/subscription-billing/payments/${paymentId}`)).data,
  paymentProof: (paymentId: string) => apiBlob(`/superadmin/subscription-billing/payments/${paymentId}/proof`),
  verifyPayment: async (paymentId: string, allocations: Array<{ invoice_id: string; amount_minor: number }>) => (await apiClient<{ data: SubscriptionPayment }>(`/superadmin/subscription-billing/payments/${paymentId}/verify`, { method: 'POST', body: JSON.stringify({ allocations }) })).data,
  rejectPayment: async (paymentId: string, reason: string) => (await apiClient<{ data: SubscriptionPayment }>(`/superadmin/subscription-billing/payments/${paymentId}/reject`, { method: 'POST', body: JSON.stringify({ reason }) })).data,
  reversePayment: async (paymentId: string, reason: string) => (await apiClient<{ data: SubscriptionPayment }>(`/superadmin/subscription-billing/payments/${paymentId}/reverse`, { method: 'POST', body: JSON.stringify({ reason }) })).data,
};
