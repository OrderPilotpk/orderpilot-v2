import { Copy, MessageCircle, Phone } from 'lucide-react';
import { toast } from 'sonner';
import { cn, timeAgo } from '../../lib/utils';
import type { Order } from '../../types';
import { ORDER_STAGES, orderStatusLabel } from './orderStatusUi';
import { orderStatusWhatsAppUrl } from './orderMessages';

/** Where this order is in its five stages. A cancelled order has no progress to show: the cancellation block says what happened. */
export function OrderProgress({ order }: { order: Pick<Order, 'status' | 'fulfillmentType'> }) {
  if (order.status === 'cancelled') return null;
  const normalized = order.status === 'pending' ? 'new' : order.status;
  const current = Math.max(0, ORDER_STAGES.indexOf(normalized as (typeof ORDER_STAGES)[number]));

  return (
    <ol aria-label="Order progress" className="flex items-start gap-1.5" data-testid="order-progress">
      {ORDER_STAGES.map((stage, index) => (
        <li key={stage} className="min-w-0 flex-1" aria-current={index === current ? 'step' : undefined}>
          <span className={cn('block h-1 rounded-full', index <= current ? 'bg-accent' : 'bg-line')} aria-hidden="true" />
          <span className={cn('mt-1.5 block text-xs leading-tight', index === current ? 'font-semibold text-ink' : 'text-ink-muted')}>{orderStatusLabel(stage, order.fulfillmentType)}</span>
        </li>
      ))}
    </ol>
  );
}

/** What happened to the order and when, newest first. Only events the server recorded are listed. */
export function StatusHistory({ events }: { events: NonNullable<Order['statusEvents']> }) {
  const rows = [...events].filter((event) => event.toStatus).sort((a, b) => String(b.createdAt ?? '').localeCompare(String(a.createdAt ?? '')));
  if (rows.length === 0) return null;

  return (
    <section aria-label="Order history" data-testid="order-history">
      <h3 className="mb-2 text-base font-semibold text-ink">History</h3>
      <ol className="divide-y divide-line rounded-xl border border-line bg-paper">
        {rows.map((event) => (
          <li key={event.id} className="px-4 py-3">
            <p className="flex items-baseline justify-between gap-3 text-sm">
              <span className="font-medium text-ink">{orderStatusLabel(event.toStatus)}</span>
              {event.createdAt && <span className="shrink-0 text-xs text-ink-muted">{timeAgo(event.createdAt)}</span>}
            </p>
            {event.reason && <p className="mt-0.5 text-sm text-ink-muted">{event.reason}</p>}
          </li>
        ))}
      </ol>
    </section>
  );
}

const actionButton =
  'inline-flex min-h-11 items-center justify-center gap-2 rounded-lg border border-line-strong bg-paper px-3 text-sm font-semibold text-ink transition-colors hover:bg-counter';

async function copyText(value: string, what: string) {
  try {
    await navigator.clipboard.writeText(value);
    toast.success(`${what} copied`);
  } catch {
    toast.error(`Could not copy the ${what.toLowerCase()}. Select it and copy by hand.`);
  }
}

/** Call and copy for the customer's phone, and copy for the address: 44px buttons, because the kitchen uses this with one thumb. */
export function ContactActions({ phone, address }: { phone?: string | null; address?: string | null }) {
  if (!phone && !address) return null;

  return (
    <div className="flex flex-wrap gap-2" data-testid="order-contact-actions">
      {phone && (
        <>
          <a href={`tel:${phone}`} className={actionButton} aria-label={`Call ${phone}`}>
            <Phone className="h-4 w-4" aria-hidden="true" />Call
          </a>
          <button type="button" onClick={() => copyText(phone, 'Phone number')} className={actionButton} aria-label="Copy phone number">
            <Copy className="h-4 w-4" aria-hidden="true" />Copy number
          </button>
        </>
      )}
      {address && (
        <button type="button" onClick={() => copyText(address, 'Address')} className={actionButton} aria-label="Copy address">
          <Copy className="h-4 w-4" aria-hidden="true" />Copy address
        </button>
      )}
    </div>
  );
}

/**
 * Opens WhatsApp with the customer's number and a ready-made message about where the order is. The owner reads it and
 * presses send there. Hidden when the order has no usable phone number, so it never opens an empty chat.
 */
export function SendStatusButton({ order, businessName }: { order: Pick<Order, 'orderNumber' | 'customerName' | 'customerPhone' | 'status' | 'fulfillmentType'>; businessName: string }) {
  const href = orderStatusWhatsAppUrl(order, businessName);
  if (!href) return null;

  return (
    <div data-testid="order-send-status">
      <a href={href} target="_blank" rel="noopener noreferrer" className={actionButton} aria-label={`Send ${order.customerName || 'the customer'} an update on WhatsApp`}>
        <MessageCircle className="h-4 w-4" aria-hidden="true" />Send update on WhatsApp
      </a>
      <p className="mt-1 text-xs text-ink-muted">Opens WhatsApp with the message ready. You press send.</p>
    </div>
  );
}
