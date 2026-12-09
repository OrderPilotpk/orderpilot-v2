import { ApiError } from '../../../../api/http';
import type { Blocker, ModelKey, TransitionStatus } from './transitionTypes';

export const MODEL_LABEL: Record<string, string> = { payg: 'Pay as you go', monthly_subscription: 'Monthly subscription', legacy_weekly: 'Legacy weekly billing' };

export const STATUS_LABEL: Record<TransitionStatus, string> = {
  scheduled: 'Scheduled', executed: 'Done', cancelled: 'Cancelled', superseded: 'Superseded', blocked: 'Blocked', failed: 'Failed',
};
export const STATUS_VARIANT: Record<TransitionStatus, 'warning' | 'success' | 'danger' | 'neutral'> = {
  scheduled: 'warning', executed: 'success', cancelled: 'neutral', superseded: 'neutral', blocked: 'danger', failed: 'danger',
};

/** Plain wording for every blocker code (the server message is shown too, so a new code is never hidden). */
export const BLOCKER_TITLE: Record<string, string> = {
  COMMERCIAL_MODEL_UNRESOLVABLE: 'Billing model cannot be read',
  COMMERCIAL_MODEL_UNSUPPORTED_SOURCE: 'Legacy weekly billing is not supported',
  ALREADY_ON_TARGET_MODEL: 'Already on this model',
  ACCOUNT_NOT_OPERATIONAL: 'Account is suspended or not approved',
  TRANSITION_PENDING: 'Another change is already pending',
  IN_PROGRESS_ORDERS: 'Orders are in progress',
  RECENT_COMPLETED_ORDERS_UNSETTLED: 'Recently completed orders are not settled yet',
  OPEN_WALLET_HOLDS: 'The wallet holds funds for open orders',
  PENDING_TOPUPS: 'A wallet top-up is waiting for verification',
  NEGATIVE_WALLET: 'The wallet balance is below zero',
  UNRESOLVED_FINANCE_INCIDENT: 'A finance incident is unresolved',
  ACTIVE_PURCHASED_ADDON: 'A purchased add-on is still running',
  PLAN_VERSION_NOT_PUBLISHED: 'The plan version is not published',
  OPEN_SUBSCRIPTION_INVOICE: 'A subscription invoice is open',
  PENDING_SUBSCRIPTION_PAYMENT: 'A subscription payment is waiting for verification',
  OPEN_PAYMENT_EXCEPTION: 'A payment exception is open',
  NO_PAID_BOUNDARY: 'The paid period has already ended',
  SCHEDULING_NOT_SUPPORTED: 'Only monthly to PAYG can be scheduled',
};
export const blockerTitle = (b: { code: string }): string => BLOCKER_TITLE[b.code] ?? b.code;

export interface ModelErrorInfo { code: string | null; message: string; blockers: Blocker[]; disabled: boolean }

const MESSAGES: Record<string, string> = {
  COMMERCIAL_MODEL_TRANSITIONS_DISABLED: 'Billing-model switching is switched off on this server. Nothing was changed. You can still read everything and cancel a pending change.',
  COMMERCIAL_MODEL_NOT_READY: 'The billing model cannot be changed yet. Every blocker is listed below; nothing was changed.',
  COMMERCIAL_MODEL_TRANSITION_PENDING: 'A billing-model change is already pending for this restaurant. Cancel or finish it first.',
  COMMERCIAL_MODEL_TRANSITION_VERSION_CONFLICT: 'This change was updated by someone else. The panel has been refreshed; review it and try again.',
  COMMERCIAL_MODEL_TRANSITION_NOT_PENDING: 'This change is no longer pending (it finished or was cancelled). The panel has been refreshed.',
  COMMERCIAL_MODEL_TRANSITION_NOT_BLOCKED: 'Only a blocked or failed change can be cancelled by switching now. Cancel a scheduled change explicitly first.',
  COMMERCIAL_MODEL_TRANSITION_STILL_BLOCKED: 'It still cannot run. The remaining blockers are listed; nothing was changed.',
  COMMERCIAL_MODEL_RESCHEDULE_NOT_APPLICABLE: 'The paid period has already ended, so there is no later date to move to. Retry once the blockers are fixed, cancel it, or switch now.',
  COMMERCIAL_MODEL_RESCHEDULE_NOOP: 'It is already scheduled for the end of the paid period.',
  COMMERCIAL_MODEL_CHANGED_THIS_SECOND: 'The billing model was changed a moment ago. Wait a second and try again; nothing was changed.',
  COMMERCIAL_MODEL_FORBIDDEN: 'Only a SuperAdmin can change a restaurant\'s billing model.',
  IDEMPOTENCY_KEY_REUSED: 'This request was already sent with different details. Close the dialog and start again.',
  PLAN_VERSION_REQUIRED: 'Choose the plan version the restaurant will start on.',
  PRICING_CHOICE_REQUIRED: 'Choose how the restaurant is priced on PAYG.',
  PRICING_NOTHING_TO_KEEP: 'The restaurant has no current pricing to keep. Use the current PAYG terms.',
  REASON_REQUIRED: 'A reason is required (at least 5 characters).',
  SUBSCRIPTION_NOT_FOUND: 'The restaurant has no current subscription.',
};

export function mapModelError(error: unknown): ModelErrorInfo {
  if (!(error instanceof ApiError)) return { code: null, message: 'The request failed. Nothing was changed; check your connection and try again.', blockers: [], disabled: false };
  const code = error.code ?? null;
  const details = error.details as { blockers?: Blocker[] } | undefined;
  const blockers = Array.isArray(details?.blockers) ? details!.blockers! : [];
  const disabled = code === 'COMMERCIAL_MODEL_TRANSITIONS_DISABLED';
  if (code && MESSAGES[code]) return { code, message: MESSAGES[code], blockers, disabled };
  if (error.status === 403) return { code, message: 'You are not allowed to do this.', blockers, disabled };
  if (error.status === 429) return { code, message: 'Too many attempts. Wait a moment and try again.', blockers, disabled };
  return { code, message: error.message || 'The request failed. Nothing was changed.', blockers, disabled };
}

/** The model a restaurant can move to from where it is, or null when this path does not support it (legacy weekly). */
export const targetFor = (current: ModelKey | null): 'payg' | 'monthly_subscription' | null =>
  current === 'payg' ? 'monthly_subscription' : current === 'monthly_subscription' ? 'payg' : null;

/** One idempotency key per dialog opening: resubmitting (double click, retry after a timeout) can never switch twice. */
export const newIdempotencyKey = (): string =>
  (typeof crypto !== 'undefined' && 'randomUUID' in crypto ? crypto.randomUUID() : `k-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`);
