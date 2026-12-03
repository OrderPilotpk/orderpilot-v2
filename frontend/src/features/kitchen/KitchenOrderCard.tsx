import { Check, Loader2 } from 'lucide-react';
import { KitchenOrder } from '../../api/kitchen.api';
import { cn } from '../../lib/utils';
import type { AllDayItemSummary } from './kitchenPrepState';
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

export function PrepCheckCircle({
  checked,
  itemName,
  onToggle,
}: {
  checked: boolean;
  itemName: string;
  onToggle: () => void;
}) {
  return (
    <label
      onClick={(e) => e.stopPropagation()}
      onPointerDown={(e) => e.stopPropagation()}
      className="-my-1 -mr-1 inline-flex h-10 w-10 shrink-0 cursor-pointer items-center justify-center rounded-full"
      title={checked ? `Uncheck ${itemName}` : `Mark ${itemName} prepared`}
    >
      <input
        type="checkbox"
        checked={checked}
        onChange={onToggle}
        aria-label={`Mark ${itemName} prepared`}
        className="peer sr-only"
      />
      <span
        aria-hidden="true"
        className={cn(
          'flex h-6 w-6 items-center justify-center rounded-full border-2 transition-colors peer-focus-visible:ring-2 peer-focus-visible:ring-accent peer-focus-visible:ring-offset-1',
          checked
            ? 'border-accent bg-accent text-accent-on'
            : 'border-line-strong bg-paper text-transparent hover:border-accent',
        )}
      >
        <Check className="h-3.5 w-3.5 stroke-[2.5]" />
      </span>
    </label>
  );
}

export function AllDayPrepPanel({
  items,
  remainingCount,
  className,
}: {
  items: AllDayItemSummary[];
  remainingCount: number;
  className?: string;
}) {
  return (
    <section aria-label="All-day preparation totals" className={cn('rounded-xl border border-line bg-paper p-3.5', className)}>
      <div className="mb-2 flex items-center justify-between gap-2">
        <h2 className="text-sm font-semibold text-ink">All-day prep count</h2>
        <span className="text-xs text-ink-muted tabular-nums">
          {remainingCount} remaining
        </span>
      </div>
      {items.length === 0 ? (
        <p className="text-sm text-ink-muted">No active dishes waiting to be prepared.</p>
      ) : (
        <div className="flex flex-wrap gap-2">
          {items.map((item) => (
            <div
              key={item.key}
              className={cn(
                'inline-flex items-center gap-2 rounded-lg border px-2.5 py-1.5 text-sm',
                item.remaining === 0
                  ? 'border-line bg-counter text-ink-subtle line-through'
                  : 'border-line bg-counter text-ink',
              )}
            >
              <span className="rounded bg-paper px-1.5 py-0.5 font-mono text-xs font-semibold tabular-nums text-ink">
                {item.remaining}×
              </span>
              <span className="font-medium">{item.name}</span>
              {item.variant && <span className="text-xs text-ink-muted">({item.variant})</span>}
            </div>
          ))}
        </div>
      )}
    </section>
  );
}

export interface KitchenOrderCardProps {
  order: KitchenOrder;
  onClick?: () => void;
  /** The one next step (start preparing / mark ready). Omitted on the drag overlay. */
  onAdvance?: (order: KitchenOrder) => void;
  advancePending?: boolean;
  checkedItemIds?: string[];
  onToggleItem?: (orderId: string, itemId: string) => void;
  isOverlay?: boolean;
  isDragging?: boolean;
  isDraggable?: boolean;
  now?: number;
}

/**
 * A kitchen ticket in the chit style of the order board: order number and age on top, the fulfilment, the item lines
 * with their notes and prep check-offs, and one next action. Age turns to "Waiting long" / "Late" in words and colour,
 * never by flashing.
 */
export function KitchenOrderCard({
  order,
  onClick,
  onAdvance,
  advancePending = false,
  checkedItemIds = [],
  onToggleItem,
  isOverlay = false,
  isDragging = false,
  now,
}: KitchenOrderCardProps) {
  const minutes = ticketAgeMinutes(order.placedAt || order.createdAt, now);
  const tone = ticketAgeTone(minutes, order.status);
  const next = ticketNextAction(order.status);
  const totalItemCount = order.items.reduce((sum, item) => sum + item.quantity, 0);
  const canCheckItems = order.status !== 'ready' && Boolean(onToggleItem) && !isOverlay;
  const checkedSet = new Set(checkedItemIds);
  const checkedCount = canCheckItems ? order.items.filter((item) => checkedSet.has(item.id)).length : 0;
  const allPrepped = canCheckItems && order.items.length > 0 && checkedCount === order.items.length;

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
            {canCheckItems && checkedCount > 0 && (
              <span className={cn('ml-1.5 font-semibold tabular-nums', allPrepped ? 'text-accent-strong' : 'text-ink')}>
                · {checkedCount}/{order.items.length} prepped
              </span>
            )}
          </p>
        </div>
        <p className={cn('shrink-0 text-right text-sm font-medium tabular-nums', AGE_TONE_TEXT[tone])} data-testid="ticket-age">
          {ticketAgeLabel(minutes)}
          {AGE_TONE_WORD[tone] && <span className="block text-xs font-semibold">{AGE_TONE_WORD[tone]}</span>}
        </p>
      </header>

      <ul className="divide-y divide-line border-y border-line">
        {order.items.map((item) => {
          const isChecked = canCheckItems && checkedSet.has(item.id);
          return (
            <li key={item.id} className={cn('py-2 transition-colors', isChecked && 'opacity-70')}>
              <div className="flex items-start justify-between gap-2">
                <div className="min-w-0 flex-1">
                  <p className={cn('text-base text-ink', isChecked && 'text-ink-muted line-through')}>
                    <span className="inline-block min-w-[2rem] font-semibold tabular-nums">{item.quantity}×</span>
                    {item.name}
                  </p>
                  {item.variant && <p className={cn('pl-8 text-sm text-ink-muted', isChecked && 'line-through')}>Variant: {item.variant}</p>}
                  {item.addOns && item.addOns.length > 0 && (
                    <p className={cn('pl-8 text-sm text-ink-muted', isChecked && 'line-through')}>
                      +{' '}
                      {item.addOns.map((a) => (typeof a === 'string' ? a : a.name)).filter(Boolean).join(', ')}
                    </p>
                  )}
                  {item.dealComponents && item.dealComponents.length > 0 && (
                    <p className={cn('pl-8 text-sm text-ink-muted', isChecked && 'line-through')}>
                      Includes: {item.dealComponents.map((component) => `${component.quantity || 1}× ${component.name || 'Item'}`).join(', ')}
                    </p>
                  )}
                  {item.specialInstructions && (
                    <div className="ml-8 mt-1.5 rounded-lg border border-warning/40 bg-warning-soft px-2.5 py-1.5">
                      <p className="text-xs font-semibold text-warning">Special instruction</p>
                      <p className="text-sm font-medium text-ink">{item.specialInstructions}</p>
                    </div>
                  )}
                </div>
                {canCheckItems && onToggleItem && (
                  <PrepCheckCircle
                    checked={isChecked}
                    itemName={item.name}
                    onToggle={() => onToggleItem(order.id, item.id)}
                  />
                )}
              </div>
            </li>
          );
        })}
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
