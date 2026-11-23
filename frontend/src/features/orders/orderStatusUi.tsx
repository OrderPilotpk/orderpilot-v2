import { cn } from '../../lib/utils';

/**
 * How an order's stage is written on the daily screens: a small dot and a plain word, never a pill. Colour carries meaning only:
 * warning = waiting for you, accent = ready for you to hand over, success = done, danger = a problem, neutral = in hand.
 */
type Tone = 'warning' | 'neutral' | 'accent' | 'success' | 'danger';

const TONE_DOT: Record<Tone, string> = {
  warning: 'bg-warning',
  neutral: 'bg-ink-subtle',
  accent: 'bg-accent',
  success: 'bg-success',
  danger: 'bg-danger',
};

export function orderStatusLabel(status: string, fulfillmentType?: string | null): string {
  switch (String(status).toLowerCase()) {
    case 'new':
    case 'pending':
      return 'New';
    case 'confirmed':
      return 'Confirmed';
    case 'preparing':
      return 'In the kitchen';
    case 'ready':
      return 'Ready';
    case 'completed':
      return fulfillmentType === 'delivery' ? 'Delivered' : fulfillmentType === 'pickup' ? 'Collected' : 'Completed';
    case 'cancelled':
      return 'Cancelled';
    default:
      return String(status);
  }
}

export function orderStatusTone(status: string): Tone {
  switch (String(status).toLowerCase()) {
    case 'new':
    case 'pending':
      return 'warning';
    case 'ready':
      return 'accent';
    case 'completed':
      return 'success';
    case 'cancelled':
      return 'danger';
    default:
      return 'neutral';
  }
}

export function StatusLabel({ status, fulfillmentType, className }: { status: string; fulfillmentType?: string | null; className?: string }) {
  return (
    <span className={cn('inline-flex items-center gap-1.5 whitespace-nowrap text-sm font-medium text-ink', className)} data-status={status}>
      <span className={cn('h-2 w-2 shrink-0 rounded-full', TONE_DOT[orderStatusTone(status)])} aria-hidden="true" />
      {orderStatusLabel(status, fulfillmentType)}
    </span>
  );
}

/** The stages an order passes through, in order. Used by the order sheet to show where this order is. */
export const ORDER_STAGES = ['new', 'confirmed', 'preparing', 'ready', 'completed'] as const;
