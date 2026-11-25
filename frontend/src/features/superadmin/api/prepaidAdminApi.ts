import { apiClient } from '../../../api/http';
import type { CommercialAuditLog } from './commercialBillingAdminApi';

/**
 * Phase 9 — SuperAdmin PAYG controls. Reads of the PAYG cohort (overview, restaurants, one restaurant's ledger-explained detail,
 * billing flags) plus clients for the Phase 5/6/7 SuperAdmin endpoints that had no screen yet. Amounts are integer paisa.
 *
 * PAYG pricing history and per-restaurant pricing versions are read through the EXISTING commercialBillingAdminApi (paygPricing,
 * pricing); nothing here duplicates them.
 *
 * Mutations here are only the two finance-incident actions (acknowledge / resolve): they move no money and are audited and
 * idempotent on the server. Top-up verification, refunds and pricing changes keep their existing screens and endpoints.
 */
const BASE = '/superadmin/commercial-billing';

export type PageMeta = { current_page: number; last_page: number; per_page: number; total: number };

export type PaygCohort = 'all' | 'trial' | 'post_trial' | 'no_available' | 'negative' | 'grace' | 'paused' | 'suspended' | 'incident' | 'mismatch' | 'no_stored_pricing' | 'pricing_unavailable';
export type PaygSort = 'name' | 'balance' | 'available' | 'trial_ends_at';
export type Anomaly = 'negative_balance' | 'ledger_mismatch' | 'no_stored_pricing' | 'pricing_unavailable' | 'suspended_but_funded' | 'outstanding_incident';

export interface PaygOverview {
  generated_at: string;
  lifecycle: { mode: string; tracking: boolean; enforcing: boolean; grace_configured: boolean };
  cohorts: { payg_total: number; legacy_weekly: number; trial_active: number; trial_ended: number; no_trial_dates: number; no_available_after_trial: number; suspended: number };
  wallet_health: { negative_count: number; negative_total_minor: number };
  access_states_recorded: { healthy: number; grace: number; paused: number; not_tracked: number };
  incidents: { open: number; acknowledged: number; cleared_unresolved: number; resolved: number; outstanding: number };
  topups_pending: { count: number; total_minor: number; oldest_submitted_at: string | null };
  platform_pricing: { available: boolean; version: number | null; commission_basis_points: number | null; source: string | null };
  anomalies: { no_stored_pricing: number; pricing_unavailable: number; ledger_mismatch: number; ledger_mismatch_deleted: number; negative_balance: number; suspended_but_funded: number; expired_addons: number };
}

export interface AccessDecision {
  state: string;
  reason_code: string;
  enforced: boolean;
  grace_started_at: string | null;
  grace_ends_at: string | null;
  public_ordering: { table_qr?: boolean; web?: boolean };
  mode?: string;
  grace_hours?: number | null;
  available_minor?: number | null;
  admission_floor_minor?: number | null;
}

export interface PaygRestaurantRow {
  id: string;
  name: string;
  slug: string;
  timezone: string | null;
  approval_status: string;
  is_active: boolean;
  trial: { state: 'active' | 'ended' | 'none'; ends_at: string | null };
  wallet: { balance_minor: number; reserved_minor: number; available_minor: number };
  pending_topups: { count: number; total_minor: number };
  commission: { current_basis_points: number | null; after_trial_basis_points: number | null };
  access: AccessDecision | null;
  incident: { id: string; status: IncidentStatus; opened_at: string | null } | null;
  anomalies: Anomaly[];
}

export interface PaygRestaurantFilters { search?: string; cohort?: PaygCohort; sort?: PaygSort; direction?: 'asc' | 'desc'; per_page?: number; page?: number }

export interface CommissionTerms {
  rate_basis_points: number; minimum_fee_minor: number | null; maximum_fee_minor: number | null; eligible_value_components: string[];
  billable_sources: string[]; source: string;
  billable_channels?: { key: string; label: string }[]; free_channels?: { key: string; label: string }[]; channels_sentence?: string;
  discount_basis?: 'after_discount' | 'before_discount'; discount_basis_sentence?: string; effective_from: string | null; effective_until: string | null;
}

export interface PaygDetail {
  generated_at: string;
  business: { id: string; name: string; slug: string; timezone: string; approval_status: string; is_active: boolean; suspension: { reason: string | null; notes: string | null; suspended_at: string | null } | null };
  billing_mode: 'prepaid_payg' | 'legacy_weekly';
  is_prepaid: boolean;
  pricing: { stored_version_in_force: boolean; effective: null | { source: string | null; stored: boolean; rate_basis_points: number } };
  trial: { state: 'active' | 'ended' | 'none'; started_at: string | null; ends_at: string | null };
  wallet: { currency: string; balance_minor: number; reserved_minor: number; available_minor: number };
  ledger: {
    entries: number; derived_balance_minor: number; derived_reserved_minor: number;
    breakdown: { topup_credits_minor: number; topup_reversals_minor: number; commission_debits_minor: number; commission_refunds_minor: number; addon_debits_minor: number; addon_refunds_minor: number };
    active_holds: { count: number; total_minor: number };
    integrity: { ok: boolean; issues: string[] };
    matches_wallet: boolean;
  };
  topups: {
    pending: { count: number; total_minor: number; oldest_submitted_at: string | null };
    verified: { count: number; total_minor: number }; rejected: { count: number; total_minor: number }; reversed: { count: number; total_minor: number };
  };
  commission: { current: CommissionTerms | null; after_trial: CommissionTerms | null };
  access: AccessDecision;
  incidents: { total: number; outstanding: number; latest: FinanceIncident | null };
}

export type IncidentStatus = 'open' | 'acknowledged' | 'cleared' | 'resolved';

export interface FinanceIncident {
  id: string;
  business_id: string;
  kind: string;
  status: IncidentStatus;
  outstanding: boolean;
  opening_balance_minor: number;
  opening_wallet_transaction_id: string | null;
  opening_cause: 'identified' | 'unresolved';
  detected_balance_minor: number;
  opened_at: string | null;
  acknowledged_at: string | null;
  acknowledged_by_id: string | null;
  acknowledgement_note: string | null;
  cleared_at: string | null;
  clearing_balance_minor: number | null;
  clearing_wallet_transaction_id: string | null;
  clearing_cause: 'identified' | 'unresolved' | null;
  resolved_at: string | null;
  resolved_by_id: string | null;
  resolution_reason: string | null;
  business_name?: string | null;
  current_balance_minor?: number | null;
}

export type IncidentQueueStatus = 'unresolved' | 'outstanding' | 'open' | 'acknowledged' | 'cleared' | 'resolved';

export interface AccessTransition {
  sequence: number; from_state: string; to_state: string; reason_code: string; trigger: string; grace_started_at: string | null; grace_ends_at: string | null;
  grace_hours: number | null; policy_mode: string; available_minor: number; admission_floor_minor: number | null; wallet_transaction_id: string | null; occurred_at: string;
}

export interface AccessLifecycleView {
  business: { id: string; name: string; is_active: boolean };
  policy: { mode: string; grace_hours: number | null; policy_configured: boolean; enforcing: boolean; storefront: Record<string, Record<string, string>> };
  commercial_access: AccessDecision;
  transitions: AccessTransition[];
  finance_incidents: FinanceIncident[];
}

export type EntitlementState = 'core' | 'trial' | 'paid_addon' | 'not_purchased' | 'administratively_denied' | 'unavailable';

export interface EntitlementsView {
  business: { id: string; name: string };
  billing_model: string;
  features: Array<{ feature: string; name: string; state: EntitlementState; allowed: boolean; source: string; reason_code: string | null; addon_sku: string | null; ends_at: string | null }>;
  addon_periods: Array<{ id: string; sku: string; kind: string; amount_minor: number; currency: string; period_starts_at: string; period_ends_at: string; wallet_transaction_id: string | null; catalog_version_id: string }>;
}

export interface CatalogVersion {
  sku: string; version: number; name: string; features: string[]; status: string; price_minor: number | null; currency: string; period_days: number | null;
  effective_from: string | null; approval_reference: string | null; sellable?: boolean; recorded_by_id?: string; created_at?: string | null;
}

export interface CatalogView {
  addon_purchases_enabled: boolean;
  features: Array<{ feature: string; name: string; tier: string }>;
  skus: CatalogVersion[];
  versions: CatalogVersion[];
}

export interface WhatsAppNumberAdmin {
  phone_number_id: string; delivered: number; free: number; billable: number; unknown_pricing: number; conflicting_pricing: number; failed_not_delivered: number;
  owners_seen: string[];
  /** Delivered messages by Meta pricing category (service, utility, ...). Optional: older payloads omit it. */
  delivered_by_category?: Record<string, number>;
  months: Record<string, { allowance_limit: number; service_delivered: number; allowance_used: number; allowance_remaining: number; evidence_complete: boolean }>;
  cost: { by_currency: Record<string, string>; estimated_complete: boolean; unresolved_market: number; unresolved_category: number; unresolved_rate: number };
}

export interface WhatsAppUsageAdmin {
  period: { start: string; end: string; semantics: string };
  business: { id: string; name: string };
  basis: 'estimated';
  invoice_verified: false;
  usage: {
    numbers: WhatsAppNumberAdmin[];
    evidence_coverage: { status: string; complete: boolean; note?: string | null };
    orderpilot_borne: { estimated_pkr: string; billable_messages: number; priced_messages: number; unpriced_messages: number; unconverted_messages: number; undetermined_messages: number; complete: boolean };
    unknown_owner_billable_messages: number;
    unknown_owner_undetermined_messages: number;
    unresolved_messages: number;
  };
}

/** GET whatsapp-usage: every restaurant with captured usage in the period (restaurants with none are absent, never zero-filled). */
export interface WhatsAppUsageIndex {
  period: { start: string; end: string; semantics: string };
  basis: 'estimated';
  invoice_verified: false;
  evidence_coverage: WhatsAppUsageAdmin['usage']['evidence_coverage'];
  restaurants: Array<WhatsAppUsageAdmin['usage'] & { business: { id: string; name: string | null } }>;
}

export interface ContributionView {
  period: { start: string; end: string };
  notes: Record<string, string>;
  restaurant: null | {
    billing_model: string;
    commission: { payg: { gross: Money; refunded: Money; net: Money } };
    ai_cost: { basis: string; invoice_verified: boolean; all_captured_managed_costs_resolved: boolean; estimated: Money };
    contribution: Money & { excluded: boolean; exclusion_reason: string | null; ai_costs_resolved: boolean };
    meta_cost: { basis: string; invoice_verified: boolean; orderpilot_borne_estimated: Money; all_evidence_resolved: boolean; evidence_coverage: string };
    contribution_after_ai_and_meta: Money & { excluded: boolean; exclusion_reason: string | null; costs_resolved: boolean };
    wallet_topups_received: Money;
  };
}

interface Money { minor: number | null; formatted: string | null; currency: string }

export interface BillingConfigItem { key: string; label: string; kind: 'switch' | 'setting'; value: boolean | string | number | null; state: 'on' | 'off' | 'value' | 'not_configured'; note: string }
export interface BillingConfigView {
  items: BillingConfigItem[];
  facts: { addon_catalog_versions: number; addon_catalog_versions_approved: number; addon_skus_sellable_now: number; meta_pass_through: string; automatic_addon_renewal: string };
  notes: string[];
}

export interface WhatsAppRate { id: string; market: string; category: string; currency: string; rate: string; effective_from: string; source_reference: string; notes: string | null }

const qs = (params: Record<string, string | number | boolean | undefined | null>): string => {
  const search = new URLSearchParams();
  for (const [key, value] of Object.entries(params)) {
    if (value !== undefined && value !== null && value !== '') search.set(key, String(value));
  }
  return search.toString();
};

export const prepaidAdminApi = {
  overview: async (): Promise<PaygOverview> => (await apiClient<{ data: PaygOverview }>(`${BASE}/prepaid/overview`)).data,

  restaurants: async (filters: PaygRestaurantFilters = {}): Promise<{ data: PaygRestaurantRow[]; meta: PageMeta }> =>
    apiClient<{ data: PaygRestaurantRow[]; meta: PageMeta }>(`${BASE}/prepaid/restaurants?${qs({ per_page: 25, ...filters })}`),

  detail: async (businessId: string): Promise<PaygDetail> => (await apiClient<{ data: PaygDetail }>(`${BASE}/businesses/${businessId}/prepaid-detail`)).data,

  config: async (): Promise<BillingConfigView> => (await apiClient<{ data: BillingConfigView }>(`${BASE}/prepaid/config`)).data,

  catalog: async (): Promise<CatalogView> => (await apiClient<{ data: CatalogView }>(`${BASE}/addon-catalog`)).data,

  whatsappRates: async (): Promise<WhatsAppRate[]> => (await apiClient<{ data: WhatsAppRate[] }>(`${BASE}/whatsapp-rates`)).data,

  accessLifecycle: async (businessId: string): Promise<AccessLifecycleView> => (await apiClient<{ data: AccessLifecycleView }>(`${BASE}/businesses/${businessId}/access-lifecycle`)).data,

  entitlements: async (businessId: string): Promise<EntitlementsView> => (await apiClient<{ data: EntitlementsView }>(`${BASE}/businesses/${businessId}/entitlements`)).data,

  whatsappUsage: async (businessId: string, period?: { start: string; end: string }): Promise<WhatsAppUsageAdmin> =>
    (await apiClient<{ data: WhatsAppUsageAdmin }>(`${BASE}/whatsapp-usage/businesses/${businessId}?${qs({ period_start: period?.start, period_end: period?.end })}`)).data,

  /** Read-only, one request per UTC month (server caps a period at 366 days, returns every restaurant with usage, no pagination). */
  whatsappUsageIndex: async (period: { start: string; end: string }): Promise<WhatsAppUsageIndex> =>
    (await apiClient<{ data: WhatsAppUsageIndex }>(`${BASE}/whatsapp-usage?${qs({ period_start: period.start, period_end: period.end })}`)).data,

  contribution: async (businessId: string): Promise<ContributionView> =>
    (await apiClient<{ data: ContributionView }>(`${BASE}/contribution/businesses/${businessId}`)).data,

  audit: async (businessId: string, page = 1) =>
    apiClient<{ data: CommercialAuditLog[]; meta?: PageMeta }>(`${BASE}/businesses/${businessId}/audit?${qs({ page, per_page: 30 })}`),

  incidents: async (status: IncidentQueueStatus, page = 1) =>
    (await apiClient<{ data: { incidents: FinanceIncident[]; pagination: { page: number; per_page: number; total: number }; outstanding_total: number } }>(
      `${BASE}/finance-incidents?${qs({ status, page, per_page: 25 })}`,
    )).data,

  acknowledgeIncident: async (incidentId: string, note: string) =>
    (await apiClient<{ data: { incident: FinanceIncident; replayed: boolean } }>(`${BASE}/finance-incidents/${incidentId}/acknowledge`, { method: 'POST', body: JSON.stringify({ note }) })).data,

  resolveIncident: async (incidentId: string, reason: string) =>
    (await apiClient<{ data: { incident: FinanceIncident; replayed: boolean } }>(`${BASE}/finance-incidents/${incidentId}/resolve`, { method: 'POST', body: JSON.stringify({ reason }) })).data,
};
