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
  Package,
  Eye,
  MessageSquare,
  Clock,
  Filter,
  CheckCircle2,
  Truck,
  RotateCcw,
} from 'lucide-react';
import { cn } from '../../lib/utils';
import { EcommerceOrderStatus, PaymentStatus } from '../../types';

export function EcommerceOrdersPage() {
  const { orders, updateOrderStatus } = useEcommerce();
  const { openOrderDetail } = useUIStore();

  const [searchQuery, setSearchQuery] = useState('');
  const [statusFilter, setStatusFilter] = useState<string>('all');
  const [paymentFilter, setPaymentFilter] = useState<string>('all');

  // Status mapping
  const statusColors: Record<EcommerceOrderStatus, { label: string; bg: string; text: string }> = {
    new: { label: 'New', bg: 'bg-blue-50 border-blue-200', text: 'text-blue-700' },
    confirmed: { label: 'Confirmed', bg: 'bg-emerald-50 border-emerald-200', text: 'text-emerald-700' },
    processing: { label: 'Processing', bg: 'bg-amber-50 border-amber-200', text: 'text-amber-700' },
    shipped: { label: 'Shipped', bg: 'bg-indigo-50 border-indigo-200', text: 'text-indigo-700' },
    delivered: { label: 'Delivered', bg: 'bg-slate-100 border-slate-200', text: 'text-slate-700' },
    cancelled: { label: 'Cancelled', bg: 'bg-rose-50 border-rose-200', text: 'text-rose-700' },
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
    <div className="space-y-6">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pb-2 border-b border-brand-border">
        <div>
          <div className="flex items-center gap-2.5">
            <h1 className="text-2xl font-bold tracking-tight text-brand-navy">
              Ecommerce Orders
            </h1>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-brand-primary-light text-brand-primary">
              {orders.length} Total Orders
            </span>
          </div>
          <p className="text-xs sm:text-sm text-brand-muted mt-1">
            Incoming WhatsApp orders, inventory reservation, and fulfillment dispatch.
          </p>
        </div>
      </div>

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
                'px-3 py-1.5 rounded-lg text-xs font-medium whitespace-nowrap transition-colors border',
                statusFilter === item.key
                  ? 'bg-brand-navy text-white border-brand-navy shadow-sm'
                  : 'bg-white text-brand-slate border-brand-border hover:bg-brand-bg'
              )}
            >
              {item.label}
              {item.key === 'new' && (
                <span className="ml-1.5 px-1.5 py-0.2 bg-blue-500 text-white rounded-full text-[10px] font-bold">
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
            className="h-10 px-3 rounded-xl border border-brand-border text-xs bg-white text-brand-slate outline-none focus:border-brand-primary"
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
              placeholder="Search order #, customer, phone..."
            />
          </div>
        </div>
      </div>

      {/* Orders Table */}
      <div className="border border-brand-border rounded-xl bg-white shadow-subtle overflow-hidden">
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>Order</TableHead>
              <TableHead>Customer</TableHead>
              <TableHead>Items</TableHead>
              <TableHead>Amount</TableHead>
              <TableHead>Payment</TableHead>
              <TableHead>Fulfillment</TableHead>
              <TableHead>Status</TableHead>
              <TableHead>Date</TableHead>
              <TableHead className="w-[120px] text-right">Actions</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {filteredOrders.length === 0 ? (
              <TableRow>
                <TableCell colSpan={9} className="h-36 text-center text-brand-muted text-sm">
                  No orders match the selected filters or search query.
                </TableCell>
              </TableRow>
            ) : (
              filteredOrders.map((order) => {
                const badge = statusColors[order.status] || statusColors.new;
                return (
                  <TableRow
                    key={order.id}
                    className="hover:bg-brand-bg/40 cursor-pointer"
                    onClick={() => openOrderDetail(order.id)}
                  >
                    {/* Order ID */}
                    <TableCell className="font-bold text-xs text-brand-navy">
                      <div>
                        <span>{order.orderNumber}</span>
                        <span className="block text-[10px] text-brand-muted font-normal">
                          via {order.source}
                        </span>
                      </div>
                    </TableCell>

                    {/* Customer */}
                    <TableCell>
                      <div>
                        <p className="font-semibold text-xs text-brand-navy">
                          {order.customerName}
                        </p>
                        <p className="text-[11px] text-brand-muted">{order.customerPhone}</p>
                        <p className="text-[10px] text-brand-muted">{order.area}</p>
                      </div>
                    </TableCell>

                    {/* Items */}
                    <TableCell className="text-xs">
                      <div className="space-y-0.5 max-w-[200px]">
                        {order.items.map((i) => (
                          <div key={i.id} className="truncate">
                            <span className="font-semibold text-brand-navy">{i.quantity}×</span>{' '}
                            <span className="text-brand-slate">{i.name}</span>
                            {i.variant && (
                              <span className="text-[10px] text-brand-muted block ml-4 truncate">
                                {i.variant}
                              </span>
                            )}
                          </div>
                        ))}
                      </div>
                    </TableCell>

                    {/* Amount */}
                    <TableCell className="font-bold text-xs text-brand-navy">
                      {formatPKR(order.total)}
                      <span className="block text-[10px] text-brand-muted font-normal">
                        Fee: {order.deliveryFee ? formatPKR(order.deliveryFee) : 'Free'}
                      </span>
                    </TableCell>

                    {/* Payment */}
                    <TableCell>
                      <div>
                        <span className="text-xs font-semibold uppercase text-brand-navy block">
                          {order.paymentMethod}
                        </span>
                        <span
                          className={`text-[10px] font-semibold px-2 py-0.5 rounded-full inline-block mt-0.5 ${
                            order.paymentStatus === 'paid'
                              ? 'bg-emerald-50 text-emerald-700'
                              : 'bg-amber-50 text-amber-700'
                          }`}
                        >
                          {order.paymentStatus === 'paid' ? 'Paid' : 'Pending'}
                        </span>
                      </div>
                    </TableCell>

                    {/* Fulfillment */}
                    <TableCell>
                      <div className="flex items-center gap-1 text-xs text-brand-slate capitalize">
                        <Truck className="w-3.5 h-3.5 text-brand-primary" />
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
                    <TableCell className="text-xs text-brand-muted whitespace-nowrap">
                      {timeAgo(order.createdAt)}
                    </TableCell>

                    {/* Actions */}
                    <TableCell className="text-right" onClick={(e) => e.stopPropagation()}>
                      <div className="flex items-center justify-end gap-1.5">
                        <Button
                          size="sm"
                          variant="outline"
                          onClick={() => openOrderDetail(order.id)}
                          className="h-8 px-2.5 text-xs text-brand-slate gap-1"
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
