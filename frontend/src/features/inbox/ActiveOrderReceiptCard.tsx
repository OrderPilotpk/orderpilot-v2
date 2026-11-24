import React from 'react';
import { ActiveOrderReceipt } from '../../types';
import { formatPKR } from '../../lib/utils';
import { MapPin } from 'lucide-react';
import { Button } from '../../components/ui/button';
import { StatusLabel } from '../orders/orderStatusUi';

interface ActiveOrderReceiptCardProps {
  order: ActiveOrderReceipt | null;
  isLoading?: boolean;
  onViewOrder: (orderId: string) => void;
}

/** How the customer pays, in the words the restaurant uses (same wording as the order board). */
function paymentWords(order: ActiveOrderReceipt): string {
  const method = String(order.paymentMethod || '').toLowerCase();
  if (method === 'cod' || method === 'cash') {
    if (order.fulfillmentType === 'dine_in') return 'Pay at table';
    if (order.fulfillmentType === 'pickup') return 'Pay at pickup';
    return 'Cash on delivery';
  }
  const words = method.replace(/_/g, ' ');
  return words ? words.charAt(0).toUpperCase() + words.slice(1) : 'Payment';
}

function fulfilmentWords(type: string): string {
  if (type === 'dine_in') return 'Dine-in';
  if (type === 'pickup') return 'Pickup';
  if (type === 'delivery') return 'Delivery';
  return type ? type.charAt(0).toUpperCase() + type.slice(1).replace(/_/g, ' ') : '';
}

/**
 * The customer's order in progress, shown beside the chat as a kitchen chit (the same slip as the order board): number and stage,
 * item lines, totals in tabular figures, how it is paid and delivered, and one action to open the full order.
 */
export const ActiveOrderReceiptCard: React.FC<ActiveOrderReceiptCardProps> = ({
  order,
  isLoading,
  onViewOrder,
}) => {
  if (isLoading) {
    return (
      <div className="chit space-y-2.5 p-4" aria-busy="true" aria-label="Loading the order in progress">
        <div className="h-4 w-2/3 rounded bg-counter" />
        <div className="h-16 rounded bg-counter" />
        <div className="h-6 rounded bg-counter" />
      </div>
    );
  }

  if (!order) {
    return (
      <p className="rounded-xl border border-dashed border-line-strong px-4 py-3 text-sm text-ink-muted">
        No order in progress for this customer.
      </p>
    );
  }

  const paid = String(order.paymentStatus).toLowerCase() === 'paid';

  return (
    <article className="chit px-4 pb-4 text-sm" aria-label={`Order ${order.orderNumber}`} data-testid="inbox-active-order">
      <header className="flex items-start justify-between gap-2">
        <div className="min-w-0">
          <p className="font-semibold tabular-nums text-ink">{order.orderNumber}</p>
          {order.activeOrdersCount > 1 && (
            <p className="text-xs text-ink-muted">
              {order.activeOrdersCount - 1} more order{order.activeOrdersCount - 1 === 1 ? '' : 's'} in progress
            </p>
          )}
        </div>
        <StatusLabel status={order.status} fulfillmentType={order.fulfillmentType} />
      </header>

      <ul className="mt-3 divide-y divide-line border-y border-line">
        {order.items.map((item, idx) => (
          <li key={item.id || idx} className="flex items-start justify-between gap-3 py-2">
            <div className="min-w-0">
              <p className="text-ink">
                <span className="mr-2 tabular-nums text-ink-muted">{item.quantity}×</span>
                {item.name}
              </p>
              {item.variantName && <p className="text-xs text-ink-muted">{item.variantName}</p>}
              {item.addOns && item.addOns.length > 0 && (
                <p className="text-xs text-ink-muted">
                  With {item.addOns.map((a) => (typeof a === 'string' ? a : a.name)).join(', ')}
                </p>
              )}
              {item.specialInstructions && <p className="text-xs text-warning">Note: {item.specialInstructions}</p>}
            </div>
            <span className="shrink-0 tabular-nums text-ink">{formatPKR(item.lineTotal)}</span>
          </li>
        ))}
      </ul>

      <dl className="mt-3 space-y-1 text-ink-muted">
        <div className="flex justify-between">
          <dt>Subtotal</dt>
          <dd className="tabular-nums text-ink">{formatPKR(order.subtotal)}</dd>
        </div>
        {order.deliveryFee > 0 && (
          <div className="flex justify-between">
            <dt>Delivery fee</dt>
            <dd className="tabular-nums text-ink">{formatPKR(order.deliveryFee)}</dd>
          </div>
        )}
        {order.discount > 0 && (
          <div className="flex justify-between">
            <dt>Discount</dt>
            <dd className="tabular-nums text-success">-{formatPKR(order.discount)}</dd>
          </div>
        )}
        <div className="flex justify-between border-t border-line pt-2 font-semibold text-ink">
          <dt>Total</dt>
          <dd className="tabular-nums">{formatPKR(order.total)}</dd>
        </div>
      </dl>

      <p className="mt-3 text-ink-muted">
        {fulfilmentWords(order.fulfillmentType)} · {paymentWords(order)} ·{' '}
        <span className={paid ? 'text-success' : 'text-warning'}>{paid ? 'Paid' : 'Not paid yet'}</span>
      </p>

      {order.deliveryAddress && (
        <p className="mt-1 flex items-start gap-1.5 text-ink-muted">
          <MapPin className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
          <span className="line-clamp-2">{order.deliveryAddress}</span>
        </p>
      )}

      <Button
        size="sm"
        variant="outline"
        onClick={() => onViewOrder(order.id || order.orderNumber)}
        className="mt-3 w-full"
      >
        Open order
      </Button>
    </article>
  );
};
