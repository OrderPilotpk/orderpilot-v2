import { apiBlob, apiClient } from '../../../api/http';

export interface Money { minor: number; formatted: string; currency: string }
export interface Page<T> { data: T[]; meta: { current_page: number; last_page: number; per_page: number; total: number } }
export interface CommercialReceivables {
  amount_due: Money;
  overdue: Money;
  outstanding_statement_count: number;
  overdue_statement_count: number;
}
/** Prepaid wallet summary. Period amounts are ledger activity (can be negative after reversals); current_* are live snapshots. */
export interface PrepaidWalletSummary {
  net_topups_received: Money;
  net_commissions_collected: Money;
  current_balance: Money;
  current_reserved: Money;
  current_available: Money;
  wallet_count: number;
}
export interface CommercialKpis {
  period: { start: string; end: string; semantics: string };
  active_billed_businesses: number;
  billable_orders: number;
  eligible_order_value: Money;
  accrued_gross_fee?: Money;
  gross_revenue: Money;
  statemented_payable?: Money;
  finalized_payable?: Money;
  adjustments: Money;
  net_revenue: Money;
  collected: Money;
  outstanding: Money;
  currency: string;
  receivables?: CommercialReceivables;
  prepaid_wallet?: PrepaidWalletSummary;
}
export interface CommercialBusiness {
  id: string;
  name: string;
  slug: string;
  billing_status: 'active' | 'paused';
  current_rate: { version: number; basis_points: number; percent: string } | null;
  billable_orders: number;
  eligible_order_value: Money;
  accrued_gross_fee?: Money;
  estimated_open_charges: Money;
  finalized_payable: Money;
  collected: Money;
  outstanding: Money;
  receivables?: CommercialReceivables;
}
export interface PricingVersion { id: string; version: number; billing_model: string; rate_basis_points: number; percent: string; minimum_fee_minor: number | null; maximum_fee_minor: number | null; billable_sources: string[]; eligible_value_components: string[]; discount_treatment: string; charge_trigger: string; billing_cycle: string; currency: string; effective_from: string; effective_until: string | null; created_by: string | null; created_at: string | null; used: boolean }
export interface Statement { id: string; statement_number: string; business?: { id: string; name: string }; period: { start: string; end: string }; billable_orders: number; included_order_count: number; eligible_order_value: Money; gross_fee: Money; adjustments: Money; final_payable: Money; settled: Money; outstanding: Money; statement_status: string; collection_status: string; finalized_at: string | null; due_at: string | null; currency: string; collections?: Array<{ id: string; amount: Money; status: string; reference: string | null; notes: string | null; collected_at: string; recorded_by_id: string | null; reversal_of_id: string | null }>; adjustment_history?: Array<{ id: string; type: string; amount: Money; reason: string; reference: string | null; created_at: string; reversal_of_id: string | null }>; included_orders?: OrderEntry[] }
export type CommercialPaymentStatus = 'pending_verification' | 'verified' | 'rejected' | 'reversed';
export type CommercialPaymentMethod = 'bank_transfer' | 'easypaisa' | 'jazzcash' | 'raast' | 'cash' | 'other';
export interface CommercialPaymentProof { id: string; mime_type: 'image/jpeg' | 'image/png' | 'image/webp' | 'application/pdf'; file_size_bytes: number; uploaded_at: string; original_name: string | null }
export interface CommercialPaymentAllocation { id: string; statement_id: string; statement_number: string | null; amount: Money; created_at: string }
export interface CommercialPayment { id: string; amount: Money; currency: string; payment_method: CommercialPaymentMethod; external_reference: string | null; status: CommercialPaymentStatus; submitted_at: string; submitted_by_type: string | null; submitted_by_id: string | null; verified_at: string | null; verified_by_type: string | null; verified_by_id: string | null; rejected_at: string | null; rejection_reason: string | null; reversed_at: string | null; reversal_reason: string | null; notes: string | null; has_proof: boolean; proof?: CommercialPaymentProof | null; business?: { id: string; name: string; slug: string }; allocations: CommercialPaymentAllocation[] }
export interface PaymentFilters { page?: number; per_page?: number; business_id?: string; status?: CommercialPaymentStatus; payment_method?: CommercialPaymentMethod; submitted_from?: string; submitted_to?: string; search?: string }
export interface OrderItemSnapshot { id: string; name: string; quantity: number; unit_price: Money; variant_price_adjustment: Money; variant: string | null; add_ons: unknown[] | null; deal: Record<string, unknown> | null; line_total: Money }
export interface OrderDetail { id: string; order_number: string; date: string | null; source: string; source_label: string; eligible_value: Money; applied_rate: { basis_points: number; percent: string } | null; fee: Money; billing_status: string; exclusion_reason: string | null; currency: string; order: { id: string | null; order_number: string | null; customer: { name: string | null; phone: string | null; email: string | null } | null; customer_name: string | null; completed_at: string | null; status: string | null; source: string | null; fulfillment_type: string | null; payment_method: string | null; payment_status: string | null; delivery_address: string | null; area: string | null; table_number: string | null; items: OrderItemSnapshot[]; delivery_fee: Money; total: Money } | null; calculation: Record<string, unknown> | null; commercial: { pricing_version_id: string | null; pricing_version: number | null; billing_model: string | null; order_value: Money; eligible_value: Money; fee: Money; currency: string; billing_status: string; exclusion_reason: string | null; calculated_at: string | null; finalized_at: string | null } }
export type OrderEntry = Omit<OrderDetail, 'order' | 'calculation' | 'commercial'>;

export interface CommercialAuditLog {
  id: string;
  action: string;
  actor?: { name?: string; email?: string };
  reason?: string;
  reference?: string;
  created_at: string;
  before?: unknown;
  after?: unknown;
}

export interface BusinessDetailOverview {
  [key: string]: unknown;
  period: { start: string; end: string; label: string };
  orders_handled: number;
  eligible_order_value: Money;
  current_fee_rate: {
    configured: boolean;
    basis_points: number | null;
    percent: string | null;
    effective_from: string | null;
  };
  estimated_charges: Money;
  pricing_explanation: string;
  /** On a free trial nothing is charged: orders legitimately show a 0.00% rate and a zero fee. */
  free_trial?: { active: boolean; ends_at: string | null; days_remaining: number | null };
  current_week?: {
    period: { start: string; end: string; semantics: string };
    billable_orders: number;
    billable_sales: Money;
    gross_fee: Money;
    adjustments: Money;
    estimated_fee: Money;
  };
  receivables?: {
    amount_due: Money;
    overdue: Money;
    outstanding_statement_count: number;
    overdue_statement_count: number;
    next_due_at: string | null;
  };
}

export type CommercialAccountLimitState =
  | 'not_configured'
  | 'within_limit'
  | 'limit_exceeded';

export interface CommercialAccountRestriction {
  state: 'restricted' | 'unrestricted';
  is_restricted: boolean;
  new_billable_orders_allowed: boolean;
  restricted_at: string | null;
  reason: string | null;
  restricted_by_id: string | null;
}

export interface CommercialAccountMoney {
  amount_minor: number;
  currency: string;
}

export interface CommercialExposureBreakdown {
  finalized_outstanding_minor: number;
  unbilled_fee_minor: number;
  unbilled_adjustments_minor: number;
  unbilled_accrued_minor: number;
}

export interface CommercialOtherCurrencyExposure {
  currency: string;
  amount_minor: number;
  exposure: CommercialAccountMoney;
  breakdown: CommercialExposureBreakdown;
  exposure_minor: number;
}

export interface CommercialAccountLimitPayload {
  configured: boolean;
  account_limit: CommercialAccountMoney | null;
  state: CommercialAccountLimitState;
  restriction: CommercialAccountRestriction;
  exposure: CommercialAccountMoney;
  breakdown: CommercialExposureBreakdown;
  remaining_headroom_minor: number | null;
  over_limit_minor: number | null;
  other_currency_exposure: CommercialOtherCurrencyExposure[];
}

export interface UpdateAccountLimitPayload {
  account_limit_minor: number | null;
  reason: string;
}

export interface UpdateCommercialRestrictionPayload {
  restricted: boolean;
  reason: string;
}

export interface BusinessDetailResponse {
  business: { id: string; name: string; slug: string; currency?: string };
  billing_status: 'active' | 'paused';
  account_limit?: CommercialAccountLimitPayload;
  restriction?: CommercialAccountRestriction;
  overview: BusinessDetailOverview;
  current_pricing_version?: PricingVersion | null;
  pricing_versions: PricingVersion[];
}

export interface BusinessFilters { page?: number; per_page?: number; search?: string; billing_status?: string; pricing?: string; outstanding_only?: boolean; amount_due_only?: boolean; overdue_only?: boolean; period_start?: string; period_end?: string; sort?: string; direction?: string }
export interface OrderFilters { page?: number; search?: string; source?: string; billing_status?: string; pricing_version_id?: string; period_start?: string; period_end?: string }
export interface StatementFilters { page?: number; per_page?: number; business_id?: string; search?: string; status?: string; collection_status?: string; outstanding_only?: boolean; period_start?: string; period_end?: string }

/** The SuperAdmin's prepaid pay-as-you-go terms (versioned; see the PAYG pricing section in Finance > Setup). */
export interface PaygTerms {
  id: string | null;
  version: number;
  source: 'built_in_default' | 'superadmin';
  commission_basis_points: number;
  commission_percent: string;
  /** null: no per-order maximum (Phase 3 terms). */
  max_fee_minor: number | null;
  /** The order value the commission is a percentage of, e.g. ['items'] or ['items', 'delivery']. */
  eligible_value_components?: string[];
  minimum_topup_minor: number;
  effective_from: string | null;
}
export interface PaygHistoryRow extends PaygTerms {
  status: 'current' | 'scheduled' | 'superseded' | 'replaced';
  reason: string;
  created_by_id: string | null;
  created_at: string | null;
}
export interface PaygPricingView {
  prepaid_billing_enabled: boolean;
  commission_v2_enabled?: boolean;
  current: PaygTerms;
  scheduled: PaygHistoryRow | null;
  defaults: PaygTerms;
  history: PaygHistoryRow[];
  fixed_rules: { billable_sources: string[]; trial_commission_basis_points: number; qr_web_commission_basis_points: number; charge_trigger: string };
  limits: { commission_basis_points: [number, number]; max_fee_minor: [number, number]; minimum_topup_minor: [number, number]; max_days_ahead: number };
}
export interface UpdatePaygPricingPayload {
  reason: string;
  commission_basis_points: number;
  /** Always sent; null keeps (or means) no per-order maximum. */
  max_fee_minor: number | null;
  minimum_topup_minor: number;
  effective_from?: string | null;
  /** Only when the server reported an impact: the exact number of affected restaurants being confirmed. */
  confirmed_affected_restaurants?: number;
}

/** What a PAYG terms change would do to restaurants on the global terms (409 PAYG_PRICING_IMPACT_CONFIRMATION_REQUIRED). */
export interface PaygPricingImpact {
  restaurants_on_global_terms: number;
  basis_change: number;
  cap_removed: number;
  affected_restaurants: number;
  requires_confirmation: boolean;
  new_max_fee_minor: number | null;
  new_eligible_value_components: string[];
}

export function percentToBasisPoints(value: string): number | null {
  const trimmed = value.trim();
  if (!trimmed) {
    return null;
  }
  if (!/^(0|[1-9]\d*)(\.\d{1,2})?$/.test(trimmed)) {
    return null;
  }
  const parts = trimmed.split('.');
  const wholePart = parseInt(parts[0], 10);
  const decimalPart = parts[1] || '';

  if (wholePart > 100 || (wholePart === 100 && decimalPart.length > 0 && parseInt(decimalPart, 10) > 0)) {
    return null;
  }

  const paddedDecimal = decimalPart.padEnd(2, '0');
  const basisPoints = wholePart * 100 + parseInt(paddedDecimal, 10);

  if (basisPoints < 0 || basisPoints > 10000) {
    return null;
  }

  return basisPoints;
}

export function parseDecimalToMinor(value: string): number | null {
  const trimmed = value.trim();
  if (!trimmed) {
    return null;
  }
  if (!/^(0|[1-9]\d*)(\.\d{1,2})?$/.test(trimmed)) {
    return null;
  }
  const parts = trimmed.split('.');
  const wholePart = parseInt(parts[0], 10);
  const decimalPart = (parts[1] || '').padEnd(2, '0');
  const minor = wholePart * 100 + parseInt(decimalPart, 10);

  if (minor < 0) {
    return null;
  }

  return minor;
}

export function formatAccountLimitMoney(amountMinor: number | null | undefined, currency: string = 'PKR'): string {
  if (amountMinor === null || amountMinor === undefined || isNaN(amountMinor)) {
    return '—';
  }
  const major = amountMinor / 100;
  const curr = (currency || 'PKR').toUpperCase();
  const formatted = new Intl.NumberFormat('en-US', {
    minimumFractionDigits: amountMinor % 100 === 0 ? 0 : 2,
    maximumFractionDigits: 2,
  }).format(major);
  return `${curr} ${formatted}`;
}

export function basisPointsToPercentString(basisPoints: number | null | undefined): string {
  if (basisPoints === null || basisPoints === undefined || isNaN(basisPoints)) {
    return '';
  }
  const whole = Math.floor(basisPoints / 100);
  const remainder = basisPoints % 100;
  if (remainder === 0) {
    return `${whole}`;
  }
  const decimal = remainder.toString().padStart(2, '0').replace(/0+$/, '');
  return `${whole}.${decimal}`;
}

export interface CommercialPricingTemplate {
  configured: boolean;
  rate_percent: string | null;
  rate_basis_points: number | null;
  billable_sources: string[];
  eligible_components: string[];
  discount_treatment: 'before_discount' | 'after_discount' | null;
}

export interface CommercialBillingSchedule {
  frequency: string;
  week_start: string;
  semantics: string;
  editable: boolean;
}

export interface CommercialAutomaticRemindersSchedule {
  bill_ready: string;
  pre_due_days: number;
  due_date: boolean;
  overdue_days: number[];
}

export interface CommercialAutomaticReminders {
  enabled: boolean;
  schedule: CommercialAutomaticRemindersSchedule;
  editable_schedule: boolean;
}

export interface CommercialPlatformPolicy {
  pricing_template: CommercialPricingTemplate;
  billing_schedule: CommercialBillingSchedule;
  payment_terms_days: number;
  pdf_generation_enabled: boolean;
  automatic_reminders: CommercialAutomaticReminders;
}

export interface UpdateCommercialPlatformPolicyPayload {
  reason: string;
  default_rate_basis_points?: number | null;
  default_billable_sources?: string[];
  default_eligible_components?: string[];
  default_discount_treatment?: 'before_discount' | 'after_discount';
  payment_terms_days?: number;
  pdf_generation_enabled?: boolean;
  reminders_enabled?: boolean;
}

export interface CommercialPolicyAuditActor {
  name?: string;
  email?: string;
}

export interface CommercialPolicyAuditRow {
  id: string;
  action: string;
  reason: string;
  actor_id: string | null;
  actor: CommercialPolicyAuditActor | null;
  before: Record<string, unknown> | null;
  after: Record<string, unknown> | null;
  created_at: string;
}

export type CommercialReceivingAccountMethod =
  | 'bank_transfer'
  | 'raast'
  | 'easypaisa'
  | 'jazzcash';

export interface CommercialReceivingAccount {
  id: string;
  method: CommercialReceivingAccountMethod;
  label: string;
  provider_name: string | null;
  account_title: string;
  account_number: string | null;
  iban: string | null;
  raast_id: string | null;
  instructions: string | null;
  is_active: boolean;
  display_order: number;
  created_at: string | null;
  updated_at: string | null;
}

export interface CreateReceivingAccountPayload {
  reason: string;
  method: CommercialReceivingAccountMethod;
  label: string;
  account_title: string;
  provider_name?: string | null;
  account_number?: string | null;
  iban?: string | null;
  raast_id?: string | null;
  instructions?: string | null;
  is_active?: boolean;
  display_order?: number;
}

export interface UpdateReceivingAccountPayload {
  reason: string;
  method?: CommercialReceivingAccountMethod;
  label?: string;
  account_title?: string;
  provider_name?: string | null;
  account_number?: string | null;
  iban?: string | null;
  raast_id?: string | null;
  instructions?: string | null;
  is_active?: boolean;
  display_order?: number;
}

const query = (values: Record<string, unknown>) => { const params = new URLSearchParams(); Object.entries(values).forEach(([key, value]) => { if (value !== '' && value !== undefined && value !== false && value !== null) params.set(key, value === true ? '1' : String(value)); }); return params.toString(); };
const paymentDateBoundary = (value: string | undefined, boundary: 'start' | 'end') => value && /^\d{4}-\d{2}-\d{2}$/.test(value) ? `${value}T${boundary === 'start' ? '00:00:00.000' : '23:59:59.999'}Z` : value;

export type WalletTopUpStatus = 'pending_verification' | 'verified' | 'rejected' | 'reversed';

/** A prepaid wallet top-up claim as the SuperAdmin sees it. Amounts are integer paisa. No storage paths or hashes are ever included. */
export interface WalletTopUpClaim {
  id: string;
  business_id: string;
  business_name: string;
  amount_minor: number;
  currency: string;
  payment_method: string;
  reference: string | null;
  status: WalletTopUpStatus;
  notes: string | null;
  has_proof: boolean;
  proof_mime_type: string | null;
  submitted_at: string | null;
  verified_at: string | null;
  rejected_at: string | null;
  rejection_reason: string | null;
  reversed_at: string | null;
  reversal_reason: string | null;
}

export type BillingMode = 'prepaid_payg' | 'legacy_weekly';

/** A restaurant's billing mode and live wallet position (integer paisa). Read-only. */
export interface RestaurantWallet {
  billing_mode: BillingMode;
  is_prepaid: boolean;
  wallet: { currency: string; balance_minor: number; reserved_minor: number; available_minor: number };
}

/**
 * One restaurant's wallet flows posted in a UTC [start,end) period, aggregated by the server from the whole ledger.
 * Top-ups are restaurant funds, not revenue; commissions are fees already included in accrued fees. Neither is a sum to add.
 */
export interface RestaurantWalletPeriodSummary {
  business_id: string;
  period: { start: string; end: string; semantics: string };
  currency: string;
  net_topups_received: Money;
  net_commissions_collected: Money;
}

export type WalletTransactionType = 'credit' | 'reservation' | 'reservation_adjustment' | 'release' | 'debit' | 'reversal';

/** One wallet ledger row for the SuperAdmin. Contains no customer, proof or actor details. */
export interface RestaurantWalletTransaction {
  id: string;
  type: WalletTransactionType;
  amount_minor: number;
  balance_delta_minor: number;
  reserved_delta_minor: number;
  balance_after_minor: number;
  currency: string;
  source_type: string | null;
  source_id: string | null;
  order_number: string | null;
  reference: string | null;
  reverses_transaction_id: string | null;
  reason: string | null;
  created_at: string | null;
}

export interface WalletTopUpFilters { business_id?: string; status?: WalletTopUpStatus | ''; payment_method?: string; search?: string; page?: number; per_page?: number }

const WALLET_TOPUPS = '/superadmin/commercial-billing/wallet-topups';

export const commercialBillingAdminApi = {
  walletTopUps: async (filters: WalletTopUpFilters = {}) => apiClient<{ data: WalletTopUpClaim[]; meta: Page<WalletTopUpClaim>['meta'] }>(`${WALLET_TOPUPS}?${query({ ...filters })}`),
  restaurantWallet: async (businessId: string) => (await apiClient<{ data: RestaurantWallet }>(`/superadmin/commercial-billing/businesses/${businessId}/wallet`)).data,
  restaurantWalletSummary: async (businessId: string, period: { period_start: string; period_end: string }) => (await apiClient<{ data: RestaurantWalletPeriodSummary }>(`/superadmin/commercial-billing/businesses/${businessId}/wallet/summary?${query(period)}`)).data,
  restaurantWalletTransactions: async (businessId: string, filters: { page?: number; per_page?: number } = {}) => apiClient<{ data: RestaurantWalletTransaction[]; meta: Page<RestaurantWalletTransaction>['meta'] }>(`/superadmin/commercial-billing/businesses/${businessId}/wallet/transactions?${query({ per_page: 20, ...filters })}`),
  walletTopUp: async (id: string) => (await apiClient<{ data: WalletTopUpClaim }>(`${WALLET_TOPUPS}/${id}`)).data,
  walletTopUpProof: (id: string) => apiBlob(`${WALLET_TOPUPS}/${id}/proof`),
  /** The wallet is credited by the server, once, only here. The browser never changes a balance. */
  verifyWalletTopUp: async (id: string) => (await apiClient<{ data: WalletTopUpClaim }>(`${WALLET_TOPUPS}/${id}/verify`, { method: 'POST' })).data,
  rejectWalletTopUp: async (id: string, reason: string) => (await apiClient<{ data: WalletTopUpClaim }>(`${WALLET_TOPUPS}/${id}/reject`, { method: 'POST', body: JSON.stringify({ reason }) })).data,
  reverseWalletTopUp: async (id: string, reason: string) => (await apiClient<{ data: WalletTopUpClaim }>(`${WALLET_TOPUPS}/${id}/reverse`, { method: 'POST', body: JSON.stringify({ reason }) })).data,
  overview: async (filters: { period_start?: string; period_end?: string } = {}) => (await apiClient<{ data: CommercialKpis }>(`/superadmin/commercial-billing/overview?${query(filters)}`)).data,
  businesses: async (filters: BusinessFilters = {}) => apiClient<{ data: CommercialBusiness[]; meta: Page<CommercialBusiness>['meta'] }>(`/superadmin/commercial-billing/businesses?${query({ ...filters, per_page: filters.per_page ?? 20 })}`),
  allStatements: async (filters: StatementFilters = {}) => apiClient<{ data: Statement[]; meta: Page<Statement>['meta'] }>(`/superadmin/commercial-billing/statements?${query({ ...filters, per_page: filters.per_page ?? 20 })}`),
  payments: async (filters: PaymentFilters = {}) => apiClient<{ data: CommercialPayment[]; meta: Page<CommercialPayment>['meta'] }>(`/superadmin/commercial-billing/payments?${query({ ...filters, submitted_from: paymentDateBoundary(filters.submitted_from, 'start'), submitted_to: paymentDateBoundary(filters.submitted_to, 'end'), per_page: filters.per_page ?? 20 })}`),
  payment: async (id: string) => (await apiClient<{ data: CommercialPayment }>(`/superadmin/commercial-billing/payments/${id}`)).data,
  paymentProof: (id: string) => apiBlob(`/superadmin/commercial-billing/payments/${id}/proof`),
  verifyPayment: async (id: string, allocations: Array<{ statement_id: string; amount_minor: number }>) => (await apiClient<{ data: CommercialPayment }>(`/superadmin/commercial-billing/payments/${id}/verify`, { method: 'POST', body: JSON.stringify({ allocations }) })).data,
  rejectPayment: async (id: string, reason: string) => (await apiClient<{ data: CommercialPayment }>(`/superadmin/commercial-billing/payments/${id}/reject`, { method: 'POST', body: JSON.stringify({ reason }) })).data,
  reversePayment: async (id: string, reason: string) => (await apiClient<{ data: CommercialPayment }>(`/superadmin/commercial-billing/payments/${id}/reverse`, { method: 'POST', body: JSON.stringify({ reason }) })).data,
  business: async (id: string) => (await apiClient<{ data: BusinessDetailResponse }>(`/superadmin/commercial-billing/businesses/${id}`)).data,
  pricing: async (id: string) => (await apiClient<{ data: PricingVersion[] }>(`/superadmin/commercial-billing/businesses/${id}/pricing-versions`)).data,
  createPricing: async (id: string, body: Record<string, unknown>) => (await apiClient<{ data: PricingVersion }>(`/superadmin/commercial-billing/businesses/${id}/pricing-versions`, { method: 'POST', body: JSON.stringify(body) })).data,
  supersedePricing: async (id: string, body: Record<string, unknown>) => (await apiClient<{ data: PricingVersion }>(`/superadmin/commercial-billing/businesses/${id}/pricing-versions/supersede`, { method: 'POST', body: JSON.stringify(body) })).data,
  updateStatus: async (id: string, status: 'active' | 'paused', reason: string) => (await apiClient<{ data: { status: string } }>(`/superadmin/commercial-billing/businesses/${id}/billing-status`, { method: 'PATCH', body: JSON.stringify({ status, reason }) })).data,
  orders: async (id: string, filters: OrderFilters = {}) => apiClient<{ data: OrderEntry[]; meta: Page<OrderEntry>['meta'] }>(`/superadmin/commercial-billing/businesses/${id}/orders?${query({ ...filters, per_page: 20 })}`),
  order: async (businessId: string, entryId: string) => (await apiClient<{ data: OrderDetail }>(`/superadmin/commercial-billing/businesses/${businessId}/orders/${entryId}`)).data,
  statements: async (id: string, filters: StatementFilters = {}) => apiClient<{ data: Statement[]; meta: Page<Statement>['meta'] }>(`/superadmin/commercial-billing/businesses/${id}/statements?${query({ ...filters, per_page: filters.per_page ?? 20 })}`),
  generateStatement: async (id: string, body: { period_start: string; period_end: string }) => (await apiClient<{ data: Statement }>(`/superadmin/commercial-billing/businesses/${id}/statements`, { method: 'POST', body: JSON.stringify(body) })).data,
  statement: async (businessId: string, statementId: string) => (await apiClient<{ data: Statement }>(`/superadmin/commercial-billing/businesses/${businessId}/statements/${statementId}`)).data,
  finalize: async (businessId: string, statementId: string, reason: string) => apiClient(`/superadmin/commercial-billing/businesses/${businessId}/statements/${statementId}/finalize`, { method: 'POST', body: JSON.stringify({ reason }) }),
  adjustments: async (id: string, page = 1) => apiClient(`/superadmin/commercial-billing/businesses/${id}/adjustments?page=${page}&per_page=20`),
  addAdjustment: async (id: string, body: Record<string, unknown>) => apiClient(`/superadmin/commercial-billing/businesses/${id}/adjustments`, { method: 'POST', body: JSON.stringify(body) }),
  reverseAdjustment: async (businessId: string, adjustmentId: string, reason: string) => apiClient(`/superadmin/commercial-billing/businesses/${businessId}/adjustments/${adjustmentId}/reverse`, { method: 'POST', body: JSON.stringify({ reason }) }),
  collect: async (businessId: string, statementId: string, body: Record<string, unknown>) => apiClient(`/superadmin/commercial-billing/businesses/${businessId}/statements/${statementId}/collections`, { method: 'POST', body: JSON.stringify(body) }),
  reverseCollection: async (businessId: string, collectionId: string, reason: string) => apiClient(`/superadmin/commercial-billing/businesses/${businessId}/collections/${collectionId}/reverse`, { method: 'POST', body: JSON.stringify({ reason }) }),
  audit: async (id: string, page = 1) => apiClient<{ data: CommercialAuditLog[]; meta?: Page<CommercialAuditLog>['meta'] }>(`/superadmin/commercial-billing/businesses/${id}/audit?page=${page}&per_page=30`),
  setupPolicy: async () => (await apiClient<{ data: CommercialPlatformPolicy }>('/superadmin/commercial-billing/setup/policy')).data,
  updateSetupPolicy: async (body: UpdateCommercialPlatformPolicyPayload) => (await apiClient<{ data: CommercialPlatformPolicy }>('/superadmin/commercial-billing/setup/policy', { method: 'PATCH', body: JSON.stringify(body) })).data,
  paygPricing: async () => (await apiClient<{ data: PaygPricingView }>('/superadmin/commercial-billing/setup/payg-pricing')).data,
  updatePaygPricing: async (body: UpdatePaygPricingPayload) => (await apiClient<{ data: PaygPricingView }>('/superadmin/commercial-billing/setup/payg-pricing', { method: 'PATCH', body: JSON.stringify(body) })).data,
  setupAudit: async (filters: { page?: number; per_page?: number } = {}) => apiClient<{ data: CommercialPolicyAuditRow[]; meta: Page<CommercialPolicyAuditRow>['meta'] }>(`/superadmin/commercial-billing/setup/audit?${query({ per_page: filters.per_page ?? 15, ...filters })}`),
  receivingAccounts: async () => (await apiClient<{ data: CommercialReceivingAccount[] }>('/superadmin/commercial-billing/setup/receiving-accounts')).data,
  createReceivingAccount: async (body: CreateReceivingAccountPayload) => (await apiClient<{ data: CommercialReceivingAccount }>('/superadmin/commercial-billing/setup/receiving-accounts', { method: 'POST', body: JSON.stringify(body) })).data,
  updateReceivingAccount: async (id: string, body: UpdateReceivingAccountPayload) => (await apiClient<{ data: CommercialReceivingAccount }>(`/superadmin/commercial-billing/setup/receiving-accounts/${id}`, { method: 'PATCH', body: JSON.stringify(body) })).data,
  accountLimit: async (businessId: string) =>
    (await apiClient<{ data: CommercialAccountLimitPayload }>(`/superadmin/commercial-billing/businesses/${businessId}/account-limit`)).data,
  updateAccountLimit: async (businessId: string, body: UpdateAccountLimitPayload) =>
    (await apiClient<{ data: CommercialAccountLimitPayload }>(`/superadmin/commercial-billing/businesses/${businessId}/account-limit`, {
      method: 'PATCH',
      body: JSON.stringify(body),
    })).data,
  updateRestriction: async (businessId: string, body: UpdateCommercialRestrictionPayload) =>
    (await apiClient<{ data: CommercialAccountLimitPayload }>(`/superadmin/commercial-billing/businesses/${businessId}/restriction`, {
      method: 'PATCH',
      body: JSON.stringify(body),
    })).data,
};
