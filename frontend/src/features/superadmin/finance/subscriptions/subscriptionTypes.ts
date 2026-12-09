/** Types of the SuperAdmin subscription billing API (docs/billing/SUBSCRIPTION_PAYMENTS_API.md, SUBSCRIPTION_INVOICES.md). Money is integer minor units (PKR). */
export type PaymentStatus = 'pending_verification' | 'verified' | 'rejected' | 'reversed';

export interface SubscriptionPayment {
  id: string;
  invoice_id: string;
  invoice_number: string | null;
  amount_minor: number;
  currency: string;
  payment_method: string;
  external_reference: string;
  status: PaymentStatus;
  accepted_plan_version_id: string | null;
  accepted_amount_minor: number;
  accepted_at: string | null;
  submitted_at: string | null;
  verified_at: string | null;
  rejected_at: string | null;
  reject_reason: string | null;
  reversed_at: string | null;
  reverse_reason: string | null;
  proof: { mime_type: string; size_bytes: number; sha256?: string | null } | null;
  business_id: string;
  business_name: string | null;
  submitted_by_id: string | null;
  submitted_by_name: string | null;
  verified_by_id: string | null;
  rejected_by_id: string | null;
  reversed_by_id: string | null;
  verified_amount_minor: number | null;
  invoice_amount_minor: number | null;
  invoice_status: string | null;
  terms_changed: boolean | null;
  /** The coverage period this verified payment actually created (it can start later than the invoice's expected start). null for any other state. */
  activated_period?: ActivatedPeriod | null;
  /** `cannot_activate` when the system moved the payment to an exception because the subscription can no longer be activated. */
  rejection_code?: string | null;
  exception?: { id: string; status: 'open' | 'resolved'; resolution: string | null } | null;
}

export interface ActivatedPeriod { starts_at: string | null; ends_at: string | null; period_id: string }

/** GET /superadmin/subscription-billing/status: the rollout controls, readable without attempting a mutation. */
export interface BillingStatus { servicing_enabled: boolean; notices_mode: string; onboarding_enabled: boolean; plan_publication_enabled: boolean }

export interface ReceivingAccountSnapshot {
  method: string; label?: string | null; provider_name?: string | null; account_title?: string | null;
  account_number?: string | null; iban?: string | null; raast_id?: string | null; instructions?: string | null;
}

export interface PlanSnapshot {
  name: string; version: number; price_minor: number; currency: string; interval: string; description?: string | null;
  features: Array<{ key: string; label: string }>; limits: Array<{ key: string; label: string; value: number; unit?: string | null }>;
}

export type InvoiceStatus = 'open' | 'paid' | 'void';
export type InvoiceKind = 'initial' | 'renewal' | 'reactivation';

export interface SubscriptionInvoice {
  id: string;
  invoice_number: string;
  subscription_id: string;
  kind: InvoiceKind;
  status: InvoiceStatus;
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
  voided_at: string | null;
  reversed_at: string | null;
  replaced_by_invoice_id: string | null;
  payment: { id: string; status: PaymentStatus } | null;
  has_receipt: boolean;
  business_id?: string;
  plan_snapshot?: PlanSnapshot;
  receiving_accounts?: ReceivingAccountSnapshot[];
}

export type ManualExceptionKind = 'duplicate_transfer' | 'incorrect_amount' | 'overpayment' | 'underpayment' | 'unmatched_receipt';
/** `payment_not_activatable` is opened only by the system (money arrived for a subscription that can no longer be activated). */
export type ExceptionKind = ManualExceptionKind | 'payment_not_activatable';

export interface PaymentException {
  id: string;
  business_id: string;
  kind: ExceptionKind;
  amount_minor: number;
  reference_key: string | null;
  related_invoice_id: string | null;
  related_payment_id: string | null;
  status: 'open' | 'resolved';
  resolution: 'applied_to_pending_invoice' | 'refunded_off_platform' | 'closed_no_action' | null;
  refund_method: string | null;
  refund_reference: string | null;
  awaiting_second_administrator: boolean;
  reason: string | null;
  created_by_id: string | null;
  resolved_by_id: string | null;
  confirmed_by_id: string | null;
  resolved_at: string | null;
  created_at: string | null;
}

export interface SubscriptionRefund {
  id: string; business_id: string; subscription_payment_id: string | null; exception_id: string | null; amount_minor: number; currency: string;
  bank_reference: string | null; reason: string | null; requested_by_id: string | null; approved_by_id: string | null; created_at: string | null;
}

export interface FeatureGrant {
  id: string; feature_key: string; reason: string; expires_at: string | null; granted_by_id: string | null;
  revoked_at: string | null; revoke_reason: string | null; active: boolean;
}

export interface Paged<T> { data: T[]; meta?: { current_page: number; last_page: number; per_page: number; total: number } }

export type MonthlyState = 'trialing' | 'active' | 'grace' | 'expired' | 'cancelled';

export interface MonthlySubscriptionSummary {
  state: MonthlyState;
  since: string | null;
  covered_until: string | null;
  grace_ends_at: string | null;
  cancel_at_period_end: boolean;
  cancel_effective_at: string | null;
  subscription_id: string;
  plan_version_id: string;
}

/** SuperAdmin subscription controls (docs/billing/SUBSCRIPTION_ADMIN_API.md). Money is integer minor units. */
export interface AdminPlanVersion { id: string; plan_id: string; name: string; version: number; price_minor: number; currency: string }

export interface CoveragePeriod {
  id: string; starts_at: string; ends_at: string; source: 'payment' | 'complimentary'; reason: string | null;
  plan_version: AdminPlanVersion | null; voided: boolean; voided_at: string | null; void_reason: string | null;
}

export interface AdminSubscription {
  id: string;
  lock_version: number;
  is_current: boolean;
  state: MonthlyState;
  status: { state: MonthlyState; since: string | null; covered_until: string | null; grace_ends_at: string | null; cancel_at_period_end: boolean; cancel_effective_at: string | null };
  started_at: string | null;
  trial_ends_at: string | null;
  grace_allowed: boolean;
  timezone: string;
  plan_version: AdminPlanVersion | null;
  cancellation: { at_period_end: boolean; effective_at: string | null; reason: string | null; closed: boolean };
  scheduled_change: { plan_version: AdminPlanVersion | null; effective_period_start: string | null; notice_at: string | null; price_delta_minor: number } | null;
  coverage_timeline: CoveragePeriod[];
  invoices_summary: { total: number; open: number; paid: number; void: number; open_amount_minor: number; latest: { id: string; invoice_number: string; status: string; kind: string; amount_minor: number; due_at: string | null } | null };
  plan_version_history: AdminPlanVersion[];
  transitions: Array<{ sequence: number; from_state: string | null; to_state: string; cause: string; at: string | null }>;
}

export interface AdminActions {
  cancel_at_period_end: boolean; cancel_immediately: boolean; uncancel: boolean; complimentary: boolean; schedule_plan_change: boolean; cancel_plan_change: boolean;
}

export interface SubscriptionAdminDetail {
  business_id: string;
  billing_model: 'payg' | 'monthly_subscription' | 'legacy_weekly' | null;
  servicing_enabled: boolean;
  transition_pending: boolean;
  can_assign: boolean;
  subscription: AdminSubscription | null;
  actions: AdminActions;
}

export interface PlanChangePreview {
  from: AdminPlanVersion; to: AdminPlanVersion; price_delta_minor: number; direction: 'upgrade' | 'downgrade' | 'same_price';
  notice_days: number; earliest_effective_start: string; suggested_effective_start: string | null;
}

export interface CommandResult { result: Record<string, unknown>; replayed: boolean; detail: SubscriptionAdminDetail }
