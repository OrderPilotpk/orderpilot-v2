import { useEffect, useState, type ReactNode } from 'react';
import { useOrders } from '../../hooks/useOrders';
import { useUIStore } from '../../store/ui.store';
import { useDateFilterStore } from '../../store/dateFilter.store';
import { Table, TableHeader, TableBody, TableRow, TableHead, TableCell } from '../../components/ui/table';
import { formatPKR, timeAgo } from '../../lib/utils';
import type { Order } from '../../types';
import { matchesOrderFilters, matchesOrderSearch, orderSourceLabel, orderTypeContext, paymentMethodLabel, type FulfillmentFilter, type OrderSourceFilter } from './orderPresentation';
import { paymentBadgeFor } from './OrderBoardCard';
import { StatusLabel } from './orderStatusUi';
import { listAdvanceLabel, useOrderAdvance } from './OrderAdvance';
import { Button } from '../../components/ui/button';
import { useWorkspaceStore } from '../../store/workspace.store';

interface OrdersTableProps {
  searchQuery?: string;
  statusFilter?: string;
  sourceFilter?: OrderSourceFilter;
  fulfillmentFilter?: FulfillmentFilter;
  ordersOverride?: Order[];
}

/** True from the md breakpoint up. Where matchMedia does not exist (tests, old browsers) the wide layout is used. */
function useIsDesktop(): boolean {
  const query = '(min-width: 768px)';
  const [matches, setMatches] = useState(() => (typeof window !== 'undefined' && typeof window.matchMedia === 'function' ? window.matchMedia(query).matches : true));

  useEffect(() => {
    if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') return;
    const list = window.matchMedia(query);
    const update = () => setMatches(list.matches);
    update();
    list.addEventListener?.('change', update);

    return () => list.removeEventListener?.('change', update);
  }, []);

  return matches;
}

function Message({ children, tone = 'muted' }: { children: ReactNode; tone?: 'muted' | 'danger' }) {
  return <p role={tone === 'danger' ? 'alert' : 'status'} className={`p-8 text-center text-sm ${tone === 'danger' ? 'text-danger' : 'text-ink-muted'}`}>{children}</p>;
}

/** On a phone a seven-column table cannot be read, so each order is its own chit in a list: number and age, who, what, payment and total. */
function OrderChitList({ orders, onOpen, onAdvance, busyOrderId }: { orders: Order[]; onOpen: (id: string) => void; onAdvance: (order: Order) => void; busyOrderId: string | null }) {
  return (
    <ul className="space-y-3" data-testid="orders-chit-list">
      {orders.map((order) => {
        const payment = paymentBadgeFor(order);
        const items = order.items ?? [];
        const step = listAdvanceLabel(order);

        return (
          <li key={order.id}>
            <button type="button" onClick={() => onOpen(order.id)} className="chit block w-full px-3 pb-3 text-left hover:border-line-strong" aria-label={`Open order ${order.orderNumber}, ${order.customerName}`}>
              <span className="flex items-baseline justify-between gap-2">
                <span className="text-base font-bold tabular-nums text-ink">{order.orderNumber}</span>
                <span className="text-xs text-ink-muted">{timeAgo(order.createdAt)}</span>
              </span>
              <span className="mt-1 block truncate text-sm font-semibold text-ink">{order.customerName}</span>
              <span className="block truncate text-xs text-ink-muted">{orderSourceLabel(order.source)} · {orderTypeContext(order)}</span>
              <span className="mt-2 block truncate border-t border-dashed border-line pt-2 text-sm text-ink">
                {items.length === 0 ? 'No items' : items.map((i) => `${i.quantity}× ${i.name}`).join(', ')}
              </span>
              <span className="mt-2 flex items-center justify-between gap-2 border-t border-dashed border-line pt-2">
                <StatusLabel status={order.status} fulfillmentType={order.fulfillmentType} />
                <span className="text-base font-bold tabular-nums text-ink">{formatPKR(order.total)}</span>
              </span>
              <span className="mt-1 block text-sm text-ink-muted">{payment.label}</span>
            </button>
            {step && (
              <Button
                type="button"
                variant={step.kind === 'advance' ? 'default' : 'outline'}
                className="mt-2 w-full"
                disabled={busyOrderId === order.id}
                onClick={() => (step.kind === 'advance' ? onAdvance(order) : onOpen(order.id))}
                aria-label={`${step.label}, order ${order.orderNumber}`}
                data-testid={`order-advance-${order.id}`}
              >
                {step.label}
              </Button>
            )}
          </li>
        );
      })}
    </ul>
  );
}

export function OrdersTable({ searchQuery = '', statusFilter = 'all', sourceFilter = 'all', fulfillmentFilter = 'all', ordersOverride }: OrdersTableProps) {
  const ordersData = useOrders({ enabled: ordersOverride === undefined });
  const orders = ordersOverride ?? ordersData.orders;
  const { isLoading, error } = ordersData;
  const { openOrderDetail } = useUIStore();
  const { isDateInFilter } = useDateFilterStore();
  const isDesktop = useIsDesktop();
  const role = useWorkspaceStore((state) => state.currentUser?.role) || 'owner';
  const { advance, busyOrderId, dialogs } = useOrderAdvance(ordersData, role);

  const filteredOrders = orders.filter((o) => {
    if (!isDateInFilter(o.createdAt)) return false;
    if (statusFilter !== 'all' && o.status !== statusFilter) return false;

    return matchesOrderFilters(o, sourceFilter, fulfillmentFilter) && matchesOrderSearch(o, searchQuery);
  });

  const state = isLoading
    ? <Message>Loading orders…</Message>
    : error
      ? <Message tone="danger">Orders could not be loaded. Check your connection; the list refreshes on its own.</Message>
      : orders.length === 0
        ? <Message>No orders yet. Orders from WhatsApp, the web menu, table QR codes and New order appear here.</Message>
        : filteredOrders.length === 0
          ? <Message>No orders match your search and filters.</Message>
          : null;

  if (state) return <div className="rounded-xl border border-line bg-paper">{state}</div>;
  if (!isDesktop) return <><OrderChitList orders={filteredOrders} onOpen={openOrderDetail} onAdvance={advance} busyOrderId={busyOrderId} />{dialogs}</>;

  return (
    <div className="overflow-x-auto rounded-xl border border-line bg-paper">
      {dialogs}
      <Table>
        <TableHeader>
          <TableRow>
            <TableHead className="w-[140px]">Order</TableHead>
            <TableHead>Customer</TableHead>
            <TableHead className="min-w-[160px]">Source and type</TableHead>
            <TableHead>Items</TableHead>
            <TableHead className="text-right">Total</TableHead>
            <TableHead>Payment</TableHead>
            <TableHead>Stage</TableHead>
            <TableHead className="w-[180px] whitespace-nowrap text-right">Next step</TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          {filteredOrders.map((order) => (
            <TableRow key={order.id} onClick={() => openOrderDetail(order.id)} className="cursor-pointer hover:bg-counter">
              <TableCell>
                <button
                  type="button"
                  onClick={(e) => { e.stopPropagation(); openOrderDetail(order.id); }}
                  className="min-h-9 font-bold tabular-nums text-accent-strong underline-offset-4 hover:underline"
                  aria-label={`Open order ${order.orderNumber}`}
                >
                  {order.orderNumber}
                </button>
                <span className="block text-xs text-ink-muted">{timeAgo(order.createdAt)}</span>
              </TableCell>

              <TableCell>
                <p className="text-sm font-semibold text-ink">{order.customerName}</p>
                <p className="text-xs text-ink-muted">{order.customerPhone}{order.area ? ` · ${order.area}` : ''}</p>
              </TableCell>

              <TableCell className="min-w-[160px] text-sm">
                <p className="font-medium text-ink">{orderSourceLabel(order.source)}</p>
                <p className="whitespace-nowrap text-ink-muted">{orderTypeContext(order)}</p>
              </TableCell>

              <TableCell className="max-w-[12rem] truncate text-sm text-ink-muted">{(order.items ?? []).map((i) => `${i.quantity}× ${i.name}`).join(', ')}</TableCell>

              <TableCell className="text-right text-sm font-bold tabular-nums text-ink">{formatPKR(order.total)}</TableCell>

              <TableCell>
                <span className="block text-sm text-ink">{paymentMethodLabel(order)}</span>
                <span className="block text-xs text-ink-muted">{paymentBadgeFor(order).label}{order.paymentReceiptPath ? ' · receipt attached' : ''}</span>
              </TableCell>

              <TableCell><StatusLabel status={order.status} fulfillmentType={order.fulfillmentType} /></TableCell>

              <TableCell className="whitespace-nowrap text-right">
                {(() => {
                  const step = listAdvanceLabel(order);
                  if (!step) return <span className="text-sm text-ink-muted">Done</span>;

                  return (
                    <Button
                      type="button"
                      size="sm"
                      variant={step.kind === 'advance' ? 'default' : 'outline'}
                      disabled={busyOrderId === order.id}
                      onClick={(e) => { e.stopPropagation(); if (step.kind === 'advance') advance(order); else openOrderDetail(order.id); }}
                      aria-label={`${step.label}, order ${order.orderNumber}`}
                      data-testid={`order-advance-${order.id}`}
                    >
                      {step.label}
                    </Button>
                  );
                })()}
              </TableCell>
            </TableRow>
          ))}
        </TableBody>
      </Table>
    </div>
  );
}
