import React from 'react';
import { ActiveOrderReceipt } from '../../types';
import { formatPKR } from '../../lib/utils';
import {
  ShoppingBag,
  Clock,
  MapPin,
  CreditCard,
  Truck,
  ChevronRight,
  Receipt,
  FileText,
} from 'lucide-react';
import { Button } from '../../components/ui/button';

interface ActiveOrderReceiptCardProps {
  order: ActiveOrderReceipt | null;
  isLoading?: boolean;
  onViewOrder: (orderId: string) => void;
}

function getStatusBadge(status: string) {
  switch (status.toLowerCase()) {
    case 'new':
    case 'pending':
      return {
        label: 'New Order',
        className: 'bg-amber-100 text-amber-800 border-amber-300',
      };
    case 'confirmed':
      return {
        label: 'Confirmed',
        className: 'bg-blue-100 text-blue-800 border-blue-300',
      };
    case 'preparing':
      return {
        label: 'Preparing',
        className: 'bg-indigo-100 text-indigo-800 border-indigo-300',
      };
    case 'ready':
      return {
        label: 'Ready for Pickup/Delivery',
        className: 'bg-emerald-100 text-emerald-800 border-emerald-300',
      };
    default:
      return {
        label: status.toUpperCase(),
        className: 'bg-slate-100 text-slate-800 border-slate-300',
      };
  }
}

export const ActiveOrderReceiptCard: React.FC<ActiveOrderReceiptCardProps> = ({
  order,
  isLoading,
  onViewOrder,
}) => {
  if (isLoading) {
    return (
      <div className="p-3.5 rounded-xl border border-brand-border bg-slate-50/60 animate-pulse space-y-2.5 text-xs">
        <div className="h-4 bg-slate-200 rounded w-2/3"></div>
        <div className="h-16 bg-slate-200 rounded"></div>
        <div className="h-6 bg-slate-200 rounded"></div>
      </div>
    );
  }

  if (!order) {
    return (
      <div className="p-3.5 rounded-xl border border-dashed border-slate-200 bg-slate-50/50 text-center space-y-1 text-xs">
        <Receipt className="w-5 h-5 text-slate-400 mx-auto" />
        <p className="font-semibold text-slate-600">No Active Order</p>
        <p className="text-[11px] text-slate-400">
          This customer has no active orders in progress.
        </p>
      </div>
    );
  }

  const badge = getStatusBadge(order.status);

  return (
    <div className="rounded-xl border border-brand-primary/30 bg-white shadow-xs overflow-hidden text-xs">
      {/* Receipt Header */}
      <div className="p-3 bg-brand-primary-light/30 border-b border-brand-primary/20 flex items-center justify-between">
        <div className="flex items-center gap-1.5 min-w-0">
          <Receipt className="w-4 h-4 text-brand-primary shrink-0" />
          <span className="font-bold text-slate-900 truncate">
            {order.orderNumber}
          </span>
          {order.activeOrdersCount > 1 && (
            <span className="text-[10px] font-semibold px-1.5 py-0.2 rounded-full bg-brand-primary/20 text-brand-primary shrink-0">
              +{order.activeOrdersCount - 1} more
            </span>
          )}
        </div>
        <span
          className={`text-[10px] font-bold px-2 py-0.5 rounded-full border shrink-0 ${badge.className}`}
        >
          {badge.label}
        </span>
      </div>

      {/* Items Section */}
      <div className="p-3 space-y-2">
        <div className="space-y-1.5 max-h-48 overflow-y-auto pr-1">
          {order.items.map((item, idx) => (
            <div
              key={item.id || idx}
              className="p-1.5 rounded-lg bg-slate-50/80 border border-slate-100 flex items-start justify-between gap-2"
            >
              <div className="min-w-0 flex-1">
                <div className="flex items-baseline gap-1.5 font-semibold text-slate-900 text-xs">
                  <span className="text-brand-primary font-bold">{item.quantity}x</span>
                  <span className="truncate">{item.name}</span>
                </div>
                {item.variantName && (
                  <p className="text-[10px] text-slate-500 font-medium">
                    Variant: {item.variantName}
                  </p>
                )}
                {item.addOns && item.addOns.length > 0 && (
                  <p className="text-[10px] text-slate-400">
                    Add-ons:{' '}
                    {item.addOns
                      .map((a) => (typeof a === 'string' ? a : a.name))
                      .join(', ')}
                  </p>
                )}
                {item.specialInstructions && (
                  <p className="text-[10px] text-amber-700 italic">
                    Note: {item.specialInstructions}
                  </p>
                )}
              </div>
              <span className="font-semibold text-slate-800 shrink-0 text-xs">
                {formatPKR(item.lineTotal)}
              </span>
            </div>
          ))}
        </div>

        {/* Pricing Summary */}
        <div className="pt-2 border-t border-slate-100 space-y-1 text-[11px] text-slate-600">
          <div className="flex justify-between">
            <span>Subtotal</span>
            <span className="font-medium text-slate-800">{formatPKR(order.subtotal)}</span>
          </div>
          {order.deliveryFee > 0 && (
            <div className="flex justify-between">
              <span>Delivery Fee</span>
              <span className="font-medium text-slate-800">{formatPKR(order.deliveryFee)}</span>
            </div>
          )}
          {order.discount > 0 && (
            <div className="flex justify-between text-emerald-600 font-medium">
              <span>Discount</span>
              <span>-{formatPKR(order.discount)}</span>
            </div>
          )}
          <div className="flex justify-between pt-1 border-t border-slate-200/80 font-bold text-xs text-slate-900">
            <span>Total</span>
            <span className="text-brand-primary font-bold text-sm">
              {formatPKR(order.total)}
            </span>
          </div>
        </div>

        {/* Fulfillment & Payment Details */}
        <div className="pt-2 border-t border-slate-100 grid grid-cols-2 gap-2 text-[10px] text-slate-500">
          <div className="flex items-center gap-1">
            <CreditCard className="w-3 h-3 text-slate-400 shrink-0" />
            <span className="truncate">
              {order.paymentMethod.toUpperCase()} •{' '}
              <span
                className={
                  order.paymentStatus === 'paid'
                    ? 'text-emerald-600 font-semibold'
                    : 'text-amber-600 font-semibold'
                }
              >
                {order.paymentStatus}
              </span>
            </span>
          </div>
          <div className="flex items-center gap-1">
            <Truck className="w-3 h-3 text-slate-400 shrink-0" />
            <span className="truncate capitalize">{order.fulfillmentType}</span>
          </div>
        </div>

        {order.deliveryAddress && (
          <div className="text-[10px] text-slate-500 flex items-start gap-1">
            <MapPin className="w-3 h-3 text-slate-400 shrink-0 mt-0.5" />
            <span className="line-clamp-2">{order.deliveryAddress}</span>
          </div>
        )}

        {/* Action Button */}
        <Button
          size="sm"
          variant="outline"
          onClick={() => onViewOrder(order.id || order.orderNumber)}
          className="w-full h-8 text-xs font-semibold border-brand-primary/40 text-brand-primary hover:bg-brand-primary/10 rounded-lg mt-2 flex items-center justify-center gap-1"
        >
          <span>View Order Details</span>
          <ChevronRight className="w-3.5 h-3.5" />
        </Button>
      </div>
    </div>
  );
};
