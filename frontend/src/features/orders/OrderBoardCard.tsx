import type { MouseEvent, PointerEvent } from 'react';
import { ArrowRight, CheckCircle2, ChevronDown, ChevronUp, Clock, FastForward, Globe, MapPin, QrCode, X } from 'lucide-react';
import type { Order } from '../../types';
import { cn, formatPKR, timeAgo } from '../../lib/utils';
import { fulfillmentLabel, orderSourceLabel, paymentMethodLabel } from './orderPresentation';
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

const BADGE_TONES: Record<PaymentBadge['tone'], string> = {
  green: 'text-emerald-700 bg-emerald-50 border-emerald-200/80',
  amber: 'text-amber-700 bg-amber-50 border-amber-200/80',
  sky: 'text-sky-700 bg-sky-50 border-sky-200/80',
  rose: 'text-rose-700 bg-rose-50 border-rose-200/80',
  slate: 'text-slate-600 bg-slate-50 border-slate-200/80',
};

/** One short badge for the payment of an order, whatever its state. */
export function paymentBadgeFor(order: Order): PaymentBadge {
  const isCash = order.paymentMethod === 'cod' || order.paymentMethod === 'cash';
  const method = paymentMethodLabel(order);

  switch (order.paymentStatus) {
    case 'awaiting_receipt':
      return { label: 'Awaiting receipt', tone: 'sky' };
    case 'verification_pending':
      return { label: 'Verify payment', tone: 'amber' };
    case 'rejected':
      return { label: 'Payment rejected', tone: 'rose' };
    case 'failed':
      return { label: 'Payment failed', tone: 'rose' };
    case 'paid':
      return { label: isCash ? 'Paid' : `Paid · ${method}`, tone: 'green' };
    default:
      return isCash
        ? { label: order.fulfillmentType === 'dine_in' ? 'Pay at table' : order.fulfillmentType === 'pickup' ? 'Pay at pickup' : 'Cash on delivery', tone: 'amber' }
        : { label: method ? `${method} · ${String(order.paymentStatus || 'pending').replace(/_/g, ' ')}` : 'Payment pending', tone: 'slate' };
  }
}

function itemsSummary(order: Order): string {
  const items = order.items ?? [];
  if (items.length === 0) return 'No items';
  const count = items.reduce((sum, item) => sum + (Number(item.quantity) || 0), 0);
  const first = items[0];
  const more = items.length > 1 ? ` +${items.length - 1} more` : '';

  return `${count} ${count === 1 ? 'item' : 'items'} · ${first.name}${more}`;
}

function SourceMark({ order }: { order: Order }) {
  if (order.source === 'qr_menu') {
    return <span title={orderSourceLabel(order.source)} className="inline-flex items-center gap-1 text-[11px] font-semibold text-purple-700"><QrCode className="h-3.5 w-3.5" />QR</span>;
  }
  if (order.source === 'web') {
    return <span title={orderSourceLabel(order.source)} className="inline-flex items-center gap-1 text-[11px] font-semibold text-sky-700"><Globe className="h-3.5 w-3.5" />Web</span>;
  }

  return (
    <span title={orderSourceLabel(order.source)} className="inline-flex items-center gap-1 text-[11px] font-semibold text-emerald-700">
      <svg className="h-3.5 w-3.5" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
        <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 01-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 012.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0012.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 005.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.82 11.82 0 00-3.48-8.413z" />
      </svg>
      WhatsApp
    </span>
  );
}

const stop = (event: MouseEvent | PointerEvent) => event.stopPropagation();

/**
 * A compact order card: the number, who, a one-line summary, the payment and the total. A small arrow opens the
 * rest (address, every item, receipt, source). The forward arrow moves the order to its next stage, so dragging is
 * optional; clicking elsewhere on the card opens the full order.
 */
export function OrderBoardCard({
  order,
  expanded = false,
  onToggleExpand,
  actions = {},
  isOverlay = false,
}: {
  order: Order;
  expanded?: boolean;
  onToggleExpand?: () => void;
  actions?: BoardCardActions;
  isOverlay?: boolean;
}) {
  const badge = paymentBadgeFor(order);
  const hasReceipt = Boolean(order.paymentReceiptPath);
  const next = nextBoardAction(order);
  const busy = Boolean(actions.busy);
  const canVerify = order.paymentStatus === 'verification_pending' && order.status !== 'cancelled' && order.status !== 'completed';
  const isTerminal = order.status === 'completed' || order.status === 'cancelled';
  const place = order.tableNumber ? `Dine-In · Table ${order.tableNumber}` : `${fulfillmentLabel(order.fulfillmentType)}${order.area ? ` · ${order.area}` : ''}`;

  return (
    <div
      data-testid={`order-card-${order.id}`}
      className={cn(
        'rounded-xl border border-slate-200/80 bg-white p-3 shadow-xs transition-all duration-150 hover:border-slate-300',
        isOverlay && 'border-[#16A34A] shadow-lg'
      )}
    >
      <div className="flex items-center justify-between gap-2">
        <div className="flex min-w-0 items-center gap-1.5">
          <span className="text-xs font-bold tracking-tight text-emerald-600">{order.orderNumber}</span>
          {order.tableNumber && (
            <span className="rounded-md bg-[#16A34A] px-1.5 py-0.5 text-[10px] font-bold text-white">T{order.tableNumber}</span>
          )}
        </div>
        <span className="flex shrink-0 items-center gap-1 text-[11px] text-slate-400">
          <Clock className="h-3 w-3" />
          {timeAgo(order.createdAt)}
        </span>
      </div>

      <h4 className="mt-1 truncate text-[13px] font-bold leading-snug text-slate-900">{order.customerName}</h4>
      <p className="mt-0.5 flex items-center gap-1 truncate text-[11px] text-slate-400">
        <MapPin className="h-3 w-3 shrink-0" />
        <span className="truncate">{place}</span>
      </p>
      <p className="mt-1.5 truncate text-xs text-slate-600" title={(order.items ?? []).map((i) => `${i.quantity}× ${i.name}`).join(', ')}>
        {itemsSummary(order)}
      </p>

      <div className="mt-2 flex items-center justify-between gap-2">
        <span className={cn('inline-flex min-w-0 items-center rounded-full border px-2 py-0.5 text-[11px] font-semibold', BADGE_TONES[badge.tone])}>
          <span className="truncate">{badge.label}</span>
        </span>
        <span className="shrink-0 text-[13px] font-bold text-slate-900">{formatPKR(order.total)}</span>
      </div>

      {expanded && (
        <div className="mt-2.5 space-y-2 border-t border-slate-100 pt-2.5 text-xs text-slate-600" data-testid={`order-card-details-${order.id}`}>
          <ul className="space-y-0.5">
            {(order.items ?? []).map((item, index) => (
              <li key={`${item.id ?? index}`} className="flex justify-between gap-2">
                <span className="truncate">{item.quantity}× {item.name}</span>
              </li>
            ))}
          </ul>
          {order.deliveryAddress && <p className="leading-snug text-slate-500">{order.deliveryAddress}</p>}
          <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
            <SourceMark order={order} />
            <span className="text-[11px] font-medium text-slate-500">{paymentMethodLabel(order)}</span>
            {order.paymentMethod !== 'cod' && order.paymentMethod !== 'cash' && (
              hasReceipt
                ? <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-emerald-700"><CheckCircle2 className="h-3 w-3" />Receipt received</span>
                : <span className="text-[11px] text-slate-400">No receipt yet</span>
            )}
          </div>
        </div>
      )}

      {/* Buttons: they never open the order or start a drag */}
      {!isTerminal && !isOverlay && (
        <div className="mt-2.5 flex items-center gap-1.5" onClick={stop} onPointerDown={stop}>
          {canVerify ? (
            <>
              <button type="button" disabled={busy || !actions.onVerifyPayment} onClick={actions.onVerifyPayment}
                className="inline-flex h-11 flex-1 items-center justify-center gap-1 rounded-lg bg-accent px-2.5 text-sm font-semibold text-accent-on hover:bg-accent-strong disabled:opacity-50 sm:h-9">
                <CheckCircle2 className="h-3.5 w-3.5" />Verify
              </button>
              <button type="button" disabled={busy || !actions.onRejectPayment} onClick={actions.onRejectPayment}
                className="inline-flex h-11 items-center justify-center rounded-lg border border-danger/40 bg-paper px-2.5 text-sm font-semibold text-danger hover:bg-danger-soft disabled:opacity-50 sm:h-9">
                Reject
              </button>
            </>
          ) : next ? (
            <>
              <button type="button" disabled={busy || !actions.onAdvance} onClick={actions.onAdvance} aria-label={next.label}
                className="inline-flex h-11 flex-1 items-center justify-center gap-1.5 rounded-lg bg-accent px-2.5 text-sm font-semibold text-accent-on hover:bg-accent-strong disabled:opacity-50 sm:h-9">
                {next.label}<ArrowRight className="h-3.5 w-3.5" />
              </button>
              {next.key === 'start_preparing' && actions.onSkipToReady && (
                <button type="button" disabled={busy} onClick={actions.onSkipToReady} aria-label="Skip to ready" title="Skip to Ready (start preparing and mark ready together)"
                  className="inline-flex h-11 w-11 items-center justify-center rounded-lg border border-line-strong bg-paper text-ink-muted hover:bg-counter disabled:opacity-50 sm:h-9 sm:w-9">
                  <FastForward className="h-3.5 w-3.5" />
                </button>
              )}
            </>
          ) : (
            <span className="flex-1" />
          )}

          {onToggleExpand && (
            <button type="button" onClick={onToggleExpand} aria-label={expanded ? 'Hide order details' : 'Show order details'} aria-expanded={expanded}
              className="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-slate-200 bg-white text-slate-500 hover:bg-slate-50">
              {expanded ? <ChevronUp className="h-3.5 w-3.5" /> : <ChevronDown className="h-3.5 w-3.5" />}
            </button>
          )}
          {actions.onCancel && (
            <button type="button" disabled={busy} onClick={actions.onCancel} aria-label="Cancel order" title="Cancel order"
              className="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-slate-200 bg-white text-slate-400 hover:border-rose-200 hover:bg-rose-50 hover:text-rose-600 disabled:opacity-50">
              <X className="h-3.5 w-3.5" />
            </button>
          )}
        </div>
      )}
      {isTerminal && !isOverlay && onToggleExpand && (
        <div className="mt-2 flex justify-end" onClick={stop} onPointerDown={stop}>
          <button type="button" onClick={onToggleExpand} aria-label={expanded ? 'Hide order details' : 'Show order details'} aria-expanded={expanded}
            className="inline-flex h-7 w-7 items-center justify-center rounded-lg border border-slate-200 bg-white text-slate-500 hover:bg-slate-50">
            {expanded ? <ChevronUp className="h-3.5 w-3.5" /> : <ChevronDown className="h-3.5 w-3.5" />}
          </button>
        </div>
      )}
    </div>
  );
}
