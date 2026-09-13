import { useNavigate } from 'react-router-dom';
import { useUIStore } from '../../store/ui.store';
import { useOrders } from '../../hooks/useOrders';
import {
  Sheet,
  SheetContent,
} from '../../components/ui/sheet';
import { Button } from '../../components/ui/button';
import { StatusBadge } from '../../components/shared/StatusBadge';
import { formatPKR, timeAgo } from '../../lib/utils';
import {
  Clock,
  MapPin,
  CheckCircle2,
  XCircle,
  MessageSquare,
  AlertCircle,
} from 'lucide-react';
import { OrderStatus } from '../../types';

export function OrderDetailDrawer() {
  const navigate = useNavigate();
  const { orderDetailOpen, selectedOrderId, closeOrderDetail } = useUIStore();
  const { orders, updateStatus } = useOrders();

  const order = orders.find((o) => o.id === selectedOrderId);

  if (!order) return null;

  const nextStatusMap: Partial<Record<OrderStatus, { next: OrderStatus; label: string }>> = {
    new: { next: 'confirmed', label: 'Confirm Order' },
    confirmed: { next: 'preparing', label: 'Send to Kitchen' },
    preparing: { next: 'ready', label: 'Mark Ready for Pickup' },
    ready: { next: 'completed', label: 'Mark as Completed' },
  };

  const nextAction = nextStatusMap[order.status];

  return (
    <Sheet open={orderDetailOpen} onOpenChange={(open) => !open && closeOrderDetail()}>
      <SheetContent side="right" className="overflow-y-auto w-full sm:max-w-lg p-0">
        {/* Drawer Header */}
        <div className="p-6 border-b border-brand-border bg-brand-bg/40">
          <div className="flex items-center justify-between pr-6 mb-2">
            <div className="flex items-center gap-2">
              <span className="text-xl font-bold text-brand-navy">
                {order.orderNumber}
              </span>
              <StatusBadge status={order.status} />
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
          </div>
        </div>

        <div className="p-6 space-y-6">
          {/* Customer Info Card */}
          <div className="p-4 rounded-xl border border-brand-border bg-white space-y-3">
            <div className="flex items-center justify-between">
              <div>
                <h4 className="font-semibold text-sm text-brand-navy">
                  {order.customerName}
                </h4>
                <p className="text-xs text-brand-muted mt-0.5">
                  {order.customerPhone}
                </p>
              </div>
              <button
                onClick={() => {
                  closeOrderDetail();
                  navigate(`/inbox?customer=${order.customerId}&phone=${order.customerPhone}`);
                }}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-status-success-bg text-status-success-text text-xs font-semibold hover:bg-status-success/20 transition-colors"
              >
                <MessageSquare className="w-3.5 h-3.5" />
                WhatsApp
              </button>
            </div>

            <div className="flex items-start gap-2 pt-2 border-t border-brand-border/60 text-xs text-brand-slate">
              <MapPin className="w-4 h-4 text-brand-muted shrink-0 mt-0.5" />
              <div>
                <span className="font-semibold text-brand-navy block mb-0.5">
                  Delivery Area: {order.area}
                </span>
                <span className="text-brand-muted leading-relaxed">
                  {order.deliveryAddress}
                </span>
              </div>
            </div>

            {order.notes && (
              <div className="p-2.5 rounded-lg bg-status-warning-bg/40 border border-status-warning/20 text-xs text-status-warning-text flex items-start gap-2">
                <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
                <span><strong>Special Note:</strong> {order.notes}</span>
              </div>
            )}
          </div>

          {/* Items Breakdown */}
          <div>
            <h4 className="text-xs font-bold uppercase tracking-wider text-brand-muted mb-3">
              Order Items ({order.items.reduce((sum, i) => sum + i.quantity, 0)})
            </h4>
            <div className="border border-brand-border rounded-xl divide-y divide-brand-border/80 bg-white overflow-hidden">
              {order.items.map((item) => (
                <div key={item.id} className="p-3.5 flex items-start justify-between gap-3 text-sm">
                  <div className="flex items-start gap-2.5">
                    <span className="w-6 h-6 rounded-md bg-brand-bg border border-brand-border flex items-center justify-center font-bold text-xs text-brand-navy shrink-0">
                      {item.quantity}×
                    </span>
                    <div>
                      <p className="font-medium text-brand-navy leading-tight">
                        {item.name}
                      </p>
                      {item.variant && (
                        <p className="text-xs text-brand-muted mt-0.5">
                          Variant: {item.variant}
                        </p>
                      )}
                      {item.addOns && item.addOns.length > 0 && (
                        <p className="text-xs text-brand-muted mt-0.5">
                          Add-ons: {item.addOns.map((a) => a.name).join(', ')}
                        </p>
                      )}
                    </div>
                  </div>
                  <span className="font-semibold text-brand-navy shrink-0">
                    {formatPKR(item.price * item.quantity)}
                  </span>
                </div>
              ))}
            </div>
          </div>

          {/* Payment & Financial Totals */}
          <div className="p-4 rounded-xl border border-brand-border bg-white space-y-2 text-xs">
            <div className="flex items-center justify-between text-brand-muted">
              <span>Subtotal</span>
              <span className="font-medium text-brand-navy">{formatPKR(order.subtotal)}</span>
            </div>
            <div className="flex items-center justify-between text-brand-muted">
              <span>Delivery Fee ({order.area})</span>
              <span className="font-medium text-brand-navy">{formatPKR(order.deliveryFee)}</span>
            </div>
            {order.discount > 0 && (
              <div className="flex items-center justify-between text-status-success-text">
                <span>Discount / Promo</span>
                <span className="font-semibold">-{formatPKR(order.discount)}</span>
              </div>
            )}
            <div className="pt-2 border-t border-brand-border flex items-center justify-between text-sm font-bold text-brand-navy">
              <span>Grand Total</span>
              <span className="text-base text-brand-primary">{formatPKR(order.total)}</span>
            </div>
            <div className="flex items-center justify-between pt-1 text-[11px] text-brand-muted">
              <span>Payment Method:</span>
              <span className="font-semibold uppercase tracking-wider text-brand-slate">
                {order.paymentMethod} • <StatusBadge status={order.paymentStatus} />
              </span>
            </div>
          </div>
        </div>

        {/* Drawer Action Footer */}
        <div className="p-4 border-t border-brand-border bg-white sticky bottom-0 flex items-center gap-2.5">
          {nextAction && (
            <Button
              className="flex-1 font-bold h-11"
              onClick={() => {
                updateStatus({ id: order.id, status: nextAction.next });
                closeOrderDetail();
              }}
            >
              <CheckCircle2 className="w-4 h-4 mr-2" />
              {nextAction.label}
            </Button>
          )}

          {order.status !== 'cancelled' && order.status !== 'completed' && (
            <Button
              variant="outline"
              className="text-status-danger border-status-danger/30 hover:bg-status-danger-bg hover:text-status-danger h-11"
              onClick={() => {
                updateStatus({ id: order.id, status: 'cancelled' });
                closeOrderDetail();
              }}
            >
              <XCircle className="w-4 h-4 mr-1" />
              Cancel
            </Button>
          )}
        </div>
      </SheetContent>
    </Sheet>
  );
}
