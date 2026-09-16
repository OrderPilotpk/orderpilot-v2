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
import { Eye, Clock } from 'lucide-react';
import { OrderStatus } from '../../types';

interface OrdersTableProps {
  searchQuery?: string;
  statusFilter?: string;
}

export function OrdersTable({ searchQuery = '', statusFilter = 'all' }: OrdersTableProps) {
  const { orders } = useOrders();
  const { openOrderDetail } = useUIStore();
  const { isDateInFilter } = useDateFilterStore();

  const filteredOrders = orders.filter((o) => {
    if (!isDateInFilter(o.createdAt)) {
      return false;
    }
    if (statusFilter !== 'all' && o.status !== statusFilter) {
      return false;
    }
    if (!searchQuery) return true;
    const query = searchQuery.toLowerCase();
    return (
      o.orderNumber.toLowerCase().includes(query) ||
      o.customerName.toLowerCase().includes(query) ||
      o.customerPhone.includes(query) ||
      o.area.toLowerCase().includes(query)
    );
  });

  return (
    <div className="border border-brand-border rounded-xl bg-white shadow-subtle overflow-hidden">
      <Table>
        <TableHeader>
          <TableRow>
            <TableHead className="w-[120px]">Order ID</TableHead>
            <TableHead>Customer</TableHead>
            <TableHead>Area</TableHead>
            <TableHead>Items Summary</TableHead>
            <TableHead>Total Amount</TableHead>
            <TableHead>Payment</TableHead>
            <TableHead>Status</TableHead>
            <TableHead className="w-[80px] text-right">Action</TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          {filteredOrders.length === 0 ? (
            <TableRow>
              <TableCell colSpan={8} className="h-32 text-center text-brand-muted text-sm">
                No orders match your filter criteria.
              </TableCell>
            </TableRow>
          ) : (
            filteredOrders.map((order) => (
              <TableRow
                key={order.id}
                onClick={() => openOrderDetail(order.id)}
                className="cursor-pointer hover:bg-brand-bg transition-colors"
              >
                <TableCell className="font-bold text-brand-navy">
                  {order.orderNumber}
                  <span className="block text-[11px] font-normal text-brand-muted flex items-center gap-1 mt-0.5">
                    <Clock className="w-3 h-3" />
                    {timeAgo(order.createdAt)}
                  </span>
                </TableCell>

                <TableCell>
                  <p className="font-semibold text-brand-navy text-xs sm:text-sm">
                    {order.customerName}
                  </p>
                  <p className="text-xs text-brand-muted">{order.customerPhone}</p>
                </TableCell>

                <TableCell className="text-xs font-medium text-brand-slate">
                  {order.area}
                </TableCell>

                <TableCell className="max-w-xs truncate text-xs text-brand-muted">
                  {order.items.map((i) => `${i.quantity}× ${i.name}`).join(', ')}
                </TableCell>

                <TableCell className="font-bold text-sm text-brand-navy">
                  {formatPKR(order.total)}
                </TableCell>

                <TableCell>
                  <span className="text-xs uppercase font-medium text-brand-muted block">
                    {order.paymentMethod?.replace('_', ' ')}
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
                    className="p-1.5 rounded-lg text-brand-muted hover:text-brand-navy hover:bg-brand-bg"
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
