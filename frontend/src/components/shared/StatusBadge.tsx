import { Badge } from '../ui/badge';
import { OrderStatus, PaymentStatus } from '../../types';

/**
 * Status labels on the four badge tones (neutral, success, warning, danger): soft background, strong text, sentence case, no
 * coloured dots and no pulsing. The tone carries the meaning: warning = waiting on someone, danger = a problem, success = done.
 */
type Tone = 'neutral' | 'success' | 'warning' | 'danger';
type Entry = { label: string; tone: Tone };

/** An unknown server value is still shown, in sentence case ("sending_now" -> "Sending now"), on the neutral tone. */
export function humanizeStatus(value: string): string {
  const words = String(value || '').replace(/[_-]+/g, ' ').trim().toLowerCase();
  return words ? words.charAt(0).toUpperCase() + words.slice(1) : '';
}

const ORDER: Record<string, Entry> = {
  new: { label: 'New order', tone: 'warning' },
  pending: { label: 'Pending', tone: 'warning' },
  confirmed: { label: 'Confirmed', tone: 'neutral' },
  preparing: { label: 'In the kitchen', tone: 'neutral' },
  ready: { label: 'Ready', tone: 'success' },
  completed: { label: 'Completed', tone: 'success' },
  cancelled: { label: 'Cancelled', tone: 'danger' },
};

const PAYMENT: Record<string, Entry> = {
  paid: { label: 'Paid', tone: 'success' },
  verification_pending: { label: 'Payment to verify', tone: 'warning' },
  awaiting_receipt: { label: 'Waiting for receipt', tone: 'warning' },
  rejected: { label: 'Payment rejected', tone: 'danger' },
  refunded: { label: 'Refunded', tone: 'neutral' },
};

/** Anything else that has a status (broadcast campaigns, generic records). */
const GENERIC: Record<string, Entry> = {
  ...ORDER,
  ...PAYMENT,
  ready: { label: 'Ready', tone: 'success' },
  rejected: { label: 'Rejected', tone: 'danger' },
  draft: { label: 'Draft', tone: 'neutral' },
  scheduled: { label: 'Scheduled', tone: 'neutral' },
  sending: { label: 'Sending', tone: 'warning' },
  sent: { label: 'Sent', tone: 'success' },
  failed: { label: 'Failed', tone: 'danger' },
  active: { label: 'Active', tone: 'success' },
  paused: { label: 'Paused', tone: 'warning' },
};

function ToneBadge({ entry, className }: { entry: Entry; className?: string }) {
  return (
    <Badge variant={entry.tone} className={className}>
      {entry.label}
    </Badge>
  );
}

const lookup = (table: Record<string, Entry>, status: string): Entry =>
  table[String(status || '').toLowerCase()] ?? { label: humanizeStatus(status), tone: 'neutral' };

export function OrderStatusBadge({
  status,
  fulfillmentType,
  className,
}: {
  status: OrderStatus | string;
  fulfillmentType?: string;
  className?: string;
}) {
  const key = String(status || '').toLowerCase();
  if (key === 'completed') {
    const label = fulfillmentType === 'delivery' ? 'Delivered' : fulfillmentType === 'pickup' ? 'Collected' : 'Completed';
    return <ToneBadge entry={{ label, tone: 'success' }} className={className} />;
  }
  return <ToneBadge entry={lookup(ORDER, status)} className={className} />;
}

export function PaymentStatusBadge({
  status,
  isCod,
  fulfillmentType,
  className,
}: {
  status: PaymentStatus | string;
  isCod?: boolean;
  fulfillmentType?: string;
  className?: string;
}) {
  if (String(status || '').toLowerCase() === 'pending') {
    const label = fulfillmentType === 'dine_in' && isCod ? 'Unpaid, pay at the table' : isCod ? 'Unpaid, cash on delivery' : 'Unpaid';
    return <ToneBadge entry={{ label, tone: 'warning' }} className={className} />;
  }
  return <ToneBadge entry={lookup(PAYMENT, status)} className={className} />;
}

interface StatusBadgeProps {
  status: OrderStatus | string;
  className?: string;
}

export function StatusBadge({ status, className }: StatusBadgeProps) {
  return <ToneBadge entry={lookup(GENERIC, status)} className={className} />;
}
