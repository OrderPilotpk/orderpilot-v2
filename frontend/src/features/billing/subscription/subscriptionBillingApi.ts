import { apiBlob, apiClient, ApiError } from '../../../api/http';

/** Amounts are integer minor units (paisa). Every shape below is what Laravel returns; nothing here is derived on the client. */
export type SubscriptionState = 'trialing' | 'active' | 'grace' | 'expired' | 'cancelled';

export interface PlanSnapshot {
  plan_id: string; version_id: string; version: number; name: string; price_minor: number; currency: string; interval: string;
}

export interface OwnerSubscription {
  id: string;
  state: SubscriptionState;
  started_at: string | null;
  trial_ends_at: string | null;
  covered_until: string | null;
  /** End of the latest paid or complimentary period; null when nothing was ever paid (a trial is not paid). Absent on an older server. */
  paid_until?: string | null;
  grace_ends_at: string | null;
  cancel_at_period_end: boolean;
  cancel_effective_at: string | null;
  plan: PlanSnapshot | null;
  covering_period: { id: string; starts_at: string; ends_at: string; source: string } | null;
  scheduled_change: { plan: PlanSnapshot; effective_period_start: string | null } | null;
  flags: { invoice_open: boolean; payment_pending: boolean; cancel_at_period_end: boolean; in_grace: boolean; access_inactive: boolean };
}

export interface AiUsage {
  applies: boolean;
  limit: number | null;
  used_today: number | null;
  remaining: number | null;
  resets_at: string | null;
  timezone: string | null;
}

export interface OwnerSubscriptionOverview {
  billing_model: 'monthly_subscription' | 'payg' | 'legacy_weekly';
  subscription: OwnerSubscription | null;
  ai_usage: AiUsage | null;
  /** Whether subscription money actions (submitting a payment) are available. Reads and downloads always work. Absent on an older server: treated as available. */
  servicing?: { enabled: boolean };
}

export type SubscriptionPaymentStatus = 'pending_verification' | 'verified' | 'rejected' | 'reversed';

export interface SubscriptionInvoice {
  id: string;
  invoice_number: string;
  kind: string;
  status: 'open' | 'paid' | 'void';
  amount_minor: number;
  currency: string;
  plan_version_id: string;
  plan_name: string | null;
  plan_version: number | null;
  expected_period_start: string | null;
  issued_at: string | null;
  due_at: string | null;
  paid_at: string | null;
  terms_changed: boolean;
  void_reason: string | null;
  payment: { id: string; status: SubscriptionPaymentStatus } | null;
  has_receipt: boolean;
}

export interface SubscriptionPayment {
  id: string;
  invoice_id: string;
  invoice_number: string | null;
  amount_minor: number;
  currency: string;
  payment_method: string | null;
  external_reference: string | null;
  status: SubscriptionPaymentStatus;
  submitted_at: string | null;
  verified_at: string | null;
  rejected_at: string | null;
  reject_reason: string | null;
  reversed_at: string | null;
  reverse_reason: string | null;
  proof: { mime_type: string; size_bytes: number } | null;
  /** The coverage this payment actually activated (verified payments only). */
  activated_period?: { starts_at: string; ends_at: string } | null;
}

interface Envelope<T> { data: T; meta?: { current_page: number; last_page: number; per_page: number; total: number } }

export interface SubmitSubscriptionPaymentInput {
  invoiceId: string;
  amountMinor: number;
  receivingAccountId: string;
  reference: string;
  acceptedPlanVersionId: string;
  acceptedAmountMinor: number;
  termsAcknowledged: boolean;
  proof: File;
  idempotencyKey: string;
}

export type NoticeLanguage = 'en' | 'ur';
export interface NoticeLanguageSetting { language: NoticeLanguage; available: NoticeLanguage[] }

/** A published plan that includes a locked feature and everything it needs (Phase 7). Computed by Laravel from the published plans. */
export interface RecommendedPlan {
  slug: string; name: string; description: string | null; plan_id: string; plan_version_id: string; is_current: boolean;
  price: { amount_minor: number; currency: string; interval: string };
  features: { key: string; label: string }[];
}
export interface UpgradeRequest {
  id: string; feature: string; plan_version_id: string; status: 'pending' | 'handled' | 'declined' | 'withdrawn'; note: string | null; resolution_note: string | null;
}
export interface FeatureRecommendations { feature: string; label: string | null; description: string | null; plans: RecommendedPlan[]; pending_request: UpgradeRequest | null }

/** The owner's request to change billing model, in both directions. Readiness, the plans offered and the terms to accept all come from Laravel. */
export interface ModelTransitionNote { code: string; message: string }
export interface OwnerModelTransition { id: string; status: 'scheduled' | 'blocked' | 'failed' | 'executed' | 'cancelled' | 'superseded'; to_model: string; effective_at: string | null; is_pending: boolean; withdrawable?: boolean }
/** The published PAYG terms in force (what the owner accepts on the way to pay-as-you-go). */
export interface OwnerPaygTerms { commission_percent: string; max_fee_minor: number | null; minimum_topup_minor: number; currency: string; terms_version: string }
export interface OwnerModelTransitionState {
  current_model: string | null;
  /** The direction offered: 'payg' while on a monthly plan, 'monthly_subscription' while on pay-as-you-go. */
  to_model?: 'payg' | 'monthly_subscription';
  payg_terms_version?: string;
  payg_terms?: OwnerPaygTerms | null;
  /** PAYG -> monthly: the published public plans the owner may choose, and the version of the monthly pricing terms the consent is bound to. */
  plans?: RecommendedPlan[];
  pricing_terms_version?: string;
  enabled: boolean;
  effective_at: string | null;
  readiness: { eligible: boolean; blockers: ModelTransitionNote[]; advisories: ModelTransitionNote[] } | null;
  pending: OwnerModelTransition | null;
  /** PAYG -> monthly: when the first invoice falls due (now, or at the end of a running trial) and the grace end. Absent on an older server. */
  first_invoice?: { due_at: string | null; due_now: boolean; grace_ends_at: string | null } | null;
}

export const subscriptionBillingApi = {
  getModelTransition: async (): Promise<OwnerModelTransitionState> => (await apiClient<Envelope<OwnerModelTransitionState>>('/billing/subscription/model-transition')).data,
  requestModelTransition: async (idempotencyKey: string, paygTermsVersion: string): Promise<OwnerModelTransition> =>
    (await apiClient<Envelope<OwnerModelTransition>>('/billing/subscription/model-transition', { method: 'POST', body: JSON.stringify({ to_model: 'payg', consent: true, payg_terms_version: paygTermsVersion, idempotency_key: idempotencyKey }) })).data,
  requestMonthlyTransition: async (idempotencyKey: string, plan: RecommendedPlan, pricingTermsVersion: string): Promise<OwnerModelTransition> =>
    (await apiClient<Envelope<OwnerModelTransition>>('/billing/subscription/model-transition', {
      method: 'POST',
      body: JSON.stringify({ to_model: 'monthly_subscription', consent: true, plan_version_id: plan.plan_version_id, accepted_price_minor: plan.price.amount_minor, pricing_terms_version: pricingTermsVersion, idempotency_key: idempotencyKey }),
    })).data,
  withdrawModelTransition: async (id: string): Promise<OwnerModelTransition> =>
    (await apiClient<Envelope<OwnerModelTransition>>(`/billing/subscription/model-transition/${encodeURIComponent(id)}`, { method: 'DELETE' })).data,
  getRecommendations: async (feature: string): Promise<FeatureRecommendations> =>
    (await apiClient<Envelope<FeatureRecommendations>>(`/billing/subscription/recommendations?feature=${encodeURIComponent(feature)}`)).data,
  requestUpgrade: async (feature: string, planVersionId: string, note?: string): Promise<UpgradeRequest> =>
    (await apiClient<Envelope<UpgradeRequest>>('/billing/subscription/upgrade-requests', { method: 'POST', body: JSON.stringify({ feature, plan_version_id: planVersionId, ...(note ? { note } : {}) }) })).data,
  withdrawUpgrade: async (id: string): Promise<UpgradeRequest> =>
    (await apiClient<Envelope<UpgradeRequest>>(`/billing/subscription/upgrade-requests/${encodeURIComponent(id)}`, { method: 'DELETE' })).data,
  /** Self-service plan change: scheduled at the next renewal with the owner's acceptance of the shown price. No approval step. */
  changePlan: async (planVersionId: string, acceptedPriceMinor: number): Promise<OwnerSubscriptionOverview> =>
    (await apiClient<Envelope<OwnerSubscriptionOverview>>('/billing/subscription/plan-change', { method: 'POST', body: JSON.stringify({ plan_version_id: planVersionId, accepted_price_minor: acceptedPriceMinor, consent: true }) })).data,
  previewPlanChange: async (planVersionId: string): Promise<{ effective_start: string | null; price_delta_minor: number; direction: 'upgrade' | 'downgrade' | 'same_price' }> =>
    (await apiClient<Envelope<{ effective_start: string | null; price_delta_minor: number; direction: 'upgrade' | 'downgrade' | 'same_price' }>>(`/billing/subscription/plan-change/preview?plan_version_id=${encodeURIComponent(planVersionId)}`)).data,
  withdrawPlanChange: async (): Promise<OwnerSubscriptionOverview> =>
    (await apiClient<Envelope<OwnerSubscriptionOverview>>('/billing/subscription/plan-change', { method: 'DELETE' })).data,
  getNoticeLanguage: async (): Promise<NoticeLanguageSetting> => (await apiClient<Envelope<NoticeLanguageSetting>>('/billing/subscription/notice-language')).data,
  setNoticeLanguage: async (language: NoticeLanguage): Promise<NoticeLanguageSetting> =>
    (await apiClient<Envelope<NoticeLanguageSetting>>('/billing/subscription/notice-language', { method: 'PUT', body: JSON.stringify({ language }) })).data,
  cancelSubscription: async (): Promise<OwnerSubscriptionOverview> =>
    (await apiClient<Envelope<OwnerSubscriptionOverview>>('/billing/subscription/cancel', { method: 'POST', body: JSON.stringify({}) })).data,
  resumeSubscription: async (): Promise<OwnerSubscriptionOverview> =>
    (await apiClient<Envelope<OwnerSubscriptionOverview>>('/billing/subscription/uncancel', { method: 'POST', body: JSON.stringify({}) })).data,
  getOverview: async (): Promise<OwnerSubscriptionOverview> => (await apiClient<Envelope<OwnerSubscriptionOverview>>('/billing/subscription')).data,
  getInvoices: async (): Promise<SubscriptionInvoice[]> => (await apiClient<Envelope<SubscriptionInvoice[]>>('/billing/subscription/invoices?per_page=50')).data,
  getPayments: async (): Promise<SubscriptionPayment[]> => (await apiClient<Envelope<SubscriptionPayment[]>>('/billing/subscription/payments?per_page=50')).data,
  downloadInvoicePdf: (invoiceId: string): Promise<Blob> => apiBlob(`/billing/subscription/invoices/${encodeURIComponent(invoiceId)}/pdf`),
  downloadReceipt: (paymentId: string): Promise<Blob> => apiBlob(`/billing/subscription/payments/${encodeURIComponent(paymentId)}/receipt`),

  /** Multipart claim for one invoice. It never changes coverage: only a verification by OrderPilot does. */
  submitPayment: async (input: SubmitSubscriptionPaymentInput): Promise<SubscriptionPayment> => {
    const form = new FormData();
    form.append('amount_minor', String(input.amountMinor));
    form.append('receiving_account_id', input.receivingAccountId);
    form.append('reference', input.reference);
    form.append('accepted_plan_version_id', input.acceptedPlanVersionId);
    form.append('accepted_amount_minor', String(input.acceptedAmountMinor));
    form.append('terms_acknowledged', input.termsAcknowledged ? '1' : '0');
    form.append('proof', input.proof);
    return (await apiClient<Envelope<SubscriptionPayment>>(`/billing/subscription/invoices/${encodeURIComponent(input.invoiceId)}/payments`, {
      method: 'POST', body: form, headers: { 'Idempotency-Key': input.idempotencyKey },
    })).data;
  },
};

/** Saves a downloaded document through a temporary link (no new tab, nothing left behind). */
export function saveBlob(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = filename;
  document.body.appendChild(link);
  link.click();
  link.remove();
  window.setTimeout(() => URL.revokeObjectURL(url), 1000);
}

/** Opens the browser's print dialog for a downloaded PDF through a hidden frame (the same document as the download, so print and PDF never differ). */
export function printBlob(blob: Blob): void {
  if (blob.type !== 'application/pdf') return;   // only ever print a PDF, never an error body
  const url = URL.createObjectURL(blob);
  const frame = document.createElement('iframe');
  frame.setAttribute('aria-hidden', 'true');
  frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;';
  const cleanup = () => { frame.remove(); URL.revokeObjectURL(url); };
  frame.onload = () => {
    try { frame.contentWindow?.focus(); frame.contentWindow?.print(); } catch { window.open(url, '_blank', 'noopener'); return; }
    window.setTimeout(cleanup, 60_000);
  };
  frame.src = url;
  document.body.appendChild(frame);
}

const PAYMENT_ERRORS: Record<string, string> = {
  SUBSCRIPTION_PAYMENT_ALREADY_PENDING: 'A payment for this invoice has already been submitted and is waiting to be verified. You do not need to send it again.',
  SUBSCRIPTION_PAYMENT_AMOUNT_MISMATCH: 'The amount does not match this invoice. Reload the page and check the amount due.',
  SUBSCRIPTION_TERMS_CHANGED: 'The plan terms on this invoice changed. Reload the page, read the updated terms and confirm them again.',
  SUBSCRIPTION_SERVICING_DISABLED: 'Subscription payments cannot be submitted right now. Please try again later or contact OrderPilot support.',
  PAYMENT_REFERENCE_ALREADY_CLAIMED: 'This transaction reference has already been used. Check the reference on your payment receipt.',
  SUBSCRIPTION_PAYMENT_REFERENCE_INVALID: 'Enter the transaction reference from your payment receipt (at least 4 letters or numbers).',
  SUBSCRIPTION_PAYMENT_ACCOUNT_INVALID: 'That payment account is not available any more. Choose another one.',
  SUBSCRIPTION_INVOICE_NOT_OPEN: 'This invoice is no longer open, so it cannot be paid. Reload the page.',
  SUBSCRIPTION_INVOICE_NOT_FOUND: 'This invoice could not be found. Reload the page.',
  IDEMPOTENCY_KEY_CONFLICT: 'This request clashes with an earlier attempt. Reload the page and try again.',
  FORBIDDEN: 'Only the restaurant owner can submit a subscription payment.',
};

/** A plain, stable sentence for a payment-submission failure; never a raw code or a server stack. */
export function describePaymentError(error: unknown): string {
  if (error instanceof ApiError) {
    if (error.code && PAYMENT_ERRORS[error.code]) return PAYMENT_ERRORS[error.code];
    if (error.code?.startsWith('COMMERCIAL_PAYMENT_PROOF')) return 'The payment proof could not be accepted. Use a JPG, PNG, WebP or PDF file of at most 10 MB.';
    if (error.status === 403) return PAYMENT_ERRORS.FORBIDDEN;
    if (error.status === 429) return 'Too many attempts. Please wait a minute and try again.';
    if (error.status >= 500) return 'The payment could not be submitted because of a server problem. Please try again.';
  }
  const message = (error as { message?: string } | null)?.message?.replace(/^[A-Z][A-Z0-9_]{2,}:\s*/, '');
  return message && message.length < 300 ? message : 'The payment could not be submitted. Please check the details and try again.';
}
