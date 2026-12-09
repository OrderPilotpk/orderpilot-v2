import { useEffect } from 'react';
import { useMutation, useQuery, useQueryClient, type QueryClient } from '@tanstack/react-query';
import { ApiError, apiBlob, apiClient } from '../../../../api/http';
import { servicingStore } from './servicingStore';
import type { BillingStatus, CommandResult, ExceptionKind, FeatureGrant, ManualExceptionKind, Paged, PaymentException, PaymentStatus, PlanChangePreview, SubscriptionAdminDetail, SubscriptionInvoice, SubscriptionPayment, SubscriptionRefund } from './subscriptionTypes';

const BASE = '/superadmin/subscription-billing';
const post = (payload?: unknown): RequestInit => ({ method: 'POST', body: JSON.stringify(payload ?? {}) });
const qs = (params: Record<string, string | number | undefined>): string => {
  const out = new URLSearchParams();
  Object.entries(params).forEach(([k, v]) => { if (v !== undefined && v !== '') out.set(k, String(v)); });
  const text = out.toString();
  return text ? `?${text}` : '';
};

const ctl = (businessId: string, path = '') => `${BASE}/businesses/${encodeURIComponent(businessId)}/subscription${path}`;
const command = async (url: string, method: 'POST' | 'DELETE', payload: unknown, key: string): Promise<CommandResult> =>
  (await apiClient<{ data: CommandResult }>(url, { method, body: JSON.stringify(payload), headers: { 'Idempotency-Key': key } })).data;

export interface PaymentFilters { status?: PaymentStatus; business_id?: string; search?: string; page?: number; per_page?: number }

/** SuperAdmin subscription billing client (docs/billing/SUBSCRIPTION_PAYMENTS_API.md). Success envelope is `{ data, meta? }`. */
export const subscriptionApi = {
  status: async () => (await apiClient<{ data: BillingStatus }>(`${BASE}/status`)).data,
  payments: (f: PaymentFilters = {}) => apiClient<Paged<SubscriptionPayment>>(`${BASE}/payments${qs({ ...f })}`),
  payment: async (id: string) => (await apiClient<{ data: SubscriptionPayment }>(`${BASE}/payments/${encodeURIComponent(id)}`)).data,
  proof: (id: string) => apiBlob(`${BASE}/payments/${encodeURIComponent(id)}/proof`),
  verify: async (id: string, receivedAmountMinor: number) => (await apiClient<{ data: SubscriptionPayment }>(`${BASE}/payments/${encodeURIComponent(id)}/verify`, post({ received_amount_minor: receivedAmountMinor }))).data,
  reject: async (id: string, reason: string) => (await apiClient<{ data: SubscriptionPayment }>(`${BASE}/payments/${encodeURIComponent(id)}/reject`, post({ reason }))).data,
  reverse: async (id: string, reason: string) => (await apiClient<{ data: SubscriptionPayment }>(`${BASE}/payments/${encodeURIComponent(id)}/reverse`, post({ reason }))).data,

  invoices: (f: { status?: string; kind?: string; business_id?: string; search?: string; per_page?: number } = {}) => apiClient<Paged<SubscriptionInvoice>>(`${BASE}/invoices${qs(f)}`),
  invoice: async (id: string) => (await apiClient<{ data: SubscriptionInvoice }>(`${BASE}/invoices/${encodeURIComponent(id)}`)).data,
  voidInvoice: async (id: string, reason: string) => (await apiClient<{ data: SubscriptionInvoice }>(`${BASE}/invoices/${encodeURIComponent(id)}/void`, post({ reason }))).data,
  reactivationInvoice: async (businessId: string, reason: string) => (await apiClient<{ data: SubscriptionInvoice }>(`${BASE}/businesses/${encodeURIComponent(businessId)}/reactivation-invoice`, post({ reason }))).data,

  exceptions: (f: { status?: 'open' | 'resolved'; business_id?: string; per_page?: number } = {}) => apiClient<Paged<PaymentException>>(`${BASE}/exceptions${qs(f)}`),
  openException: async (payload: { business_id: string; kind: ManualExceptionKind; amount_minor: number; reason: string; payment_method?: string; reference?: string }) =>
    (await apiClient<{ data: PaymentException }>(`${BASE}/exceptions`, post(payload))).data,
  resolveException: async (id: string, payload: { resolution: 'link' | 'refund' | 'dismiss'; reason?: string; invoice_id?: string; payment_method?: string; reference?: string }) =>
    (await apiClient<{ data: PaymentException }>(`${BASE}/exceptions/${encodeURIComponent(id)}/resolve`, post(payload))).data,
  confirmRefund: async (id: string) => (await apiClient<{ data: SubscriptionRefund }>(`${BASE}/exceptions/${encodeURIComponent(id)}/confirm-refund`, post())).data,
  refunds: (f: { business_id?: string; per_page?: number } = {}) => apiClient<Paged<SubscriptionRefund>>(`${BASE}/refunds${qs(f)}`),

  // SuperAdmin subscription controls (docs/billing/SUBSCRIPTION_ADMIN_API.md). Every mutation carries an Idempotency-Key so a retry never repeats it.
  detail: async (businessId: string) => (await apiClient<{ data: SubscriptionAdminDetail }>(ctl(businessId))).data,
  assign: (businessId: string, p: { plan_version_id: string; reason: string }, key: string) => command(ctl(businessId), 'POST', p, key),
  cancelSubscription: (businessId: string, p: { mode: 'period_end' | 'immediate'; reason: string; lock_version: number; confirm_immediate?: boolean }, key: string) => command(ctl(businessId, '/cancel'), 'POST', p, key),
  uncancel: (businessId: string, p: { reason: string; lock_version: number }, key: string) => command(ctl(businessId, '/uncancel'), 'POST', p, key),
  complimentary: (businessId: string, p: { months: number; reason: string; lock_version: number }, key: string) => command(ctl(businessId, '/complimentary'), 'POST', p, key),
  planChangePreview: async (businessId: string, versionId: string, consent: boolean) =>
    (await apiClient<{ data: PlanChangePreview }>(ctl(businessId, `/plan-change/preview${qs({ plan_version_id: versionId, customer_consent: consent ? 1 : undefined })}`))).data,
  schedulePlanChange: (businessId: string, p: { plan_version_id: string; effective_start: string; reason: string; lock_version: number; confirm_price_delta_minor: number; consent_reference?: string }, key: string) =>
    command(ctl(businessId, '/plan-change'), 'POST', p, key),
  cancelPlanChange: (businessId: string, p: { reason: string; lock_version: number }, key: string) => command(ctl(businessId, '/plan-change'), 'DELETE', p, key),

  grants: async (businessId: string) => (await apiClient<{ data: FeatureGrant[] }>(`${BASE}/businesses/${encodeURIComponent(businessId)}/feature-grants`)).data,
  createGrant: async (businessId: string, payload: { feature_key: string; reason: string; expires_at: string }) =>
    (await apiClient<{ data: FeatureGrant }>(`${BASE}/businesses/${encodeURIComponent(businessId)}/feature-grants`, post(payload))).data,
  revokeGrant: async (businessId: string, grantId: string, reason: string) =>
    (await apiClient<{ data: FeatureGrant }>(`${BASE}/businesses/${encodeURIComponent(businessId)}/feature-grants/${encodeURIComponent(grantId)}`, { method: 'DELETE', body: JSON.stringify({ reason }) })).data,
};

export const SUB_KEYS = {
  payments: ['sub-payments'], payment: ['sub-payment'], invoices: ['sub-invoices'], invoice: ['sub-invoice'],
  exceptions: ['sub-exceptions'], refunds: ['sub-refunds'], grants: ['sub-grants'], detail: ['sub-detail'], business: ['superadmin-business-detail'],
} as const;
export const STATUS_KEY = ['sub-billing-status'] as const;

/** Wraps a mutation so a refused rollout control (409 SUBSCRIPTION_SERVICING_DISABLED) switches every mutating control off. */
function guarded<A extends unknown[], R>(fn: (...args: A) => Promise<R>) {
  return async (...args: A): Promise<R> => {
    try {
      return await fn(...args);
    } catch (error) {
      if (error instanceof ApiError && error.status === 409 && error.code === 'SUBSCRIPTION_SERVICING_DISABLED') servicingStore.markDisabled();
      throw error;
    }
  };
}

const refresh = (client: QueryClient) => {
  for (const key of Object.values(SUB_KEYS)) void client.invalidateQueries({ queryKey: key });
};

/**
 * Reads the rollout controls up front and keeps the servicing store in step with the server, so every mutating control is disabled and
 * explained BEFORE the admin tries it. A failed read changes nothing (the 409 handling in `guarded` stays the backstop).
 */
export function useServicingStatusSync() {
  const query = useQuery({ queryKey: STATUS_KEY, queryFn: subscriptionApi.status, refetchOnWindowFocus: true, staleTime: 15_000, retry: false });
  const enabled = query.data?.servicing_enabled;
  useEffect(() => {
    if (enabled === false) servicingStore.markDisabled();
    else if (enabled === true) servicingStore.reset();
  }, [enabled, query.dataUpdatedAt]);
  return query;
}

export const usePayments = (f: PaymentFilters) => useQuery({ queryKey: [...SUB_KEYS.payments, f], queryFn: () => subscriptionApi.payments(f), refetchOnWindowFocus: false });
export const usePayment = (id: string | null) => useQuery({ queryKey: [...SUB_KEYS.payment, id], queryFn: () => subscriptionApi.payment(id!), enabled: !!id });
export const useInvoice = (id: string | null | undefined) => useQuery({ queryKey: [...SUB_KEYS.invoice, id], queryFn: () => subscriptionApi.invoice(id!), enabled: !!id });
export const useBusinessInvoices = (businessId: string) => useQuery({ queryKey: [...SUB_KEYS.invoices, businessId], queryFn: () => subscriptionApi.invoices({ business_id: businessId, per_page: 25 }) });
export const useExceptions = (status: 'open' | 'resolved') => useQuery({ queryKey: [...SUB_KEYS.exceptions, status], queryFn: () => subscriptionApi.exceptions({ status, per_page: 50 }) });
export const useRefunds = () => useQuery({ queryKey: SUB_KEYS.refunds, queryFn: () => subscriptionApi.refunds({ per_page: 50 }) });
export const useSubscriptionDetail = (businessId: string) => useQuery({ queryKey: [...SUB_KEYS.detail, businessId], queryFn: () => subscriptionApi.detail(businessId), refetchOnWindowFocus: false });
export const useGrants = (businessId: string) => useQuery({ queryKey: [...SUB_KEYS.grants, businessId], queryFn: () => subscriptionApi.grants(businessId) });

/** Every mutation refreshes the queue, details, invoices, exceptions and the open business so the screen never shows stale money state. */
export function useSubscriptionMutations() {
  const client = useQueryClient();
  const opts = { onSettled: () => refresh(client) };
  return {
    verify: useMutation({ mutationFn: guarded(({ id, amountMinor }: { id: string; amountMinor: number }) => subscriptionApi.verify(id, amountMinor)), ...opts }),
    reject: useMutation({ mutationFn: guarded(({ id, reason }: { id: string; reason: string }) => subscriptionApi.reject(id, reason)), ...opts }),
    reverse: useMutation({ mutationFn: guarded(({ id, reason }: { id: string; reason: string }) => subscriptionApi.reverse(id, reason)), ...opts }),
    voidInvoice: useMutation({ mutationFn: guarded(({ id, reason }: { id: string; reason: string }) => subscriptionApi.voidInvoice(id, reason)), ...opts }),
    reactivation: useMutation({ mutationFn: guarded(({ businessId, reason }: { businessId: string; reason: string }) => subscriptionApi.reactivationInvoice(businessId, reason)), ...opts }),
    openException: useMutation({ mutationFn: guarded(subscriptionApi.openException), ...opts }),
    resolveException: useMutation({ mutationFn: guarded(({ id, ...payload }: { id: string; resolution: 'link' | 'refund' | 'dismiss'; reason?: string; invoice_id?: string; payment_method?: string; reference?: string }) => subscriptionApi.resolveException(id, payload)), ...opts }),
    confirmRefund: useMutation({ mutationFn: guarded((id: string) => subscriptionApi.confirmRefund(id)), ...opts }),
    assign: useMutation({ mutationFn: guarded(({ businessId, key, ...p }: { businessId: string; key: string; plan_version_id: string; reason: string }) => subscriptionApi.assign(businessId, p, key)), ...opts }),
    cancelSubscription: useMutation({ mutationFn: guarded(({ businessId, key, ...p }: { businessId: string; key: string; mode: 'period_end' | 'immediate'; reason: string; lock_version: number; confirm_immediate?: boolean }) => subscriptionApi.cancelSubscription(businessId, p, key)), ...opts }),
    uncancel: useMutation({ mutationFn: guarded(({ businessId, key, ...p }: { businessId: string; key: string; reason: string; lock_version: number }) => subscriptionApi.uncancel(businessId, p, key)), ...opts }),
    complimentary: useMutation({ mutationFn: guarded(({ businessId, key, ...p }: { businessId: string; key: string; months: number; reason: string; lock_version: number }) => subscriptionApi.complimentary(businessId, p, key)), ...opts }),
    schedulePlanChange: useMutation({ mutationFn: guarded(({ businessId, key, ...p }: { businessId: string; key: string; plan_version_id: string; effective_start: string; reason: string; lock_version: number; confirm_price_delta_minor: number; consent_reference?: string }) => subscriptionApi.schedulePlanChange(businessId, p, key)), ...opts }),
    cancelPlanChange: useMutation({ mutationFn: guarded(({ businessId, key, ...p }: { businessId: string; key: string; reason: string; lock_version: number }) => subscriptionApi.cancelPlanChange(businessId, p, key)), ...opts }),
    createGrant: useMutation({ mutationFn: guarded(({ businessId, ...payload }: { businessId: string; feature_key: string; reason: string; expires_at: string }) => subscriptionApi.createGrant(businessId, payload)), ...opts }),
    revokeGrant: useMutation({ mutationFn: guarded(({ businessId, grantId, reason }: { businessId: string; grantId: string; reason: string }) => subscriptionApi.revokeGrant(businessId, grantId, reason)), ...opts }),
  };
}
