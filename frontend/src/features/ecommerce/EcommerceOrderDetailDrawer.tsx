import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { useUIStore } from '../../store/ui.store';
import { useEcommerce } from '../../hooks/useEcommerce';
import {
  Sheet,
  SheetContent,
} from '../../components/ui/sheet';
import { Button } from '../../components/ui/button';
import { formatPKR, timeAgo } from '../../lib/utils';
import {
  Clock,
  MapPin,
  CheckCircle2,
  XCircle,
  MessageSquare,
  Package,
  Truck,
  CreditCard,
  User,
  Phone,
  Mail,
  FileText,
  Check,
} from 'lucide-react';
import { EcommerceOrderStatus } from '../../types';
import { useWorkspaceStore } from '../../store/workspace.store';

export function EcommerceOrderDetailDrawer() {
  const navigate = useNavigate();
  const { orderDetailOpen, selectedOrderId, closeOrderDetail } = useUIStore();
  const { orders, updateOrderStatus, updateOrderPaymentStatus } = useEcommerce();
  const { currentWorkspace } = useWorkspaceStore();

  const isEcommerce = currentWorkspace.vertical === 'ecommerce';
  if (!isEcommerce) return null;

  const order = orders.find((o) => o.id === selectedOrderId || o.orderNumber === selectedOrderId);

  if (!order) return null;

  // Next status action configuration
  const nextStatusMap: Partial<Record<EcommerceOrderStatus, { next: EcommerceOrderStatus; label: string }>> = {
    new: { next: 'confirmed', label: 'Confirm Order' },
    confirmed: { next: 'processing', label: 'Start Processing' },
    processing: { next: 'shipped', label: 'Mark Shipped' },
    shipped: { next: 'delivered', label: 'Mark Delivered' },
  };

  const nextAction = nextStatusMap[order.status];

  // Status badge styling
  const statusBadges: Record<EcommerceOrderStatus, { label: string; bg: string; text: string }> = {
    new: { label: 'New Order', bg: 'bg-blue-50 border-blue-200', text: 'text-blue-700' },
    confirmed: { label: 'Confirmed', bg: 'bg-emerald-50 border-emerald-200', text: 'text-emerald-700' },
    processing: { label: 'Processing', bg: 'bg-amber-50 border-amber-200', text: 'text-amber-700' },
    shipped: { label: 'Shipped', bg: 'bg-indigo-50 border-indigo-200', text: 'text-indigo-700' },
    delivered: { label: 'Delivered', bg: 'bg-slate-100 border-slate-200', text: 'text-slate-700' },
    cancelled: { label: 'Cancelled', bg: 'bg-rose-50 border-rose-200', text: 'text-rose-700' },
  };

  const currentBadge = statusBadges[order.status] || statusBadges.new;

  return (
    <Sheet open={orderDetailOpen} onOpenChange={(open) => !open && closeOrderDetail()}>
      <SheetContent side="right" className="overflow-y-auto w-full sm:max-w-lg p-0">
        {/* Drawer Header */}
        <div className="p-6 border-b border-brand-border bg-brand-bg/40">
          <div className="flex items-center justify-between pr-6 mb-2">
            <div className="flex items-center gap-2.5">
              <span className="text-xl font-bold text-brand-navy">
                {order.orderNumber}
              </span>
              <span className={`text-xs font-semibold px-2.5 py-0.5 rounded-full border ${currentBadge.bg} ${currentBadge.text}`}>
                {currentBadge.label}
              </span>
            </div>
          </div>
          <div className="flex items-center gap-3 text-xs text-brand-muted">
            <span className="flex items-center gap-1">
              <Clock className="w-3.5 h-3.5" />
              {timeAgo(order.createdAt)}
            </span>
            <span>•</span>
            <span className="text-status-success-text font-semibold flex items-center gap-1">
              <MessageSquare className="w-3 h-3" />
              WhatsApp Channel
            </span>
            {order.trackingNumber && (
              <>
                <span>•</span>
                <span className="text-indigo-600 font-medium">Tracking: {order.trackingNumber}</span>
              </>
            )}
          </div>
        </div>

        {/* Drawer Body */}
        <div className="p-6 space-y-6">
          {/* Customer Card */}
          <div className="p-4 rounded-xl border border-brand-border bg-white shadow-subtle space-y-2.5">
            <div className="flex items-center justify-between">
              <span className="text-xs font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1.5">
                <User className="w-3.5 h-3.5 text-brand-primary" />
                Customer Details
              </span>
              <button
                onClick={() => {
                  closeOrderDetail();
                  navigate(`/inbox?phone=${order.customerPhone}`);
                }}
                className="text-xs font-semibold text-status-success-text hover:underline flex items-center gap-1"
              >
                <MessageSquare className="w-3 h-3" />
                Chat on WhatsApp
              </button>
            </div>
            <div>
              <p className="text-sm font-bold text-brand-navy">
                {order.customerName}
              </p>
              <p className="text-xs text-brand-muted mt-0.5 flex items-center gap-1">
                <Phone className="w-3 h-3" />
                {order.customerPhone}
              </p>
              {order.customerEmail && (
                <p className="text-xs text-brand-muted mt-0.5 flex items-center gap-1">
                  <Mail className="w-3 h-3" />
                  {order.customerEmail}
                </p>
              )}
            </div>

            {/* Delivery Address */}
            <div className="pt-2 border-t border-slate-100 flex items-start gap-2 text-xs">
              <MapPin className="w-3.5 h-3.5 text-brand-primary shrink-0 mt-0.5" />
              <div>
                <span className="font-semibold text-brand-navy">{order.area}, {order.city}</span>
                <p className="text-brand-muted mt-0.5">{order.deliveryAddress}</p>
              </div>
            </div>
          </div>

          {/* Fulfillment & Payment Meta */}
          <div className="grid grid-cols-2 gap-3">
            <div className="p-3 rounded-xl border border-brand-border bg-white space-y-1">
              <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
                <CreditCard className="w-3 h-3 text-brand-primary" />
                Payment Method
              </span>
              <p className="text-xs font-bold text-brand-navy uppercase">{order.paymentMethod}</p>
              <div className="flex items-center gap-1.5 pt-0.5">
                <span
                  className={`text-[10px] font-semibold px-2 py-0.5 rounded-full ${
                    order.paymentStatus === 'paid'
                      ? 'bg-emerald-50 text-emerald-700'
                      : 'bg-amber-50 text-amber-700'
                  }`}
                >
                  {order.paymentStatus === 'paid' ? 'Paid' : 'Pending Payment'}
                </span>
                {order.paymentStatus === 'pending' && (
                  <button
                    onClick={() => updateOrderPaymentStatus({ id: order.id, status: 'paid' })}
                    className="text-[10px] text-brand-primary hover:underline font-semibold"
                  >
                    Mark Paid
                  </button>
                )}
              </div>
            </div>

            <div className="p-3 rounded-xl border border-brand-border bg-white space-y-1">
              <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
                <Truck className="w-3 h-3 text-brand-primary" />
                Fulfillment
              </span>
              <p className="text-xs font-bold text-brand-navy capitalize">{order.fulfillmentType}</p>
              <span className="text-[10px] text-brand-muted block">Doorstep Dispatch</span>
            </div>
          </div>

          {/* Ordered Products with Variants */}
          <div className="space-y-3">
            <span className="text-xs font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1.5">
              <Package className="w-3.5 h-3.5 text-brand-primary" />
              Products Ordered ({order.items.reduce((acc, i) => acc + i.quantity, 0)})
            </span>
            <div className="divide-y divide-slate-100 border border-brand-border rounded-xl bg-white overflow-hidden">
              {order.items.map((item) => (
                <div key={item.id} className="p-3.5 flex items-start justify-between gap-3">
                  <div className="space-y-1">
                    <div className="flex items-center gap-2">
                      <span className="w-5 h-5 rounded-md bg-brand-primary-light text-brand-primary font-bold text-xs flex items-center justify-center shrink-0">
                        {item.quantity}×
                      </span>
                      <p className="font-semibold text-xs text-brand-navy">
                        {item.name}
                      </p>
                    </div>
                    {item.variant && (
                      <span className="inline-block text-[11px] font-medium text-brand-muted bg-slate-100 px-2 py-0.5 rounded-md ml-7">
                        {item.variant}
                      </span>
                    )}
                    {item.sku && (
                      <p className="text-[10px] text-slate-400 font-mono ml-7">SKU: {item.sku}</p>
                    )}
                  </div>
                  <div className="text-right shrink-0">
                    <span className="font-bold text-xs text-brand-navy block">
                      {formatPKR(item.price * item.quantity)}
                    </span>
                    {item.quantity > 1 && (
                      <span className="text-[10px] text-brand-muted block">
                        {formatPKR(item.price)} each
                      </span>
                    )}
                  </div>
                </div>
              ))}
            </div>
          </div>

          {/* Financial Breakdown */}
          <div className="p-4 rounded-xl border border-brand-border bg-brand-bg/50 space-y-2 text-xs">
            <div className="flex justify-between text-brand-muted">
              <span>Subtotal</span>
              <span>{formatPKR(order.subtotal)}</span>
            </div>
            <div className="flex justify-between text-brand-muted">
              <span>Delivery Charge</span>
              <span>{order.deliveryFee ? formatPKR(order.deliveryFee) : 'Free'}</span>
            </div>
            {order.discount > 0 && (
              <div className="flex justify-between text-status-success-text font-medium">
                <span>Discount / Promo</span>
                <span>-{formatPKR(order.discount)}</span>
              </div>
            )}
            <div className="pt-2 border-t border-brand-border flex justify-between font-bold text-sm text-brand-navy">
              <span>Total Bill</span>
              <span>{formatPKR(order.total)}</span>
            </div>
          </div>

          {/* Customer Notes */}
          {order.notes && (
            <div className="p-3.5 rounded-xl border border-amber-200 bg-amber-50/60 space-y-1">
              <span className="text-[10px] font-bold uppercase tracking-wider text-amber-900 flex items-center gap-1">
                <FileText className="w-3 h-3 text-amber-700" />
                Customer Notes
              </span>
              <p className="text-xs text-amber-950 italic">"{order.notes}"</p>
            </div>
          )}

          {/* Action Lifecycle Buttons */}
          <div className="space-y-2 pt-2 border-t border-brand-border">
            {nextAction && (
              <Button
                className="w-full font-bold gap-2 py-2.5 h-11 text-sm bg-brand-primary hover:bg-brand-primary-hover text-white shadow-sm"
                onClick={async () => {
                  await updateOrderStatus({ id: order.id, status: nextAction.next });
                }}
              >
                <Check className="w-4 h-4" />
                <span>{nextAction.label}</span>
              </Button>
            )}

            {order.status !== 'cancelled' && order.status !== 'delivered' && (
              <Button
                variant="outline"
                className="w-full text-xs text-status-danger hover:bg-status-danger-bg hover:text-status-danger hover:border-status-danger/30"
                onClick={async () => {
                  await updateOrderStatus({ id: order.id, status: 'cancelled' });
                }}
              >
                <XCircle className="w-3.5 h-3.5 mr-1" />
                Cancel Order
              </Button>
            )}
          </div>
        </div>
      </SheetContent>
    </Sheet>
  );
}
