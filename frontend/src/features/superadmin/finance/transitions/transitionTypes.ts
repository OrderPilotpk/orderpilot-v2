/** Billing-model transitions (docs/billing/BILLING_MODEL_TRANSITIONS_API.md). Money is integer minor units; no tax fields. */
export type ModelKey = 'payg' | 'monthly_subscription' | 'legacy_weekly';
export type TargetModel = 'payg' | 'monthly_subscription';
export type TransitionStatus = 'scheduled' | 'executed' | 'cancelled' | 'superseded' | 'blocked' | 'failed';
export type PricingChoice = 'payg_terms' | 'keep_current';

export interface AddonDetail { sku: string; features: string[]; period_ends_at: string }
export interface Blocker { code: string; message: string; count?: number; details?: { addons?: AddonDetail[]; [key: string]: unknown }; note?: string }

export interface Readiness {
  business_id: string;
  from_model: ModelKey | null;
  to_model: TargetModel;
  when: string;
  scheduled: boolean;
  eligible: boolean;
  blockers: Blocker[];
  advisories: Blocker[];
  default_effective_at: string | null;
  checked_at: string;
  transitions_enabled: boolean;
}

export interface RecoveryAction { action: 'retry' | 'reschedule' | 'cancel' | 'switch_now'; available: boolean; description: string }
export interface Recovery { subscription_lapsed: boolean; note: string | null; actions: RecoveryAction[] }

export interface TransitionRow {
  id: string;
  business_id: string;
  from_model: ModelKey;
  to_model: ModelKey;
  kind: 'immediate' | 'scheduled';
  status: TransitionStatus;
  is_pending: boolean;
  effective_at: string | null;
  pricing_choice: PricingChoice | null;
  plan_version_id: string | null;
  subscription_id: string | null;
  reason: string;
  lock_version: number;
  blocked_reasons: Array<{ code: string; message: string; count?: number }> | null;
  blocked_at: string | null;
  block_attempts: number;
  recovery_notes: string | null;
  executed_at: string | null;
  cancelled_at: string | null;
  cancel_reason: string | null;
  superseded_at: string | null;
  supersede_reason: string | null;
  created_at: string | null;
  recovery: Recovery | null;
}

export interface HistoryRow { id: string; sequence: number; model: ModelKey; previous_model: ModelKey | null; effective_from: string; source: string; reason: string | null; grace_granted: boolean | null }
export interface PlanVersionOption { id: string; name: string; version: number; price_minor: number; currency: string }

export interface BillingModelHistory {
  business_id: string;
  current_model: ModelKey | null;
  transitions_enabled: boolean;
  history: HistoryRow[];
  transitions: TransitionRow[];
  pending: TransitionRow | null;
  subscription: { id: string; plan_version_id: string; status: { state: string; covered_until: string | null } | null; closed: boolean } | null;
  paid_boundary: string | null;
  plan_versions: PlanVersionOption[];
}

export interface SwitchBody { to: TargetModel; reason: string; idempotency_key: string; plan_version_id?: string; pricing_choice?: PricingChoice; cancel_pending_transition_id?: string }
export interface ScheduleBody { reason: string; idempotency_key: string; pricing_choice: PricingChoice }
