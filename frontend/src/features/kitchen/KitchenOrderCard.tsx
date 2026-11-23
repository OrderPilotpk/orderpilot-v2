import { Loader2 } from 'lucide-react';
import { KitchenOrder } from '../../api/kitchen.api';
import { cn } from '../../lib/utils';
import { getKitchenReadyContext } from './kitchenOrderPolicy';
import {
  AGE_TONE_EDGE,
  AGE_TONE_TEXT,
  AGE_TONE_WORD,
  fulfillmentLabel,
  ticketAgeLabel,
  ticketAgeMinutes,
  ticketAgeTone,
  ticketNextAction,
} from './kitchenTicketUi';

export interface KitchenOrderCardProps {
  order: KitchenOrder;
  onClick?: () => void;
  /** The one next step (start preparing / mark ready). Omitted on the drag overlay. */
  onAdvance?: (order: KitchenOrder) => void;
  advancePending?: boolean;
  isOverlay?: boolean;
  isDragging?: boolean;
  isDraggable?: boolean;
  now?: number;
}

/**
 * A kitchen ticket in the chit style of the order board: order number and age on top, the fulfilment, the item lines
 * with their notes, and one next action. Age turns to "Waiting long" / "Late" in words and colour, never by flashing.
 */
export function KitchenOrderCard({
  order,
  onClick,
  onAdvance,
  advancePending = false,
  isOverlay = false,
  isDragging = false,
  now,
}: KitchenOrderCardProps) {
  const minutes = ticketAgeMinutes(order.placedAt || order.createdAt, now);
  const tone = ticketAgeTone(minutes, order.status);
  const next = ticketNextAction(order.status);
  const totalItemCount = order.items.reduce((sum, item) => sum + item.quantity, 0);

  return (
    <article
      onClick={onClick}
      aria-label={`Ticket ${order.orderNumber}`}
      className={cn(
        'flex flex-col gap-3 rounded-xl border-y border-r border-l-4 bg-paper p-4 text-left',
        AGE_TONE_EDGE[tone],
        isOverlay ? 'cursor-grabbing border-y-accent border-r-accent shadow-raised' : isDragging ? 'border-dashed border-y-line-strong border-r-line-strong opacity-40' : 'border-y-line border-r-line',
        onClick && !isOverlay && 'cursor-pointer hover:border-line-strong',
      )}
    >
      <header className="flex items-start justify-between gap-3">
        <div className="min-w-0">
          <button
            type="button"
            onClick={(e) => { e.stopPropagation(); onClick?.(); }}
            className="min-h-[44px] rounded text-left text-lg font-semibold tabular-nums text-ink hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent sm:min-h-0"
            aria-label={`Open ticket ${order.orderNumber}`}
          >
            {order.orderNumber}
          </button>
          <p className="text-sm text-ink-muted">
            {fulfillmentLabel(order.fulfillmentType, order.tableNumber)} · {totalItemCount} item{totalItemCount === 1 ? '' : 's'}
          </p>
        </div>
        <p className={cn('shrink-0 text-right text-sm font-medium tabular-nums', AGE_TONE_TEXT[tone])} data-testid="ticket-age">
          {ticketAgeLabel(minutes)}
          {AGE_TONE_WORD[tone] && <span className="block text-xs font-semibold">{AGE_TONE_WORD[tone]}</span>}
        </p>
      </header>

      <ul className="divide-y divide-line border-y border-line">
        {order.items.map((item) => (
          <li key={item.id} className="py-2">
            <p className="text-base text-ink">
              <span className="inline-block min-w-[2rem] font-semibold tabular-nums">{item.quantity}×</span>
              {item.name}
            </p>
            {item.variant && <p className="pl-8 text-sm text-ink-muted">Variant: {item.variant}</p>}
            {item.addOns && item.addOns.length > 0 && (
              <p className="pl-8 text-sm text-ink-muted">
                +{' '}
                {item.addOns.map((a) => (typeof a === 'string' ? a : a.name)).filter(Boolean).join(', ')}
              </p>
            )}
            {item.dealComponents && item.dealComponents.length > 0 && (
              <p className="pl-8 text-sm text-ink-muted">Includes: {item.dealComponents.map((component) => `${component.quantity || 1}× ${component.name || 'Item'}`).join(', ')}</p>
            )}
            {item.specialInstructions && (
              <div className="ml-8 mt-1.5 rounded-lg border border-warning/40 bg-warning-soft px-2.5 py-1.5">
                <p className="text-xs font-semibold text-warning">Special instruction</p>
                <p className="text-sm font-medium text-ink">{item.specialInstructions}</p>
              </div>
            )}
          </li>
        ))}
      </ul>

      {order.orderNote && (
        <div className="rounded-lg border border-warning/40 bg-warning-soft px-3 py-2">
          <p className="text-xs font-semibold text-warning">Special instruction</p>
          <p className="text-sm font-medium text-ink">{order.orderNote}</p>
        </div>
      )}

      {order.status === 'ready' ? (
        <p className="text-sm font-medium text-success">{getKitchenReadyContext(order.fulfillmentType)}</p>
      ) : next && onAdvance && !isOverlay ? (
        <button
          type="button"
          disabled={advancePending}
          onClick={(e) => { e.stopPropagation(); onAdvance(order); }}
          aria-label={`${next.label} ${order.orderNumber}`}
          className="inline-flex h-11 w-full items-center justify-center gap-2 rounded-lg bg-accent px-4 text-sm font-semibold text-accent-on hover:bg-accent-strong focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2 disabled:opacity-60"
        >
          {advancePending && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}
          {next.label}
        </button>
      ) : null}
    </article>
  );
}
