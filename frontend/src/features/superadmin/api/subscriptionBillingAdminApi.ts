import { apiBlob, apiClient } from '../../../api/http';

export interface PageMeta { current_page: number; last_page: number; per_page: number; total: number }
export interface Page<T> { data: T[]; meta: PageMeta }
export interface MoneyBalance { currency: string; outstanding_minor: number }
export interface PlanVersion {
  plan_id: string; version_id: string; version: number; name: string | null; description: string | null;
  price_minor: number; currency: string; staff_limit: number; features: Record<string, unknown>;
  plan_active: boolean; plan_public: boolean; effective_from: string | null; effective_until: string | null;
  subscriber_count?: number;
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
  current_contract?: { id: string; effective_from: string | null; effective_until: string | null } | null;
  billing_status?: { state: string; state_label: string; billed_minor: number; collected_minor: number; outstanding_minor: number; due_today_minor: number; upcoming_minor: number; currency: string; paid_through_at: string | null; next_payment_due_at: string | null; current_invoice: { id: string; invoice_number: string; outstanding_minor: number; due_at: string | null } | null; pending_payment: { id: string; status: string } | null; policy_version: string | null } | null;
  access?: { new_managed_orders_allowed: boolean; ai_automation_allowed: boolean; restriction_reason: string | null; restriction_codes?: string[] };
  operational_hold?: boolean;
  active_staff_count?: number;
  staff_seat_limit?: number;
  recent_subscription_activity?: Array<{ id: string; action: string; actor_id: string | null; reason: string | null; created_at: string | null }>;
  subscription: SubscriptionBusiness | null;
  pending_verification_payments: number;
  outstanding_balances: MoneyBalance[];
}
export interface SubscriptionInvoice {
  id: string; invoice_number: string; subscription_id: string; plan_version_id: string;
  period_start: string | null; period_end: string | null; amount_minor: number; adjustments_minor: number;
  final_payable_minor: number; settled_minor: number; outstanding_minor: number; currency: string;
  invoice_status: 'finalized' | 'superseded' | 'voided' | 'void'; collection_status: 'unpaid' | 'partial' | 'paid' | 'superseded';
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
export interface InvoiceFilters { page?: number; per_page?: number; invoice_status?: 'finalized' | 'superseded' | 'voided' | 'void'; collection_status?: 'unpaid' | 'partial' | 'paid' | 'superseded'; outstanding_only?: boolean; period_start?: string; period_end?: string }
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
export interface PlanChangeRecord { id: string; from_version_id: string; to_version_id: string; effective_at: string; business_timezone: string; status: string; reason: string }
export interface PlanChangePreview {
  current_plan: { plan_id: string; version_id: string; name: string | null; price_minor: number; currency: string; staff_limit: number; features: Record<string, boolean> } | null;
  target_plan: { plan_id: string; version_id: string; name: string | null; price_minor: number; currency: string; staff_limit: number; features: Record<string, boolean> } | null;
  active_staff: number; staff_over_target_limit: number | null; features_gained: string[]; features_lost: string[];
  effective_at: string | null; paid_through: string | null; business_timezone: string; existing_renewal_invoices: Array<{ id: string; status: string }>;
  payment_claims: Array<{ id: string; status: string }>; financially_safe: boolean; blocking_reason: string | null; state_version: string;
}
export interface BillingModelSwitchPreview {
  business_id: string; current_model: 'pay_per_order' | 'monthly_subscription' | null;
  target_model: 'pay_per_order' | 'monthly_subscription'; business_timezone: string;
  effective_at: string | null; effective_rule: string; financially_safe: boolean;
  blocking_reasons: string[]; state_version: string;
  plan_version?: { id: string; name: string | null; price_minor: number; currency: string } | string | null;
  ppo_pricing?: { id: string; rate_basis_points: number; currency: string } | null;
  ppo_cutoff?: { period_start?: string; cutoff_exclusive?: string; candidate_order_ids?: string[]; missing_entry_order_ids?: string[]; unresolved_entry_order_ids?: string[]; proposed_statement_payable_minor?: number | null; existing_finalized_balances?: unknown[] } | null;
  ppo_outstanding?: Array<{ currency: string; outstanding_minor: number }>; monthly_outstanding?: Array<{ invoice_id: string; currency: string; outstanding_minor: number }>;
}
export interface OperationalHoldPreview {
  business_id: string; billing_model: string; currently_held: boolean; proposed_held: boolean;
  previewed_at: string; effective_rule: string;
  current_access: { allowed: boolean; reason_code: string | null; restriction_codes?: string[] };
  proposed_access: { allowed: boolean; reason_code: string | null; restriction_codes?: string[] };
  current_ai_access: { allowed: boolean; reason_code: string | null; restriction_codes?: string[] };
  proposed_ai_access: { allowed: boolean; reason_code: string | null; restriction_codes?: string[] };
  security_suspended: boolean; can_confirm: boolean; blocking_reason: string | null; state_version: string;
}
export interface BusinessBillingAuditEvent {
  id: string; source: 'commercial' | 'subscription'; action: string;
  actor: { id: string | null; name: string | null; email: string | null };
  reason: string | null; effective_at: string | null; created_at: string | null;
  before: Record<string, unknown> | null; after: Record<string, unknown> | null;
}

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
  previewOperationalHold: async (businessId: string, hold: boolean) => (await apiClient<{ data: OperationalHoldPreview }>(`/superadmin/subscription-billing/businesses/${businessId}/operational-hold/preview`, { method: 'POST', body: JSON.stringify({ hold }) })).data,
  confirmOperationalHold: async (businessId: string, body: { hold: boolean; reason: string; idempotency_key: string; state_version: string }) => (await apiClient<{ data: { idempotent_replay: boolean; held: boolean; access: { allowed: boolean; reason_code: string | null }; ai_access: { allowed: boolean; reason_code: string | null } } }>(`/superadmin/subscription-billing/businesses/${businessId}/operational-hold/confirm`, { method: 'POST', body: JSON.stringify(body) })).data,
  billingAudit: async (businessId: string, page = 1, perPage = 20) => apiClient<Page<BusinessBillingAuditEvent>>(`/superadmin/subscription-billing/businesses/${businessId}/audit?page=${page}&per_page=${perPage}`),
  previewTrialExtension: async (businessId: string, newTrialEndsOn: string) => (await apiClient<{ data: TrialExtensionPreview }>(`/superadmin/subscription-billing/businesses/${businessId}/trial-extension/preview`, { method: 'POST', body: JSON.stringify({ new_trial_ends_on: newTrialEndsOn }) })).data,
  confirmTrialExtension: async (businessId: string, payload: { new_trial_ends_on: string; reason: string; idempotency_key: string; state_version: string }) => (await apiClient<{ data: { idempotent_replay: boolean; subscription_id: string; trial_ends_at: string } }>(`/superadmin/subscription-billing/businesses/${businessId}/trial-extension/confirm`, { method: 'POST', body: JSON.stringify(payload) })).data,
  pendingPlanChange: async (businessId: string) => (await apiClient<{ data: PlanChangeRecord | null }>(`/superadmin/subscription-billing/businesses/${businessId}/plan-change`)).data,
  previewPlanChange: async (businessId: string, targetVersionId: string) => (await apiClient<{ data: PlanChangePreview }>(`/superadmin/subscription-billing/businesses/${businessId}/plan-change/preview`, { method: 'POST', body: JSON.stringify({ target_version_id: targetVersionId }) })).data,
  confirmPlanChange: async (businessId: string, payload: { target_version_id: string; reason: string; idempotency_key: string; state_version: string }) => (await apiClient<{ data: PlanChangeRecord }>(`/superadmin/subscription-billing/businesses/${businessId}/plan-change/confirm`, { method: 'POST', body: JSON.stringify(payload) })).data,
  cancelPlanChange: async (businessId: string, changeId: string, reason: string) => (await apiClient<{ data: PlanChangeRecord }>(`/superadmin/subscription-billing/businesses/${businessId}/plan-change/${changeId}/cancel`, { method: 'POST', body: JSON.stringify({ reason }) })).data,
  previewModelSwitch: async (businessId: string, targetModel: 'pay_per_order' | 'monthly_subscription', planVersionId?: string) => (await apiClient<{ data: BillingModelSwitchPreview }>(`/superadmin/subscription-billing/businesses/${businessId}/model-switch/preview`, { method: 'POST', body: JSON.stringify({ target_model: targetModel, plan_version_id: planVersionId || null }) })).data,
  confirmModelSwitch: async (businessId: string, payload: { target_model: 'pay_per_order' | 'monthly_subscription'; plan_version_id?: string | null; reason: string; idempotency_key: string; state_version: string }) => (await apiClient<{ data: { effective_at: string; target_model: string } }>(`/superadmin/subscription-billing/businesses/${businessId}/model-switch/confirm`, { method: 'POST', body: JSON.stringify(payload) })).data,
  invoices: async (businessId: string, filters: InvoiceFilters = {}) => apiClient<Page<SubscriptionInvoice>>(`/superadmin/subscription-billing/businesses/${businessId}/invoices?${query({ ...filters, per_page: filters.per_page ?? 20 })}`),
  invoice: async (businessId: string, invoiceId: string) => (await apiClient<{ data: SubscriptionInvoice }>(`/superadmin/subscription-billing/businesses/${businessId}/invoices/${invoiceId}`)).data,
  plans: async () => (await apiClient<{ data: PlanVersion[] }>('/superadmin/subscription-billing/plans')).data,
  plan: async (planId: string) => (await apiClient<{ data: AdminPlanDetail }>(`/superadmin/subscription-billing/plans/${planId}`)).data,
  planSubscribers: async (planId: string, page = 1) => apiClient<Page<PlanSubscriber>>(`/superadmin/subscription-billing/plans/${planId}/subscribers?${query({ page, per_page: 20 })}`),
  createPlan: async (payload: CreatePlanPayload) => (await apiClient<{ data: AdminPlanDetail }>('/superadmin/subscription-billing/plans', { method: 'POST', body: JSON.stringify(payload) })).data,
  updatePlan: async (planId: string, payload: UpdatePlanPayload) => (await apiClient<{ data: AdminPlanDetail }>(`/superadmin/subscription-billing/plans/${planId}`, { method: 'PATCH', body: JSON.stringify(payload) })).data,
  createVersion: async (planId: string, payload: CreatePlanVersionPayload) => (await apiClient<{ data: AdminPlanDetail }>(`/superadmin/subscription-billing/plans/${planId}/versions`, { method: 'POST', body: JSON.stringify(payload) })).data,
  publishPlan: async (planId: string) => (await apiClient<{ data: AdminPlanDetail }>(`/superadmin/subscription-billing/plans/${planId}/publish`, { method: 'POST' })).data,
  unpublishPlan: async (planId: string) => (await apiClient<{ data: AdminPlanDetail }>(`/superadmin/subscription-billing/plans/${planId}/unpublish`, { method: 'POST' })).data,
  archivePlan: async (planId: string) => (await apiClient<{ data: AdminPlanDetail }>(`/superadmin/subscription-billing/plans/${planId}/archive`, { method: 'POST' })).data,
  payments: async (filters: SubscriptionPaymentFilters = {}) => apiClient<Page<SubscriptionPayment>>(`/superadmin/subscription-billing/payments?${query({ ...filters, submitted_from: paymentDateBoundary(filters.submitted_from, false), submitted_to: paymentDateBoundary(filters.submitted_to, true), per_page: filters.per_page ?? 20 })}`),
  payment: async (paymentId: string) => (await apiClient<{ data: SubscriptionPayment }>(`/superadmin/subscription-billing/payments/${paymentId}`)).data,
  paymentProof: (paymentId: string) => apiBlob(`/superadmin/subscription-billing/payments/${paymentId}/proof`),
  verifyPayment: async (paymentId: string, allocations: Array<{ invoice_id: string; amount_minor: number }>) => (await apiClient<{ data: SubscriptionPayment }>(`/superadmin/subscription-billing/payments/${paymentId}/verify`, { method: 'POST', body: JSON.stringify({ allocations }) })).data,
  rejectPayment: async (paymentId: string, reason: string) => (await apiClient<{ data: SubscriptionPayment }>(`/superadmin/subscription-billing/payments/${paymentId}/reject`, { method: 'POST', body: JSON.stringify({ reason }) })).data,
  reversePayment: async (paymentId: string, reason: string) => (await apiClient<{ data: SubscriptionPayment }>(`/superadmin/subscription-billing/payments/${paymentId}/reverse`, { method: 'POST', body: JSON.stringify({ reason }) })).data,
};

export interface TrialExtensionPreview {
  business_id: string;
  subscription_id: string | null;
  current_trial_started_at: string | null;
  current_trial_ends_at: string | null;
  proposed_trial_ends_at: string | null;
  proposed_trial_ends_on: string;
  business_timezone: string;
  billing_model: string;
  billing_status: { state: string; label: string };
  access_status: { allowed: boolean; reason: string | null };
  access_impact: { trial_eligible_through: string | null; business_is_active: boolean; business_status_will_change: false; explanation: string };
  amount_due_now_minor: number;
  upcoming_amount_minor: number;
  currency: string;
  invoice_impact: {
    current_invoice: { id: string; invoice_number: string; invoice_status: string; amount_minor: number; currency: string; due_at: string | null; period_start: string | null; period_end: string | null; settled_minor: number; outstanding_minor: number } | null;
    replacement_invoice: { amount_minor: number; currency: string; due_at: string | null; period_start: string | null; period_end: string | null; plan_version_id: string; policy_version: string; policy_explanation: string; proration: Record<string, unknown> } | null;
    conflicting_invoice: { id: string; invoice_number: string; due_at: string | null } | null;
    overlaps_existing_paid_coverage: boolean;
    invoices_will_be_modified: boolean;
    impact: string;
  };
  proposed_paid_period_start: string | null;
  proposed_paid_period_end: string | null;
  proposed_billing_anchor_day: number | null;
  financially_safe: boolean;
  blocking_reason: string | null;
  state_version: string;
}

export interface AdminPlanVersionItem {
  id: string;
  version: number;
  price_minor: number;
  currency: string;
  staff_limit: number;
  features: Record<string, boolean>;
  effective_from: string | null;
  effective_until: string | null;
  reason: string;
  created_by: string | null;
  creator?: {
    id: string;
    name: string;
    email: string;
  } | null;
  created_at: string | null;
}

export interface AdminPlanDetail {
  id: string;
  name: string;
  slug: string;
  description: string | null;
  currency: string;
  price_minor: number | null;
  price_monthly: number | null;
  max_staff_users: number | null;
  staff_limit: number | null;
  features: Record<string, boolean>;
  is_active: boolean;
  is_public: boolean;
  subscriber_count: number;
  current_version: PlanVersion | null;
  versions: AdminPlanVersionItem[];
}

export interface CreatePlanPayload {
  name: string;
  slug: string;
  description?: string;
  price_minor: number;
  currency?: string;
  staff_limit: number;
  features: Record<string, boolean>;
  is_public?: boolean;
  is_active?: boolean;
  effective_from?: string;
  reason: string;
}
export interface PlanSubscriber {
  business: { id: string; name: string; slug: string };
  status: SubscriptionSummary['status'];
  plan_version: PlanVersion | null;
  current_period_end: string | null;
}

export interface UpdatePlanPayload {
  name?: string;
  description?: string | null;
  is_public?: boolean;
  is_active?: boolean;
}

export interface CreatePlanVersionPayload {
  price_minor: number;
  currency?: string;
  staff_limit: number;
  features: Record<string, boolean>;
  effective_from?: string;
  reason: string;
}

export interface GroupedPlan {
  plan_id: string;
  name: string;
  description: string | null;
  plan_active: boolean;
  plan_public: boolean;
  status: 'published' | 'draft' | 'archived';
  currentVersion: PlanVersion | null;
  upcomingVersion: PlanVersion | null;
  allVersions: PlanVersion[];
}

export interface FeatureDefinition {
  key: string;
  name: string;
  description: string;
  category: 'core' | 'ai' | 'ordering' | 'communication';
}

export const KNOWN_FEATURES: FeatureDefinition[] = [
  {
    key: 'ai_bot',
    name: 'AI Assistant',
    description: 'Autonomous customer ordering and query handling powered by Gemini',
    category: 'ai',
  },
  {
    key: 'whatsapp_gateway',
    name: 'WhatsApp Gateway',
    description: 'Direct customer chat routing and messaging via WhatsApp',
    category: 'communication',
  },
  {
    key: 'baileys_gateway',
    name: 'Baileys Gateway',
    description: 'QR-linked multi-device WhatsApp gateway connectivity',
    category: 'communication',
  },
  {
    key: 'meta_cloud_api',
    name: 'Meta Cloud API',
    description: 'Official Meta WhatsApp Business Cloud API connectivity',
    category: 'communication',
  },
  {
    key: 'table_ordering',
    name: 'Table Ordering',
    description: 'QR dine-in digital menu and instant table ordering capability',
    category: 'ordering',
  },
  {
    key: 'voice_ordering',
    name: 'Voice Ordering',
    description: 'Speech-to-text audio note parsing and automated order creation',
    category: 'ordering',
  },
  {
    key: 'catalog_sync',
    name: 'Catalog Sync',
    description: 'Real-time multi-channel digital menu synchronization',
    category: 'core',
  },
  {
    key: 'order_placement',
    name: 'Order Placement',
    description: 'Direct cart checkout and order receipt dispatch',
    category: 'core',
  },
  {
    key: 'analytics',
    name: 'Analytics',
    description: 'Sales velocity, customer retention, and peak hour performance metrics',
    category: 'core',
  },
  {
    key: 'knowledge_faqs',
    name: 'Knowledge FAQs',
    description: 'Vector embeddings and retrieval grounding for custom restaurant FAQs',
    category: 'ai',
  },
  {
    key: 'broadcast',
    name: 'Broadcast',
    description: 'Segmented customer notifications and campaign messaging',
    category: 'communication',
  },
  {
    key: 'menu_flyer_processing',
    name: 'Menu Flyer Processing',
    description: 'Automated AI vision extraction from printed flyers and photo menus',
    category: 'ai',
  },
  {
    key: 'priority_support',
    name: 'Priority Support',
    description: 'Dedicated technical assistance and platform SLA guarantees',
    category: 'core',
  },
];

export function groupPlanVersions(versions: PlanVersion[], now: Date = new Date()): GroupedPlan[] {
  const groups = new Map<string, PlanVersion[]>();
  for (const v of versions) {
    const list = groups.get(v.plan_id) || [];
    list.push(v);
    groups.set(v.plan_id, list);
  }

  const result: GroupedPlan[] = [];

  for (const [planId, list] of groups.entries()) {
    const sorted = [...list].sort((a, b) => b.version - a.version);

    const currentVersion = sorted.find((v) => {
      const from = v.effective_from ? new Date(v.effective_from) : null;
      const until = v.effective_until ? new Date(v.effective_until) : null;
      const isStarted = !from || from <= now;
      const isNotEnded = !until || until > now;
      return isStarted && isNotEnded;
    }) || null;

    const upcomingVersions = sorted.filter((v) => {
      const from = v.effective_from ? new Date(v.effective_from) : null;
      return from && from > now;
    }).sort((a, b) => (new Date(a.effective_from!).getTime() - new Date(b.effective_from!).getTime()));

    const upcomingVersion = upcomingVersions[0] || null;

    const rep = currentVersion || sorted[0];

    const plan_active = rep?.plan_active ?? false;
    const plan_public = rep?.plan_public ?? false;

    let status: 'published' | 'draft' | 'archived' = 'draft';
    if (!plan_active) {
      status = 'archived';
    } else if (plan_public) {
      status = 'published';
    }

    result.push({
      plan_id: planId,
      name: rep?.name || planId,
      description: rep?.description || null,
      plan_active,
      plan_public,
      status,
      currentVersion,
      upcomingVersion,
      allVersions: sorted,
    });
  }

  return result.sort((a, b) => {
    const statusOrder = { published: 0, draft: 1, archived: 2 };
    if (statusOrder[a.status] !== statusOrder[b.status]) {
      return statusOrder[a.status] - statusOrder[b.status];
    }
    return a.name.localeCompare(b.name);
  });
}

export function formatPkrMinor(minor: number | null | undefined): string {
  if (minor === null || minor === undefined) return '—';
  const major = minor / 100;
  return `Rs. ${major.toLocaleString('en-PK', { minimumFractionDigits: minor % 100 === 0 ? 0 : 2, maximumFractionDigits: 2 })}`;
}

export function parsePkrToMinor(input: string | number): number | null {
  const str = String(input).trim();
  if (!str) return null;
  if (!/^\d+(\.\d{1,2})?$/.test(str)) return null;
  const parts = str.split('.');
  const whole = parseInt(parts[0], 10);
  if (isNaN(whole) || whole < 0) return null;
  const fraction = parts[1] ? parts[1].padEnd(2, '0') : '00';
  const minor = whole * 100 + parseInt(fraction.slice(0, 2), 10);
  if (!Number.isSafeInteger(minor) || minor > Number.MAX_SAFE_INTEGER) return null;
  return minor;
}

export function minorToDecimalString(minor: number | null | undefined): string {
  if (minor === null || minor === undefined || isNaN(minor)) return '';
  const major = minor / 100;
  return minor % 100 === 0 ? String(major) : major.toFixed(2);
}
