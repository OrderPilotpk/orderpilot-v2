import { ApiError } from '../../../../api/http';
import { formatPrice } from '../plans/planLogic';
import type { PaymentException, PaymentStatus } from './subscriptionTypes';

export const money = formatPrice;

export const STATUS_TABS: Array<{ value: PaymentStatus; label: string }> = [
  { value: 'pending_verification', label: 'Pending' },
  { value: 'verified', label: 'Verified' },
  { value: 'rejected', label: 'Rejected' },
  { value: 'reversed', label: 'Reversed' },
];

export const STATUS_LABEL: Record<PaymentStatus, string> = { pending_verification: 'Pending verification', verified: 'Verified', rejected: 'Rejected', reversed: 'Reversed' };
export const STATUS_VARIANT: Record<PaymentStatus, 'warning' | 'success' | 'danger' | 'neutral'> = { pending_verification: 'warning', verified: 'success', rejected: 'danger', reversed: 'neutral' };

export const STATE_LABEL: Record<string, string> = { trialing: 'Trial', active: 'Active', grace: 'Grace period', expired: 'Expired', cancelled: 'Cancelled' };
export const STATE_VARIANT: Record<string, 'warning' | 'success' | 'danger' | 'neutral'> = { trialing: 'neutral', active: 'success', grace: 'warning', expired: 'danger', cancelled: 'neutral' };

export const KIND_LABEL: Record<string, string> = {
  duplicate_transfer: 'Duplicate transfer', incorrect_amount: 'Incorrect amount', overpayment: 'Overpayment', underpayment: 'Underpayment', unmatched_receipt: 'Unmatched receipt',
  payment_not_activatable: 'Payment for an inactive subscription',
};
/** The kinds an administrator may open by hand; `payment_not_activatable` is created by the system only. */
export const MANUAL_KINDS = ['duplicate_transfer', 'incorrect_amount', 'overpayment', 'underpayment', 'unmatched_receipt'] as const;
export const METHOD_LABEL: Record<string, string> = { bank_transfer: 'Bank transfer', raast: 'Raast', easypaisa: 'Easypaisa', jazzcash: 'JazzCash' };
export const METHODS = ['bank_transfer', 'raast', 'easypaisa', 'jazzcash'] as const;
export const RESOLUTION_LABEL: Record<string, string> = { applied_to_pending_invoice: 'Linked to an invoice', refunded_off_platform: 'Refunded outside OrderPilot', closed_no_action: 'Dismissed' };

export const formatDateTime = (iso: string | null | undefined): string => (iso ? new Date(iso).toLocaleString('en-PK', { dateStyle: 'medium', timeStyle: 'short' }) : '—');
export const formatDate = (iso: string | null | undefined): string => (iso ? new Date(iso).toLocaleDateString('en-PK', { dateStyle: 'medium' }) : '—');

/** "3 h", "2 d" since the payment was submitted. */
export function ageOf(iso: string | null | undefined, now = Date.now()): string {
  if (!iso) return '—';
  const minutes = Math.max(0, Math.floor((now - new Date(iso).getTime()) / 60_000));
  if (minutes < 60) return `${minutes} min`;
  const hours = Math.floor(minutes / 60);
  return hours < 48 ? `${hours} h` : `${Math.floor(hours / 24)} d`;
}

/** Rupees typed by an administrator ("5000", "5,000.50") to integer minor units; null when it is not a valid amount with at most two decimals. */
export function rupeesToMinor(text: string): number | null {
  const clean = text.trim().replace(/,/g, '');
  if (!/^\d+(\.\d{1,2})?$/.test(clean)) return null;
  const [whole, frac = ''] = clean.split('.');
  return Number(whole) * 100 + Number(frac.padEnd(2, '0'));
}

export interface SubscriptionErrorInfo { code: string | null; message: string; servicingDisabled: boolean; sameActor: boolean }

const MESSAGES: Record<string, string> = {
  SUBSCRIPTION_SERVICING_DISABLED: 'Monthly subscription servicing is switched off on this server. Nothing was changed. You can still read everything; changes are disabled until it is switched on.',
  PAYMENT_SAME_ACTOR: 'A different administrator must do this. The person who submitted a payment cannot verify it, and the person who requested a refund cannot confirm it. There is no override: ask another SuperAdmin.',
  SUBSCRIPTION_PAYMENT_AMOUNT_MISMATCH: 'The amount does not match the invoice. Enter exactly what the bank shows; the invoice amount is fixed and a different amount cannot be verified.',
  SUBSCRIPTION_PAYMENT_INVALID_TRANSITION: 'This payment is no longer in a state where that action is allowed (someone may have just changed it). The list has been refreshed.',
  SUBSCRIPTION_REVERSAL_BLOCKED: 'This payment cannot be reversed yet because another open invoice of this restaurant already has a payment waiting for verification. Nothing was changed. Reject or verify that payment first, then reverse this one.',
  SUBSCRIPTION_INVOICE_NOT_OPEN: 'This invoice is no longer open for payment.',
  SUBSCRIPTION_INVOICE_NOT_FOUND: 'This invoice no longer exists.',
  PAYMENT_REFERENCE_ALREADY_CLAIMED: 'This bank reference is already used by another payment, refund or exception.',
  SUBSCRIPTION_PAYMENT_ALREADY_PENDING: 'A payment for this invoice is already waiting for verification or has been verified.',
  SUBSCRIPTION_PAYMENT_REFERENCE_INVALID: 'The reference must have at least four letters or digits.',
  SUBSCRIPTION_REFUND_REFERENCE_INVALID: 'The refund reference must have at least four letters or digits and differ from the received money\'s reference.',
  SUBSCRIPTION_EXCEPTION_NOT_OPEN: 'This exception is already resolved.',
  SUBSCRIPTION_EXCEPTION_NOT_PENDING_REFUND: 'This exception is not waiting for a refund confirmation.',
  SUBSCRIPTION_EXCEPTION_CHANGED: 'This exception changed while you were working. The list has been refreshed.',
  SUBSCRIPTION_EXCEPTION_RESOLUTION_INVALID: 'That resolution is not allowed for this exception (a duplicate transfer can be refunded or dismissed, never linked).',
  SUBSCRIPTION_EXCEPTION_INVALID: 'Check the exception details and try again.',
  REASON_REQUIRED: 'A reason is required (at least a few words).',
  SUBSCRIPTION_INVOICE_HAS_LIVE_PAYMENT: 'This invoice has a pending or verified payment. Reject that payment first, then void the invoice.',
  SUBSCRIPTION_STILL_COVERED: 'The subscription is still covered, so a reactivation invoice is not needed.',
  SUBSCRIPTION_INVOICE_ALREADY_OPEN: 'The restaurant already has an open invoice.',
  SUBSCRIPTION_NOT_FOUND: 'This restaurant has no current subscription.',
  SUBSCRIPTION_INACTIVE: 'The subscription is closed, so no invoice can be issued.',
  GRANT_ALREADY_ACTIVE: 'This feature already has an active grant. Revoke it first.',
  GRANT_EXPIRY_INVALID: 'The expiry must be in the future.',
  FEATURE_NOT_GRANTABLE: 'This feature cannot be granted (it is unavailable, opt-in, or not selectable in plans).',
  SUBSCRIPTION_NOT_MONTHLY: 'Feature grants apply to monthly restaurants only.',
  SUBSCRIPTION_PAYMENT_PROOF_UNAVAILABLE: 'Payment proof file is unavailable.',
  GRANT_NOT_FOUND: 'This grant no longer exists.',
  COMMERCIAL_MODEL_TRANSITION_PENDING: 'A billing-model switch is pending for this restaurant. Subscription controls are unavailable until it has run or been cancelled.',
  SUBSCRIPTION_VERSION_CONFLICT: 'This subscription changed while you were working. The screen has been refreshed; review it and try again.',
  SUBSCRIPTION_CLOSED: 'The subscription is closed. A closed subscription is never reopened: assign a new subscription instead.',
  SUBSCRIPTION_ALREADY_CURRENT: 'This restaurant already has a current subscription.',
  BUSINESS_NOT_APPROVED: 'Only an approved restaurant can be given a subscription.',
  PLAN_VERSION_NOT_AVAILABLE: 'That plan version is not available (it must be published and its plan not archived).',
  IDEMPOTENCY_KEY_REUSED: 'This request was already sent with different details. Close the dialog and start again.',
  IMMEDIATE_CANCELLATION_NOT_CONFIRMED: 'Confirm that coverage will end now.',
  CANCELLATION_NOT_WITHDRAWABLE: 'Only a cancellation at the end of the period can be withdrawn.',
  PLAN_CHANGE_ALREADY_SCHEDULED: 'A plan change is already scheduled. Cancel it first.',
  PLAN_CHANGE_NOT_SCHEDULED: 'No plan change is scheduled.',
  PLAN_CHANGE_ALREADY_APPLIED: 'An invoice for the new plan version was already issued, so the change can no longer be cancelled.',
  PLAN_CHANGE_NOTICE_TOO_SHORT: 'The change must take effect at least 30 days from now, unless the customer\'s consent is recorded.',
  PLAN_CHANGE_TOO_EARLY: 'The change must take effect after the start of every invoice already issued and every period already paid.',
  PLAN_CHANGE_SAME_VERSION: 'The subscription is already on this plan version.',
  PLAN_CHANGE_PRICE_CONFIRMATION_MISMATCH: 'The price difference changed since you reviewed it. Review the new prices and confirm again.',
  SUBSCRIPTION_CANCELLING: 'A cancelling subscription cannot be moved to another plan. Withdraw the cancellation first.',
};

/** Readable wording for every documented error code. Unknown server text is shown only when no code matches. */
export function mapSubscriptionError(error: unknown): SubscriptionErrorInfo {
  if (!(error instanceof ApiError)) return { code: null, message: 'The request failed. Nothing was changed; check your connection and try again.', servicingDisabled: false, sameActor: false };
  const code = error.code ?? null;
  const base = { code, servicingDisabled: code === 'SUBSCRIPTION_SERVICING_DISABLED', sameActor: code === 'PAYMENT_SAME_ACTOR' };
  if (code && MESSAGES[code]) return { ...base, message: MESSAGES[code] };
  if (error.status === 403) return { ...base, message: 'You are not allowed to do this.' };
  if (error.status === 429) return { ...base, message: 'Too many attempts. Wait a moment and try again.' };
  if (error.status === 404) return { ...base, message: 'This record no longer exists. The list has been refreshed.' };
  return { ...base, message: error.message || 'The request failed. Nothing was changed.' };
}

export const exceptionAwaiting = (e: PaymentException): boolean => e.status === 'open' && e.awaiting_second_administrator;

/** "+Rs. 3,000 per month", "-Rs. 3,000 per month" or "no change" for a plan-change price difference. */
export function priceDeltaLabel(deltaMinor: number): string {
  if (deltaMinor === 0) return 'no change in price';
  return `${deltaMinor > 0 ? '+' : '-'}${money(Math.abs(deltaMinor))} per month`;
}

/** The ISO instant for a date typed in a date field: the start of that day in UTC, so the same text always means the same instant. */
export const dayToIso = (day: string): string => new Date(`${day}T00:00:00.000Z`).toISOString();
export const isoToDay = (iso: string | null | undefined): string => (iso ? iso.slice(0, 10) : '');

/** One Idempotency-Key per opened dialog: a retry of the same submission reuses it, a new dialog gets a new one. */
export const newIdempotencyKey = (): string => `ui-${(globalThis.crypto?.randomUUID?.() ?? `${Date.now()}-${Math.random().toString(16).slice(2)}`)}`;
