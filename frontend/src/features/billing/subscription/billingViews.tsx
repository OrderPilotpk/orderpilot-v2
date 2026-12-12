import { AlertTriangle, Ban, CheckCircle2, Clock, Hourglass, RotateCcw, ShieldAlert, XCircle } from 'lucide-react';
import { Badge } from '../../../components/ui/badge';
import type { SubscriptionInvoice, SubscriptionPaymentStatus, SubscriptionState } from './subscriptionBillingApi';

export type Tone = 'success' | 'warning' | 'danger' | 'neutral';
export type StatusView = { label: string; tone: Tone; Icon: typeof CheckCircle2 };

export const STATE_VIEW: Record<SubscriptionState, StatusView> = {
  trialing: { label: 'Free trial', tone: 'neutral', Icon: Hourglass },
  active: { label: 'Active', tone: 'success', Icon: CheckCircle2 },
  grace: { label: 'Payment overdue', tone: 'warning', Icon: AlertTriangle },
  expired: { label: 'Expired', tone: 'danger', Icon: ShieldAlert },
  cancelled: { label: 'Cancelled', tone: 'danger', Icon: Ban },
};

export const PAYMENT_VIEW: Record<SubscriptionPaymentStatus, StatusView> = {
  pending_verification: { label: 'Pending verification', tone: 'warning', Icon: Clock },
  verified: { label: 'Verified', tone: 'success', Icon: CheckCircle2 },
  rejected: { label: 'Rejected', tone: 'danger', Icon: XCircle },
  reversed: { label: 'Reversed', tone: 'neutral', Icon: RotateCcw },
};

export const INVOICE_STATUS: Record<SubscriptionInvoice['status'], StatusView> = {
  open: { label: 'Open', tone: 'warning', Icon: Clock },
  paid: { label: 'Paid', tone: 'success', Icon: CheckCircle2 },
  void: { label: 'Void', tone: 'neutral', Icon: Ban },
};

export const KIND_LABELS: Record<string, string> = { initial: 'First invoice', renewal: 'Renewal', reactivation: 'Reactivation' };

export function StatusBadge({ view, testId }: { view: StatusView; testId?: string }) {
  // The icon and the words carry the meaning; colour only reinforces it.
  return (
    <Badge variant={view.tone} data-testid={testId}>
      <view.Icon className="w-3.5 h-3.5" aria-hidden="true" />
      {view.label}
    </Badge>
  );
}

/** A calendar date in the restaurant's time zone (no clock time). */
export function dayInZone(iso: string | null | undefined, timeZone: string): string {
  if (!iso) return '';
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return '';
  try {
    return new Intl.DateTimeFormat('en-PK', { day: 'numeric', month: 'short', year: 'numeric', timeZone }).format(date);
  } catch {
    return new Intl.DateTimeFormat('en-PK', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' }).format(date);
  }
}
