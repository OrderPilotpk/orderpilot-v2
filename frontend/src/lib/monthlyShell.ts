import type { AiUsage, OwnerSubscription } from '../features/billing/subscription/subscriptionBillingApi';
import type { AccessStatus, FeatureEntitlement } from '../types';

/**
 * Presentation helpers for a restaurant on a monthly subscription (Phase 4, workstream E). Everything here only presents what
 * Laravel reported (GET /billing/subscription, /auth/me access + entitlements); it never derives a state or a date of its own.
 * A pay-as-you-go restaurant never reaches any of this: every entry point checks `isMonthlyAccess` first.
 */

export function isMonthlyAccess(access: Pick<AccessStatus, 'billing_mode'> | null | undefined): boolean {
  return access?.billing_mode === 'monthly';
}

/** The sidebar, bottom bar and page title say "Billing" for a monthly restaurant: it has no wallet. Every other label is untouched. */
export function billingNavLabel(label: string, href: string, access: Pick<AccessStatus, 'billing_mode'> | null | undefined): string {
  return href === '/billing' && isMonthlyAccess(access) ? 'Billing' : label;
}

/** A calendar date in the restaurant's time zone (no clock time). */
export function dayInZone(iso: string | null | undefined, timeZone: string | null | undefined): string {
  if (!iso) return '';
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return '';
  try {
    return new Intl.DateTimeFormat('en-PK', { day: 'numeric', month: 'short', year: 'numeric', timeZone: timeZone || 'Asia/Karachi' }).format(date);
  } catch {
    return new Intl.DateTimeFormat('en-PK', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' }).format(date);
  }
}

export type ShellTone = 'info' | 'warning' | 'danger';

export interface MonthlyBannerView {
  /** Stable key of the derived state, for tests and styling. */
  key: 'trialing' | 'renewal_due' | 'cancel_at_period_end' | 'grace' | 'expired' | 'cancelled';
  tone: ShellTone;
  headline: string;
  detail: string;
  cta: string;
}

const CONTINUES = 'You can still sign in, use billing and payment, read your inbox, finish existing orders and keep your public menu online.';

/**
 * The one banner a monthly restaurant sees, from its derived subscription state. Null when nothing needs saying (an active plan
 * with no renewal invoice yet, or no subscription at all). Which ordering and AI features stop in each state is the server's rule
 * (spec 10.3); this only says it in words, always with the date in the restaurant's time zone.
 */
export function monthlyBannerView(sub: OwnerSubscription | null | undefined, timezone: string | null | undefined): MonthlyBannerView | null {
  if (!sub) return null;
  const covered = dayInZone(sub.covered_until, timezone);
  const graceEnd = dayInZone(sub.grace_ends_at, timezone);
  // "Paid until" only for a paid period; an older server without paid_until keeps the covered date (QA-BILL-13).
  const paid = sub.paid_until === undefined ? covered : dayInZone(sub.paid_until, timezone);
  const trialEnd = dayInZone(sub.trial_ends_at ?? sub.covered_until, timezone);
  switch (sub.state) {
    case 'trialing':
      return {
        key: 'trialing', tone: 'info',
        headline: trialEnd ? `Your free trial ends on ${trialEnd}.` : 'You are on a free trial.',
        detail: 'Everything in your plan is available now. Pay your invoice before the trial ends so new orders and the AI assistant keep working.',
        cta: 'Open billing',
      };
    case 'active':
      if (sub.cancel_at_period_end || sub.flags.cancel_at_period_end) {
        const end = dayInZone(sub.cancel_effective_at ?? sub.covered_until, timezone);
        return {
          key: 'cancel_at_period_end', tone: 'warning',
          headline: end ? `Your subscription ends on ${end} and will not renew.` : 'Your subscription will end at the end of the paid period and will not renew.',
          detail: 'Everything keeps working until then. After that, new orders and the AI assistant stop.',
          cta: 'Open billing',
        };
      }
      if (sub.flags.invoice_open) {
        return {
          key: 'renewal_due', tone: 'info',
          headline: paid ? `Your renewal invoice is ready. Your plan is paid until ${paid}.` : 'Your renewal invoice is ready.',
          detail: sub.flags.payment_pending
            ? 'Your payment was submitted and is waiting to be verified. Your plan does not extend until it is.'
            : 'Pay it before your plan ends so new orders and the AI assistant keep working.',
          cta: 'Open billing',
        };
      }
      return null;
    case 'grace':
      return {
        key: 'grace', tone: 'warning',
        headline: graceEnd ? `Your payment is overdue. Pay by ${graceEnd} to keep your plan.` : 'Your payment is overdue. Please pay as soon as you can.',
        detail: 'Your plan still works for now. If the invoice is not paid in time, new orders and the AI assistant stop.',
        cta: 'Open billing',
      };
    case 'expired':
      return {
        key: 'expired', tone: 'danger',
        headline: 'Your plan has ended. New orders and the AI assistant are stopped.',
        detail: `${CONTINUES} Both start again after your payment is verified.`,
        cta: 'Open billing',
      };
    case 'cancelled':
      return {
        key: 'cancelled', tone: 'danger',
        headline: 'Your subscription was cancelled. New orders and the AI assistant are stopped.',
        detail: `${CONTINUES} To start again, pay the open invoice if there is one, or contact OrderPilot support.`,
        cta: 'Open billing',
      };
    default:
      return null;
  }
}

export interface MonthlyChipView {
  /** Short visible text, e.g. "Paid until 10 Jan 2027". */
  text: string;
  /** The full sentence for assistive technology. */
  label: string;
  tone: ShellTone;
}

/** The compact validity chip in the top bar: the one date that matters in the current state, in the business time zone. */
export function monthlyChipView(sub: OwnerSubscription | null | undefined, timezone: string | null | undefined): MonthlyChipView | null {
  if (!sub) return null;
  const covered = dayInZone(sub.covered_until, timezone);
  switch (sub.state) {
    case 'trialing': {
      const end = dayInZone(sub.trial_ends_at ?? sub.covered_until, timezone);
      return end ? { text: `Trial until ${end}`, label: `Trial until ${end}. Free trial. Open billing.`, tone: 'info' } : { text: 'Free trial', label: 'Free trial. Open billing.', tone: 'info' };
    }
    case 'active': {
      if (sub.cancel_at_period_end || sub.flags.cancel_at_period_end) {
        const end = dayInZone(sub.cancel_effective_at ?? sub.covered_until, timezone);
        return { text: end ? `Ends ${end}` : 'Ending', label: `${end ? `Ends ${end}` : 'Ending'}. The subscription will not renew. Open billing.`, tone: 'warning' };
      }
      // "Paid until" only for a period that was paid; an older server without paid_until keeps the covered date (QA-BILL-13).
      const paid = sub.paid_until === undefined ? covered : dayInZone(sub.paid_until, timezone);
      if (paid) return { text: `Paid until ${paid}`, label: `Paid until ${paid}. Open billing.`, tone: 'info' };
      return covered ? { text: `Active until ${covered}`, label: `Active until ${covered}. Open billing.`, tone: 'info' } : { text: 'Active', label: 'Plan active. Open billing.', tone: 'info' };
    }
    case 'grace': {
      const end = dayInZone(sub.grace_ends_at, timezone);
      return { text: end ? `Pay by ${end}` : 'Payment overdue', label: `${end ? `Pay by ${end}` : 'Payment overdue'}. Your payment is overdue. Open billing.`, tone: 'warning' };
    }
    case 'expired':
      return { text: covered ? `Ended ${covered}` : 'Plan ended', label: `${covered ? `Ended ${covered}` : 'Plan ended'}. Your plan has ended. Open billing.`, tone: 'danger' };
    case 'cancelled':
      return { text: 'Cancelled', label: 'Cancelled. Your subscription was cancelled. Open billing.', tone: 'danger' };
    default:
      return null;
  }
}

/** The AI limit line, only when a daily limit really applies (never an unlimited or unknown plan). */
export function aiUsageSummary(usage: AiUsage | null | undefined, timezone: string | null | undefined): { text: string; reached: boolean; resets: string } | null {
  if (!usage || !usage.applies || usage.limit === null || usage.limit <= 0) return null;
  const used = Math.max(0, usage.used_today ?? 0);
  const reached = used >= usage.limit;
  return { text: `${used} of ${usage.limit} AI replies used today`, reached, resets: usage.resets_at ? `Starts again ${dayInZone(usage.resets_at, usage.timezone || timezone)}` : '' };
}

export type MonthlyLock = 'not_in_plan' | 'subscription_inactive' | 'account_not_operational' | 'owner_switch' | 'admin_switch' | 'unavailable' | 'unknown';

/**
 * Why a feature is locked for a monthly restaurant, from the reason code Laravel reported (EntitlementResolver). The owner's own
 * switch is not an entitlement: it is reported separately as the AI reason, so it is mapped by `monthlyAiReason`.
 */
export function monthlyLockFor(entitlement: FeatureEntitlement | undefined): MonthlyLock | null {
  if (!entitlement || typeof entitlement.allowed !== 'boolean') return 'unknown';
  if (entitlement.allowed) return null;
  switch (entitlement.reason_code) {
    case 'SUBSCRIPTION_INACTIVE': return 'subscription_inactive';
    case 'ACCOUNT_NOT_OPERATIONAL': return 'account_not_operational';
    case 'FEATURE_NOT_IN_PLAN': case 'ADMIN_OPT_IN_REQUIRED': case 'ADDON_NOT_PURCHASED': return 'not_in_plan';
    case 'ADMIN_OVERRIDE_DISABLED': return 'admin_switch';
    case 'FEATURE_NOT_AVAILABLE': case 'FEATURE_UNKNOWN': return 'unavailable';
    default:
      if (entitlement.state === 'unavailable') return 'unavailable';
      return 'not_in_plan';
  }
}

export const MONTHLY_LOCK_COPY: Record<MonthlyLock, string> = {
  not_in_plan: 'This feature is not included in your current plan.',
  subscription_inactive: 'Your subscription is not active, so this feature is stopped. It comes back after your payment is verified.',
  account_not_operational: 'Your account is not active right now, so this feature is stopped. Please contact OrderPilot support.',
  owner_switch: 'You turned this feature off in Settings.',
  admin_switch: 'OrderPilot has turned this feature off for your restaurant.',
  unavailable: 'This feature is not available yet.',
  unknown: 'We could not confirm your access to this feature right now.',
};

/** The AI status line of a monthly restaurant, from the reason Laravel reported. Never mentions a wallet or commission. */
export function monthlyAiStatusLabel(reason: string | null, entitled: boolean, requestedOn: boolean): string {
  if (reason === 'SUBSCRIPTION_INACTIVE') return 'Stopped — Your subscription is not active';
  if (reason === 'FEATURE_NOT_IN_PLAN' || reason === 'PLAN_NOT_CONFIGURED' || reason === 'FEATURE_NOT_ENTITLED' || reason === 'ADMIN_OPT_IN_REQUIRED') return 'Unavailable — Not included in your plan';
  if (reason === 'ADMIN_OVERRIDE_DISABLED') return 'Turned off by OrderPilot';
  if (reason === 'ACCOUNT_NOT_OPERATIONAL') return 'Unavailable — Account not active';
  if (!requestedOn || reason === 'AI_REQUESTED_DISABLED') return 'Turned Off';
  if (!entitled) return 'Unavailable — Not included in your plan';
  return 'Unavailable';
}
