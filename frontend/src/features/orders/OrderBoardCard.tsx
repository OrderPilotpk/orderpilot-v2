import type { MouseEvent, PointerEvent } from 'react';
import { ArrowRight, FastForward, Globe, MessageCircle, QrCode, Store, X } from 'lucide-react';
import type { Order } from '../../types';
import { cn, formatPKR } from '../../lib/utils';
import { isWebScreenshotOrder, orderSourceLabel, paymentMethodLabel } from './orderPresentation';
import { nextBoardAction } from './orderActionPolicy';

/** What a board card can do. Every callback is optional: a card only shows the buttons it was given. */
export interface BoardCardActions {
  /** The forward arrow (Confirm, Start preparing, Mark ready, Mark delivered). */
  onAdvance?: () => void;
  /** Confirmed orders only: start preparing and mark ready in one click. */
  onSkipToReady?: () => void;
  onVerifyPayment?: () => void;
  onRejectPayment?: () => void;
  onCancel?: () => void;
  /** A request for this order is running: the buttons wait. */
  busy?: boolean;
}

export interface PaymentBadge {
  label: string;
  tone: 'green' | 'amber' | 'sky' | 'rose' | 'slate';
}

/** Colour only where it means something: paid is calm, waiting is warning, a problem is danger, the rest is plain. */
const PAYMENT_TEXT: Record<PaymentBadge['tone'], { text: string; dot: string }> = {
  green: { text: 'text-success', dot: 'bg-success' },
  amber: { text: 'text-warning', dot: 'bg-warning' },
  sky: { text: 'text-ink-muted', dot: 'bg-ink-subtle' },
  rose: { text: 'text-danger', dot: 'bg-danger' },
  slate: { text: 'text-ink-muted', dot: 'bg-ink-subtle' },
};

/** One short label for the payment of an order, whatever its state. */
export function paymentBadgeFor(order: Order): PaymentBadge {
  const isCash = order.paymentMethod === 'cod' || order.paymentMethod === 'cash';
  const method = paymentMethodLabel(order);
  const web = isWebScreenshotOrder(order);

  switch (order.paymentStatus) {
    case 'awaiting_receipt':
      return { label: web ? 'Waiting for payment screenshot' : 'Awaiting receipt', tone: 'sky' };
    case 'verification_pending':
      return { label: web ? 'Screenshot received: verify' : 'Verify payment', tone: 'amber' };
    case 'rejected':
      return { label: web ? 'Rejected: new screenshot needed' : 'Payment rejected', tone: 'rose' };
    case 'failed':
      return { label: 'Payment failed', tone: 'rose' };
    case 'paid':
      return { label: isCash ? 'Paid' : `Paid · ${method}`, tone: 'green' };
    default:
      return isCash
        ? { label: order.fulfillmentType === 'dine_in' ? 'Pay at table' : order.fulfillmentType === 'pickup' ? 'Pay at pickup' : 'COD', tone: 'amber' }
        : { label: method ? `${method} · ${String(order.paymentStatus || 'pending').replace(/_/g, ' ')}` : 'Payment pending', tone: 'slate' };
  }
}

/** The lines of the card: quantity, then the dish. Three lines are shown on the board; the rest is counted, not hidden. */
const CHIT_LINES = 3;

function shortSourceLabel(source?: Order['source']): string {
  return source === 'qr_menu' ? 'QR' : source === 'web' ? 'Web' : source === 'manual' ? 'Manual' : 'WhatsApp';
}

function SourceMark({ order }: { order: Order }) {
  const Icon = order.source === 'qr_menu' ? QrCode : order.source === 'web' ? Globe : order.source === 'manual' ? Store : MessageCircle;

  return (
    <span title={orderSourceLabel(order.source)} className="inline-flex items-center gap-1 text-sm text-ink-muted">
      <Icon className="h-3.5 w-3.5" aria-hidden="true" />
      {shortSourceLabel(order.source)}
    </span>
  );
}

/** The age of an order in the short form of the design: "now", "2m ago", "3h ago", "4d ago". */
export function compactAge(createdAt: string | Date | null | undefined, nowMs: number = Date.now()): string {
  const then = createdAt ? new Date(createdAt).getTime() : NaN;
  if (Number.isNaN(then)) return '';
  const minutes = Math.max(0, Math.floor((nowMs - then) / 60_000));
  if (minutes < 1) return 'now';
  if (minutes < 60) return `${minutes}m ago`;
  const hours = Math.floor(minutes / 60);
  if (hours < 24) return `${hours}h ago`;
  return `${Math.floor(hours / 24)}d ago`;
}

const stop = (event: MouseEvent | PointerEvent) => event.stopPropagation();

const iconButton =
  'inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-lg border border-line-strong bg-paper text-ink-muted hover:bg-counter disabled:opacity-50 sm:h-9 sm:w-9';

/**
 * The order as a kitchen chit: a flat slip with the number and its age at the top, who and where, the item lines, the payment and the
 * total, and ONE obvious next action. A small arrow opens the rest (address, every item, receipt, source). The forward button moves
 * the order to its next stage, so dragging is optional; clicking elsewhere on the slip opens the full order.
 */
export function OrderBoardCard({
  order,
  expanded = false,
  onToggleExpand,
  onOpen,
  actions = {},
  isOverlay = false,
}: {
  order: Order;
  expanded?: boolean;
  onToggleExpand?: () => void;
  /** Opens the full order. Gives keyboard and screen reader users the same way in that a click on the slip gives everyone else. */
  onOpen?: () => void;
  actions?: BoardCardActions;
  isOverlay?: boolean;
}) {
  const badge = paymentBadgeFor(order);
  const payTone = PAYMENT_TEXT[badge.tone];
  const hasReceipt = Boolean(order.hasPaymentReceipt);
  const next = nextBoardAction(order);
  const busy = Boolean(actions.busy);
  const canVerify = order.paymentStatus === 'verification_pending' && order.status !== 'cancelled' && order.status !== 'completed';
  const isTerminal = order.status === 'completed' || order.status === 'cancelled';
  const sourceLabel = shortSourceLabel(order.source);
  const items = order.items ?? [];
  const itemCount = items.reduce((sum, item) => sum + (Number(item.quantity) || 1), 0);
  const shown = items.slice(0, CHIT_LINES);
  const hiddenCount = items.length - shown.length;

  const waiting = order.status === 'new';
  const age = compactAge(order.createdAt);
  const isOverdue = !isTerminal && age.endsWith('d ago');

  const compactButtonLabel =
    next?.key === 'start_preparing'
      ? 'Preparing'
      : next?.key === 'mark_ready'
        ? 'Ready'
        : next?.key === 'complete'
          ? order.fulfillmentType === 'dine_in'
            ? 'Served'
            : order.fulfillmentType === 'pickup'
              ? 'Collected'
              : 'Delivered'
          : next?.label;

  return (
    <div
      data-testid={`order-card-${order.id}`}
      className={cn('flex flex-col gap-2 rounded-xl border border-line bg-paper p-3 transition-colors hover:border-line-strong', isOverlay && 'border-accent shadow-raised')}
    >
      <header className="flex flex-col">
        <div className="flex items-center justify-between gap-2 leading-tight">
          {onOpen && !isOverlay ? (
            <button
              type="button"
              onClick={(event) => { event.stopPropagation(); onOpen(); }}
              onPointerDown={stop}
              title="Open this order"
              className="-ml-1 inline-flex items-center rounded px-1 py-0.5 text-left font-mono text-xs font-medium tabular-nums text-ink-muted hover:text-ink hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent"
            >
              {order.orderNumber}
              {order.tableNumber && <span className="ml-1.5 rounded bg-ink px-1.5 py-0.5 font-sans text-xs font-semibold text-paper">T{order.tableNumber}</span>}
            </button>
          ) : (
            <span className="font-mono text-xs font-medium tabular-nums text-ink-muted">
              {order.orderNumber}
              {order.tableNumber && <span className="ml-1.5 rounded bg-ink px-1.5 py-0.5 font-sans text-xs font-semibold text-paper">T{order.tableNumber}</span>}
            </span>
          )}

          {!isTerminal && !isOverlay && actions.onCancel && (
            <button
              type="button"
              disabled={busy}
              onClick={(event) => { event.stopPropagation(); actions.onCancel?.(); }}
              onPointerDown={stop}
              aria-label="Cancel order"
              title="Cancel order"
              className="-my-1 -mr-1 inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-md text-ink-subtle transition-colors hover:bg-danger-soft hover:text-danger disabled:opacity-50 sm:h-6 sm:w-6"
            >
              <X className="h-3.5 w-3.5 stroke-[1.75]" aria-hidden="true" />
            </button>
          )}
        </div>

        <div className="flex items-baseline justify-between gap-2 leading-snug">
          <h4 className="min-w-0 truncate text-sm font-bold text-ink">{order.customerName}</h4>
          <span className="shrink-0 whitespace-nowrap font-mono text-sm font-medium tabular-nums text-ink">{formatPKR(order.total)}</span>
        </div>

        <div className="mt-1.5 flex items-center justify-between gap-2">
          <p className="min-w-0 truncate text-xs text-ink-muted">
            <span data-testid="order-card-source" title={orderSourceLabel(order.source)}>{sourceLabel}</span>
            <span> · {itemCount} {itemCount === 1 ? 'item' : 'items'}</span>
          </p>
          {age && (
            <span
              className={cn(
                'shrink-0 rounded-md px-1.5 py-0.5 font-mono text-xs font-medium tabular-nums',
                isOverdue ? 'bg-danger-soft text-danger' : waiting ? 'bg-warning-soft text-warning' : 'bg-counter text-ink-muted',
              )}
            >
              {age}
            </span>
          )}
        </div>
      </header>

      {!expanded && (
        <ul className="space-y-0.5 text-sm leading-snug text-ink" data-testid={`order-card-lines-${order.id}`}>
          {items.length === 0 && <li className="text-ink-muted">No items</li>}
          {shown.map((item, index) => (
            <li key={`${item.id ?? index}`} className="flex gap-1.5">
              <span className="font-medium tabular-nums text-ink-muted">{item.quantity}×</span>
              <span className="truncate">{item.name}</span>
            </li>
          ))}
          {hiddenCount > 0 && <li className="text-xs text-ink-muted">+{hiddenCount} more</li>}
        </ul>
      )}

      <div className="flex items-center">
        <span className={cn('inline-flex min-w-0 max-w-full items-start gap-1.5 text-xs font-medium', payTone.text)} title={badge.label}>
          <span className={cn('mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full', payTone.dot)} aria-hidden="true" />
          <span className="line-clamp-2 min-w-0 break-words">{badge.label}</span>
        </span>
      </div>

      {expanded && (
        <div className="mt-2 space-y-2 border-t border-dashed border-line pt-2 text-sm text-ink" data-testid={`order-card-details-${order.id}`}>
          <ul className="space-y-0.5">
            {items.map((item, index) => (
              <li key={`${item.id ?? index}`} className="flex gap-1.5">
                <span className="font-semibold tabular-nums text-ink-muted">{item.quantity}×</span>
                <span className="truncate">{item.name}</span>
              </li>
            ))}
          </ul>
          {order.deliveryAddress && <p className="leading-snug text-ink-muted">{order.deliveryAddress}</p>}
          <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
            <SourceMark order={order} />
            <span className="text-sm text-ink-muted">{paymentMethodLabel(order)}</span>
            {order.paymentMethod !== 'cod' && order.paymentMethod !== 'cash' && (
              <span className={cn('text-sm', hasReceipt ? 'font-medium text-success' : 'text-ink-muted')}>{isWebScreenshotOrder(order) ? (hasReceipt ? 'Screenshot received' : 'No screenshot yet') : hasReceipt ? 'Receipt received' : 'No receipt yet'}</span>
            )}
          </div>
        </div>
      )}

      {/* Buttons: they never open the order or start a drag. Soft sage primary button matches Screen 1; Cancel X sits top-right. */}
      {!isTerminal && !isOverlay && (
        <div className="flex items-center gap-2 pt-0.5" onClick={stop} onPointerDown={stop}>
          {canVerify ? (
            <>
              <button type="button" disabled={busy || !actions.onVerifyPayment} onClick={actions.onVerifyPayment}
                className="inline-flex h-11 min-w-0 flex-1 items-center justify-center rounded-lg border border-accent/25 bg-accent-soft whitespace-nowrap px-3 text-sm font-semibold text-accent-strong transition-colors hover:bg-accent hover:text-accent-on disabled:opacity-50 sm:h-9">
                Verify
              </button>
              <button type="button" disabled={busy || !actions.onRejectPayment} onClick={actions.onRejectPayment}
                className="inline-flex h-11 shrink-0 items-center justify-center rounded-lg border border-danger/40 bg-paper px-3 text-sm font-semibold text-danger transition-colors hover:bg-danger-soft disabled:opacity-50 sm:h-9">
                Reject
              </button>
            </>
          ) : next ? (
            <button type="button" disabled={busy || !actions.onAdvance} onClick={actions.onAdvance} aria-label={next.label} title={next.label}
              className="inline-flex h-10 min-w-0 flex-1 items-center justify-center gap-1.5 rounded-lg border border-accent/25 bg-accent-soft whitespace-nowrap px-3 text-sm font-semibold text-accent-strong transition-colors hover:bg-accent hover:text-accent-on disabled:opacity-50 sm:h-9">
              {compactButtonLabel}
              <ArrowRight className="h-4 w-4 shrink-0 stroke-[1.75]" aria-hidden="true" />
            </button>
          ) : (
            <span className="flex-1" />
          )}

          {next && next.key === 'start_preparing' && actions.onSkipToReady && !canVerify && (
            <button type="button" disabled={busy} onClick={actions.onSkipToReady} aria-label="Skip to ready" title="Skip to ready: start preparing and mark ready together" className={iconButton}>
              <FastForward className="h-4 w-4 stroke-[1.75]" aria-hidden="true" />
            </button>
          )}
        </div>
      )}
    </div>
  );
}
