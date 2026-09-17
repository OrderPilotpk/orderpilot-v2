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

export function EcommerceOrdersPage() {
  const { orders } = useEcommerce();
  const { openOrderDetail } = useUIStore();

  const [searchQuery, setSearchQuery] = useState('');
  const [statusFilter, setStatusFilter] = useState<string>('all');
  const [paymentFilter, setPaymentFilter] = useState<string>('all');

  // Status mapping
  const statusColors: Record<EcommerceOrderStatus, { label: string; bg: string; text: string }> = {
    new: { label: 'New', bg: 'bg-blue-50 border-blue-200', text: 'text-blue-700' },
    confirmed: { label: 'Confirmed', bg: 'bg-emerald-50 border-emerald-200/60', text: 'text-[#16A34A]' },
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
    <div className="space-y-6 sm:space-y-8">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <div className="flex items-center gap-2.5">
            <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
              Ecommerce Orders
            </h1>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-emerald-50 text-[#16A34A] border border-emerald-200/60">
              {orders.length} Total Orders
            </span>
          </div>
          <p className="text-sm text-slate-500 mt-1">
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
                'px-3.5 py-1.5 rounded-xl text-xs font-semibold uppercase tracking-wider whitespace-nowrap transition-all border',
                statusFilter === item.key
                  ? 'bg-slate-900 text-white border-slate-900 shadow-xs'
                  : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50 hover:text-slate-900'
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
            className="h-11 px-3 rounded-xl border border-slate-200 text-xs bg-white text-slate-700 outline-none focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A]"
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

      {/* Orders Table */}
      <div className="border border-slate-200/80 rounded-2xl bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] overflow-hidden">
        <Table>
          <TableHeader>
            <TableRow className="border-b border-slate-200/80 bg-slate-50/70">
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Order</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Customer</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Items</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Amount</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Payment</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Fulfillment</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Status</TableHead>
              <TableHead className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Date</TableHead>
              <TableHead className="w-[120px] text-right text-[11px] font-bold uppercase tracking-wider text-slate-400">Actions</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {filteredOrders.length === 0 ? (
              <TableRow>
                <TableCell colSpan={9} className="h-36 text-center text-slate-400 text-sm">
                  No orders match the selected filters or search query.
                </TableCell>
              </TableRow>
            ) : (
              filteredOrders.map((order) => {
                const badge = statusColors[order.status] || statusColors.new;
                return (
                  <TableRow
                    key={order.id}
                    className="hover:bg-slate-50/60 cursor-pointer border-b border-slate-100"
                    onClick={() => openOrderDetail(order.id)}
                  >
                    {/* Order ID */}
                    <TableCell className="font-bold text-xs text-[#16A34A]">
                      <div>
                        <span>{order.orderNumber}</span>
                        <span className="block text-[10px] text-slate-400 font-normal">
                          via {order.source}
                        </span>
                      </div>
                    </TableCell>

                    {/* Customer */}
                    <TableCell>
                      <div>
                        <p className="font-semibold text-xs text-slate-900">
                          {order.customerName}
                        </p>
                        <p className="text-[11px] text-slate-400">{order.customerPhone}</p>
                        <p className="text-[10px] text-slate-400">{order.area}</p>
                      </div>
                    </TableCell>

                    {/* Items */}
                    <TableCell className="text-xs">
                      <div className="space-y-0.5 max-w-[200px]">
                        {order.items.map((i) => (
                          <div key={i.id} className="truncate">
                            <span className="font-semibold text-slate-900">{i.quantity}×</span>{' '}
                            <span className="text-slate-600">{i.name}</span>
                            {i.variant && (
                              <span className="text-[10px] text-slate-400 block ml-4 truncate">
                                {i.variant}
                              </span>
                            )}
                          </div>
                        ))}
                      </div>
                    </TableCell>

                    {/* Amount */}
                    <TableCell className="font-bold text-xs text-slate-900">
                      {formatPKR(order.total)}
                      <span className="block text-[10px] text-slate-400 font-normal">
                        Fee: {order.deliveryFee ? formatPKR(order.deliveryFee) : 'Free'}
                      </span>
                    </TableCell>

                    {/* Payment */}
                    <TableCell>
                      <div>
                        <span className="text-xs font-semibold uppercase text-slate-700 block">
                          {order.paymentMethod}
                        </span>
                        <span
                          className={`text-[10px] font-semibold px-2 py-0.5 rounded-full inline-block mt-0.5 ${
                            order.paymentStatus === 'paid'
                              ? 'bg-emerald-50 text-[#16A34A] border border-emerald-200/60'
                              : 'bg-amber-50 text-amber-700 border border-amber-200'
                          }`}
                        >
                          {order.paymentStatus === 'paid' ? 'Paid' : 'Pending'}
                        </span>
                      </div>
                    </TableCell>

                    {/* Fulfillment */}
                    <TableCell>
                      <div className="flex items-center gap-1 text-xs text-slate-600 capitalize">
                        <Truck className="w-3.5 h-3.5 text-[#16A34A]" />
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
                    <TableCell className="text-xs text-slate-400 whitespace-nowrap">
                      {timeAgo(order.createdAt)}
                    </TableCell>

                    {/* Actions */}
                    <TableCell className="text-right" onClick={(e) => e.stopPropagation()}>
                      <div className="flex items-center justify-end gap-1.5">
                        <Button
                          size="sm"
                          variant="outline"
                          onClick={() => openOrderDetail(order.id)}
                          className="h-8 px-2.5 rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 text-xs gap-1"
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
