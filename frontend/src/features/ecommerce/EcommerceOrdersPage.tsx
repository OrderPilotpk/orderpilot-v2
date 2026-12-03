import { useState } from 'react';
import { useEcommerce } from '../../hooks/useEcommerce';
import { useUIStore } from '../../store/ui.store';
import { SearchInput } from '../../components/shared/SearchInput';
import {
  Table,
  TableHeader,
  TableBody,
  TableRow,
  TableHead,
  TableCell,
} from '../../components/ui/table';
import { Button } from '../../components/ui/button';
import { formatPKR, timeAgo } from '../../lib/utils';
import {
  Eye,
  Truck,
} from 'lucide-react';
import { cn } from '../../lib/utils';
import { EcommerceOrderStatus } from '../../types';
import { useInAppShell } from '../../components/layout/appShellContext';

export function EcommerceOrdersPage() {
  const inAppShell = useInAppShell();
  const { orders } = useEcommerce();
  const { openOrderDetail } = useUIStore();

  const [searchQuery, setSearchQuery] = useState('');
  const [statusFilter, setStatusFilter] = useState<string>('all');
  const [paymentFilter, setPaymentFilter] = useState<string>('all');

  // Status mapping
  const statusColors: Record<EcommerceOrderStatus, { label: string; bg: string; text: string }> = {
    new: { label: 'New', bg: 'bg-blue-50 border-blue-200', text: 'text-blue-700' },
    confirmed: { label: 'Confirmed', bg: 'bg-accent-soft border-accent/30', text: 'text-accent' },
    processing: { label: 'Processing', bg: 'bg-warning-soft border-warning/30', text: 'text-warning' },
    shipped: { label: 'Shipped', bg: 'bg-indigo-50 border-indigo-200', text: 'text-indigo-700' },
    delivered: { label: 'Delivered', bg: 'bg-counter border-line', text: 'text-ink' },
    cancelled: { label: 'Cancelled', bg: 'bg-danger-soft border-danger/30', text: 'text-danger' },
  };

  const filteredOrders = orders.filter((order) => {
    // Status filter
    if (statusFilter !== 'all' && order.status !== statusFilter) return false;

    // Payment filter
    if (paymentFilter === 'paid' && order.paymentStatus !== 'paid') return false;
    if (paymentFilter === 'pending' && order.paymentStatus !== 'pending') return false;
    if (paymentFilter === 'cod' && order.paymentMethod !== 'cod') return false;

    // Search
    if (!searchQuery) return true;
    const q = searchQuery.toLowerCase();
    return (
      order.orderNumber.toLowerCase().includes(q) ||
      order.customerName.toLowerCase().includes(q) ||
      order.customerPhone.includes(q) ||
      order.area.toLowerCase().includes(q)
    );
  });

  return (
    <div className={inAppShell ? 'space-y-4' : 'space-y-6 sm:space-y-8'}>
      {/* Header */}
      {!inAppShell && (
        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
          <div>
            <div className="flex items-center gap-2.5">
              <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-ink">
                Ecommerce Orders
              </h1>
              <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-accent-soft text-accent border border-accent/30">
                {orders.length} Total Orders
              </span>
            </div>
            <p className="text-sm text-ink-muted mt-1">
              Incoming WhatsApp orders, inventory reservation, and fulfillment dispatch.
            </p>
          </div>
        </div>
      )}

      {/* Filter Tabs & Search Bar */}
      <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-3">
        {/* Status Filters */}
        <div className="flex items-center gap-1.5 overflow-x-auto pb-1 max-w-full">
          {[
            { key: 'all', label: 'All Orders' },
            { key: 'new', label: 'New' },
            { key: 'confirmed', label: 'Confirmed' },
            { key: 'processing', label: 'Processing' },
            { key: 'shipped', label: 'Shipped' },
            { key: 'delivered', label: 'Delivered' },
            { key: 'cancelled', label: 'Cancelled' },
          ].map((item) => (
            <button
              key={item.key}
              onClick={() => setStatusFilter(item.key)}
              className={cn(
                'px-3.5 py-1.5 rounded-lg text-xs font-semibold uppercase tracking-wider whitespace-nowrap transition-all border',
                statusFilter === item.key
                  ? 'bg-slate-900 text-white border-slate-900 shadow-subtle'
                  : 'bg-paper text-ink-muted border-line hover:bg-counter hover:text-ink'
              )}
            >
              {item.label}
              {item.key === 'new' && (
                <span className="ml-1.5 px-1.5 py-0.5 bg-blue-500 text-white rounded-full text-[10px] font-bold">
                  {orders.filter((o) => o.status === 'new').length}
                </span>
              )}
            </button>
          ))}
        </div>

        <div className="flex items-center gap-2.5 shrink-0">
          {/* Payment dropdown */}
          <select
            value={paymentFilter}
            onChange={(e) => setPaymentFilter(e.target.value)}
            className="h-11 px-3 rounded-xl border border-line text-xs bg-paper text-ink outline-none focus:border-accent focus:ring-1 focus:ring-accent"
          >
            <option value="all">All Payments</option>
            <option value="cod">COD (Cash on Delivery)</option>
            <option value="paid">Paid</option>
            <option value="pending">Pending Payment</option>
          </select>

          {/* Search box */}
          <div className="w-full sm:w-64">
            <SearchInput
              value={searchQuery}
              onChange={(e) => setSearchQuery(e.target.value)}
              placeholder="Search order #, customer..."
            />
          </div>
        </div>
      </div>

      {/* Orders Mobile Cards */}
      <div className="md:hidden space-y-3">
        {filteredOrders.length === 0 ? (
          <div className="rounded-xl border border-line bg-paper p-8 text-center text-sm text-ink-subtle">
            No orders match the selected filters or search query.
          </div>
        ) : (
          filteredOrders.map((order) => {
            const badge = statusColors[order.status] || statusColors.new;
            return (
              <div
                key={order.id}
                onClick={() => openOrderDetail(order.id)}
                className="rounded-xl border border-line bg-paper p-3.5 space-y-2.5 cursor-pointer hover:border-line-strong"
              >
                <div className="flex items-start justify-between gap-2">
                  <div className="min-w-0">
                    <span className="font-bold text-sm text-accent">{order.orderNumber}</span>
                    <span className="ml-2 text-xs text-ink-subtle">{timeAgo(order.createdAt)}</span>
                    <p className="font-semibold text-sm text-ink truncate mt-0.5">{order.customerName}</p>
                    <p className="text-xs text-ink-muted truncate">{order.customerPhone}{order.area ? ` · ${order.area}` : ''}</p>
                  </div>
                  <div className="text-right shrink-0">
                    <span className="font-bold text-sm text-ink tabular-nums block">{formatPKR(order.total)}</span>
                    <span className={`mt-1 text-[11px] font-semibold px-2 py-0.5 rounded-full border inline-block ${badge.bg} ${badge.text}`}>
                      {badge.label}
                    </span>
                  </div>
                </div>
                <div className="flex items-center justify-between gap-2 pt-2 border-t border-line" onClick={(e) => e.stopPropagation()}>
                  <span className="text-xs text-ink-muted capitalize">
                    {order.paymentMethod.toUpperCase()} · {order.paymentStatus === 'paid' ? 'Paid' : 'Pending'} · {order.fulfillmentType}
                  </span>
                  <Button
                    size="sm"
                    variant="outline"
                    onClick={() => openOrderDetail(order.id)}
                    className="rounded-lg border-line text-ink hover:bg-counter text-xs gap-1"
                  >
                    <Eye className="w-4 h-4 stroke-[1.75]" />
                    <span>View</span>
                  </Button>
                </div>
              </div>
            );
          })
        )}
      </div>

      {/* Orders Table */}
      <div className="hidden md:block border border-line rounded-2xl bg-paper shadow-[0_1px_3px_rgba(0,0,0,0.02)] overflow-hidden">
        <Table>
          <TableHeader>
            <TableRow className="border-b border-line bg-counter">
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Order</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Customer</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Items</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Amount</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Payment</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Fulfillment</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Status</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Date</TableHead>
              <TableHead className="w-[120px] text-right text-[11px] font-bold uppercase tracking-wider text-ink-subtle">Actions</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {filteredOrders.length === 0 ? (
              <TableRow>
                <TableCell colSpan={9} className="h-36 text-center text-ink-subtle text-sm">
                  No orders match the selected filters or search query.
                </TableCell>
              </TableRow>
            ) : (
              filteredOrders.map((order) => {
                const badge = statusColors[order.status] || statusColors.new;
                return (
                  <TableRow
                    key={order.id}
                    className="hover:bg-counter cursor-pointer border-b border-line"
                    onClick={() => openOrderDetail(order.id)}
                  >
                    {/* Order ID */}
                    <TableCell className="font-bold text-xs text-accent">
                      <div>
                        <span>{order.orderNumber}</span>
                        <span className="block text-[10px] text-ink-subtle font-normal">
                          via {order.source}
                        </span>
                      </div>
                    </TableCell>

                    {/* Customer */}
                    <TableCell>
                      <div>
                        <p className="font-semibold text-xs text-ink">
                          {order.customerName}
                        </p>
                        <p className="text-[11px] text-ink-subtle">{order.customerPhone}</p>
                        <p className="text-[10px] text-ink-subtle">{order.area}</p>
                      </div>
                    </TableCell>

                    {/* Items */}
                    <TableCell className="text-xs">
                      <div className="space-y-0.5 max-w-[200px]">
                        {order.items.map((i) => (
                          <div key={i.id} className="truncate">
                            <span className="font-semibold text-ink">{i.quantity}×</span>{' '}
                            <span className="text-ink-muted">{i.name}</span>
                            {i.variant && (
                              <span className="text-[10px] text-ink-subtle block ml-4 truncate">
                                {i.variant}
                              </span>
                            )}
                          </div>
                        ))}
                      </div>
                    </TableCell>

                    {/* Amount */}
                    <TableCell className="font-bold text-xs text-ink">
                      {formatPKR(order.total)}
                      <span className="block text-[10px] text-ink-subtle font-normal">
                        Fee: {order.deliveryFee ? formatPKR(order.deliveryFee) : 'Free'}
                      </span>
                    </TableCell>

                    {/* Payment */}
                    <TableCell>
                      <div>
                        <span className="text-xs font-semibold uppercase text-ink block">
                          {order.paymentMethod}
                        </span>
                        <span
                          className={`text-[10px] font-semibold px-2 py-0.5 rounded-full inline-block mt-0.5 ${
                            order.paymentStatus === 'paid'
                              ? 'bg-accent-soft text-accent border border-accent/30'
                              : 'bg-warning-soft text-warning border border-warning/30'
                          }`}
                        >
                          {order.paymentStatus === 'paid' ? 'Paid' : 'Pending'}
                        </span>
                      </div>
                    </TableCell>

                    {/* Fulfillment */}
                    <TableCell>
                      <div className="flex items-center gap-1 text-xs text-ink-muted capitalize">
                        <Truck className="w-3.5 h-3.5 text-accent" />
                        <span>{order.fulfillmentType}</span>
                      </div>
                    </TableCell>

                    {/* Status */}
                    <TableCell>
                      <span
                        className={`text-xs font-semibold px-2.5 py-1 rounded-full border inline-block ${badge.bg} ${badge.text}`}
                      >
                        {badge.label}
                      </span>
                    </TableCell>

                    {/* Date */}
                    <TableCell className="text-xs text-ink-subtle whitespace-nowrap">
                      {timeAgo(order.createdAt)}
                    </TableCell>

                    {/* Actions */}
                    <TableCell className="text-right" onClick={(e) => e.stopPropagation()}>
                      <div className="flex items-center justify-end gap-1.5">
                        <Button
                          size="sm"
                          variant="outline"
                          onClick={() => openOrderDetail(order.id)}
                          className="h-8 px-2.5 rounded-lg border-line text-ink hover:bg-counter text-xs gap-1"
                          title="View Order"
                        >
                          <Eye className="w-3.5 h-3.5" />
                          <span>View</span>
                        </Button>
                      </div>
                    </TableCell>
                  </TableRow>
                );
              })
            )}
          </TableBody>
        </Table>
      </div>
    </div>
  );
}
