import { useState } from 'react';
import { useOrders } from '../../hooks/useOrders';
import { useUIStore } from '../../store/ui.store';
import { useDateFilterStore } from '../../store/dateFilter.store';
import {
  Table,
  TableHeader,
  TableBody,
  TableRow,
  TableHead,
  TableCell,
} from '../../components/ui/table';
import { StatusBadge } from '../../components/shared/StatusBadge';
import { formatPKR, timeAgo } from '../../lib/utils';
import { cn } from '../../lib/utils';
import { Eye, Clock, Globe, MessageCircle, QrCode } from 'lucide-react';
import { OrderStatus } from '../../types';
import { matchesOrderFilters, matchesOrderSearch, orderSourceLabel, orderTypeContext, paymentMethodLabel, type FulfillmentFilter, type OrderSourceFilter } from './orderPresentation';

interface OrdersTableProps {
  searchQuery?: string;
  statusFilter?: string;
  sourceFilter?: OrderSourceFilter;
  fulfillmentFilter?: FulfillmentFilter;
  ordersOverride?: import('../../types').Order[];
}

export function OrdersTable({ searchQuery = '', statusFilter = 'all', sourceFilter = 'all', fulfillmentFilter = 'all', ordersOverride }: OrdersTableProps) {
  const ordersData = useOrders({ enabled: ordersOverride === undefined });
  const orders = ordersOverride ?? ordersData.orders;
  const { isLoading, error } = ordersData;
  const { openOrderDetail } = useUIStore();
  const { isDateInFilter } = useDateFilterStore();

  const filteredOrders = orders.filter((o) => {
    if (!isDateInFilter(o.createdAt)) {
      return false;
    }
    if (statusFilter !== 'all' && o.status !== statusFilter) {
      return false;
    }
    return matchesOrderFilters(o, sourceFilter, fulfillmentFilter) && matchesOrderSearch(o, searchQuery);
  });

  return (
    <div className="border border-slate-200/80 rounded-2xl bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] overflow-hidden">
      <Table>
        <TableHeader>
          <TableRow>
            <TableHead className="w-[120px]">Order ID</TableHead>
            <TableHead>Customer</TableHead>
            <TableHead>Area</TableHead>
            <TableHead className="min-w-[160px]">Order Type</TableHead>
            <TableHead>Items Summary</TableHead>
            <TableHead>Total Amount</TableHead>
            <TableHead>Payment</TableHead>
            <TableHead>Status</TableHead>
            <TableHead className="w-[80px] text-right">Action</TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          {isLoading ? (
            <TableRow>
              <TableCell colSpan={9} className="h-32 text-center text-slate-400 text-sm">
                <div className="flex items-center justify-center gap-2">
                  <div className="w-4 h-4 border-2 border-[#16A34A] border-t-transparent rounded-full animate-spin" />
                  <span>Loading orders...</span>
                </div>
              </TableCell>
            </TableRow>
          ) : error ? (
            <TableRow>
              <TableCell colSpan={9} className="h-32 text-center text-rose-500 text-sm">
                Failed to load orders from server.
              </TableCell>
            </TableRow>
          ) : orders.length === 0 ? (
            <TableRow>
              <TableCell colSpan={9} className="h-32 text-center text-slate-400 text-sm">
                No orders recorded yet.
              </TableCell>
            </TableRow>
          ) : filteredOrders.length === 0 ? (
            <TableRow>
              <TableCell colSpan={9} className="h-32 text-center text-slate-400 text-sm">
                No orders match your filter criteria.
              </TableCell>
            </TableRow>
          ) : (
            filteredOrders.map((order) => (
              <TableRow
                key={order.id}
                onClick={() => openOrderDetail(order.id)}
                className="cursor-pointer hover:bg-slate-50/60 transition-colors"
              >
                <TableCell className="font-bold text-[#16A34A]">
                  {order.orderNumber}
                  <span className="text-[11px] font-normal text-slate-400 flex items-center gap-1 mt-0.5">
                    <Clock className="w-3 h-3" />
                    {timeAgo(order.createdAt)}
                  </span>
                </TableCell>

                <TableCell>
                  <p className="font-semibold text-slate-900 text-xs sm:text-sm">
                    {order.customerName}
                  </p>
                  <p className="text-xs text-slate-400">{order.customerPhone}</p>
                </TableCell>

                <TableCell className="text-xs font-medium text-slate-700">
                  {order.area}
                </TableCell>

                <TableCell className="min-w-[160px] text-xs">
                  <p className={cn(
                    'flex items-center gap-1.5 font-semibold',
                    order.source === 'qr_menu' ? 'text-purple-700' : order.source === 'web' ? 'text-sky-700' : 'text-emerald-600'
                  )}>
                    {order.source === 'qr_menu' ? <QrCode className="h-3.5 w-3.5" /> : order.source === 'web' ? <Globe className="h-3.5 w-3.5" /> : <MessageCircle className="h-3.5 w-3.5" />}
                    {orderSourceLabel(order.source)}
                  </p>
                  <p className="mt-0.5 whitespace-nowrap text-slate-500">{orderTypeContext(order)}</p>
                </TableCell>

                <TableCell className="max-w-xs truncate text-xs text-slate-500">
                  {order.items.map((i) => `${i.quantity}× ${i.name}`).join(', ')}
                </TableCell>

                <TableCell className="font-bold text-sm text-slate-900">
                  {formatPKR(order.total)}
                </TableCell>

                <TableCell>
                  <span className="block text-xs font-medium text-slate-500">
                    {paymentMethodLabel(order)}
                  </span>
                  <div className="flex items-center gap-1 mt-0.5">
                    <StatusBadge status={order.paymentStatus} className="text-[10px]" />
                    {order.paymentReceiptPath && (
                      <span className="text-[10px] text-emerald-700 bg-emerald-50 px-1 py-0.2 rounded border border-emerald-200">
                        Receipt
                      </span>
                    )}
                  </div>
                </TableCell>

                <TableCell>
                  <StatusBadge status={order.status} />
                </TableCell>

                <TableCell className="text-right">
                  <button
                    onClick={(e) => {
                      e.stopPropagation();
                      openOrderDetail(order.id);
                    }}
                    className="p-1.5 rounded-lg text-slate-400 hover:text-slate-900 hover:bg-slate-100 transition-colors"
                    title="View Details"
                  >
                    <Eye className="w-4 h-4" />
                  </button>
                </TableCell>
              </TableRow>
            ))
          )}
        </TableBody>
      </Table>
    </div>
  );
}
