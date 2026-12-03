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
  const statusBadges: Record<EcommerceOrderStatus, { label: string; bg: string; text: string; border: string }> = {
    new: { label: 'New Order', bg: 'bg-blue-50', text: 'text-blue-700', border: 'border-blue-200' },
    confirmed: { label: 'Confirmed', bg: 'bg-accent-soft', text: 'text-accent', border: 'border-accent/30' },
    processing: { label: 'Processing', bg: 'bg-warning-soft', text: 'text-warning', border: 'border-warning/30' },
    shipped: { label: 'Shipped', bg: 'bg-indigo-50', text: 'text-indigo-700', border: 'border-indigo-200' },
    delivered: { label: 'Delivered', bg: 'bg-counter', text: 'text-ink', border: 'border-line' },
    cancelled: { label: 'Cancelled', bg: 'bg-danger-soft', text: 'text-danger', border: 'border-danger/30' },
  };

  const currentBadge = statusBadges[order.status] || statusBadges.new;

  return (
    <Sheet open={orderDetailOpen} onOpenChange={(open) => !open && closeOrderDetail()}>
      <SheetContent side="right" className="overflow-y-auto w-full sm:max-w-lg p-0">
        {/* Drawer Header */}
        <div className="p-6 border-b border-line bg-counter">
          <div className="flex items-center justify-between pr-6 mb-2">
            <div className="flex items-center gap-2.5">
              <span className="text-xl font-bold text-ink">
                {order.orderNumber}
              </span>
              <span className={`text-xs font-semibold px-2.5 py-0.5 rounded-full border ${currentBadge.bg} ${currentBadge.text} ${currentBadge.border}`}>
                {currentBadge.label}
              </span>
            </div>
          </div>
          <div className="flex items-center gap-3 text-xs text-ink-muted">
            <span className="flex items-center gap-1">
              <Clock className="w-3.5 h-3.5" />
              {timeAgo(order.createdAt)}
            </span>
            <span>•</span>
            <span className="text-accent font-semibold flex items-center gap-1">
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
          <div className="p-6 rounded-2xl border border-line bg-paper shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-3">
            <div className="flex items-center justify-between">
              <span className="text-[11px] font-bold uppercase tracking-wider text-ink-subtle flex items-center gap-1.5">
                <User className="w-3.5 h-3.5 text-accent" />
                Customer Details
              </span>
              <button
                onClick={() => {
                  closeOrderDetail();
                  navigate(`/inbox?phone=${order.customerPhone}`);
                }}
                className="text-xs font-semibold text-accent hover:underline flex items-center gap-1"
              >
                <MessageSquare className="w-3 h-3" />
                Chat on WhatsApp
              </button>
            </div>
            <div>
              <p className="text-sm font-bold text-ink">
                {order.customerName}
              </p>
              <p className="text-xs text-ink-muted mt-0.5 flex items-center gap-1">
                <Phone className="w-3 h-3 text-ink-subtle" />
                {order.customerPhone}
              </p>
              {order.customerEmail && (
                <p className="text-xs text-ink-muted mt-0.5 flex items-center gap-1">
                  <Mail className="w-3 h-3 text-ink-subtle" />
                  {order.customerEmail}
                </p>
              )}
            </div>

            {/* Delivery Address */}
            <div className="pt-2 border-t border-line flex items-start gap-2 text-xs">
              <MapPin className="w-3.5 h-3.5 text-accent shrink-0 mt-0.5" />
              <div>
                <span className="font-semibold text-ink">{order.area}, {order.city}</span>
                <p className="text-ink-muted mt-0.5">{order.deliveryAddress}</p>
              </div>
            </div>
          </div>

          {/* Fulfillment & Payment Meta */}
          <div className="grid grid-cols-2 gap-3">
            <div className="p-4 rounded-xl border border-line bg-paper space-y-1">
              <span className="text-[10px] font-bold uppercase tracking-wider text-ink-subtle flex items-center gap-1">
                <CreditCard className="w-3 h-3 text-accent" />
                Payment Method
              </span>
              <p className="text-xs font-bold text-ink uppercase">{order.paymentMethod}</p>
              <div className="flex items-center gap-1.5 pt-0.5">
                <span
                  className={`text-[10px] font-semibold px-2 py-0.5 rounded-full ${
                    order.paymentStatus === 'paid'
                      ? 'bg-accent-soft text-accent border border-accent/30'
                      : 'bg-warning-soft text-warning border border-warning/30'
                  }`}
                >
                  {order.paymentStatus === 'paid' ? 'Paid' : 'Pending Payment'}
                </span>
                {order.paymentStatus === 'pending' && (
                  <button
                    onClick={() => updateOrderPaymentStatus({ id: order.id, status: 'paid' })}
                    className="text-[10px] text-accent hover:underline font-semibold"
                  >
                    Mark Paid
                  </button>
                )}
              </div>
            </div>

            <div className="p-4 rounded-xl border border-line bg-paper space-y-1">
              <span className="text-[10px] font-bold uppercase tracking-wider text-ink-subtle flex items-center gap-1">
                <Truck className="w-3 h-3 text-accent" />
                Fulfillment
              </span>
              <p className="text-xs font-bold text-ink capitalize">{order.fulfillmentType}</p>
              <span className="text-[10px] text-ink-muted block">Doorstep Dispatch</span>
            </div>
          </div>

          {/* Ordered Products with Variants */}
          <div className="space-y-3">
            <span className="text-xs font-bold uppercase tracking-wider text-ink-muted flex items-center gap-1.5">
              <Package className="w-3.5 h-3.5 text-accent" />
              Products Ordered ({order.items.reduce((acc, i) => acc + i.quantity, 0)})
            </span>
            <div className="divide-y divide-line border border-line rounded-2xl bg-paper overflow-hidden shadow-[0_1px_3px_rgba(0,0,0,0.02)]">
              {order.items.map((item) => (
                <div key={item.id} className="p-4 flex items-start justify-between gap-3">
                  <div className="space-y-1">
                    <div className="flex items-center gap-2">
                      <span className="w-5 h-5 rounded-md bg-accent-soft text-accent border border-accent/30 font-bold text-xs flex items-center justify-center shrink-0">
                        {item.quantity}×
                      </span>
                      <p className="font-semibold text-xs text-ink">
                        {item.name}
                      </p>
                    </div>
                    {item.variant && (
                      <span className="inline-block text-[11px] font-medium text-ink-muted bg-counter px-2 py-0.5 rounded-md ml-7">
                        {item.variant}
                      </span>
                    )}
                    {item.sku && (
                      <p className="text-[10px] text-ink-subtle font-mono ml-7">SKU: {item.sku}</p>
                    )}
                  </div>
                  <div className="text-right shrink-0">
                    <span className="font-bold text-xs text-ink block">
                      {formatPKR(item.price * item.quantity)}
                    </span>
                    {item.quantity > 1 && (
                      <span className="text-[10px] text-ink-subtle block">
                        {formatPKR(item.price)} each
                      </span>
                    )}
                  </div>
                </div>
              ))}
            </div>
          </div>

          {/* Financial Breakdown */}
          <div className="p-4 rounded-xl border border-line bg-counter space-y-2 text-xs">
            <div className="flex justify-between text-ink-muted">
              <span>Subtotal</span>
              <span className="text-ink font-medium">{formatPKR(order.subtotal)}</span>
            </div>
            <div className="flex justify-between text-ink-muted">
              <span>Delivery Charge</span>
              <span className="text-ink font-medium">{order.deliveryFee ? formatPKR(order.deliveryFee) : 'Free'}</span>
            </div>
            {order.discount > 0 && (
              <div className="flex justify-between text-accent font-medium">
                <span>Discount / Promo</span>
                <span>-{formatPKR(order.discount)}</span>
              </div>
            )}
            <div className="pt-2 border-t border-line flex justify-between font-bold text-sm text-ink">
              <span>Total Bill</span>
              <span>{formatPKR(order.total)}</span>
            </div>
          </div>

          {/* Customer Notes */}
          {order.notes && (
            <div className="p-4 rounded-xl border border-warning/30 bg-warning-soft/60 space-y-1">
              <span className="text-[10px] font-bold uppercase tracking-wider text-warning flex items-center gap-1">
                <FileText className="w-3 h-3 text-warning" />
                Customer Notes
              </span>
              <p className="text-xs text-amber-950 italic">"{order.notes}"</p>
            </div>
          )}

          {/* Action Lifecycle Buttons */}
          <div className="space-y-2 pt-2 border-t border-line">
            {nextAction && (
              <Button
                className="w-full font-bold gap-2 py-2.5 h-11 text-sm rounded-lg bg-accent hover:bg-accent-strong text-white shadow-subtle"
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
                className="w-full text-xs h-10 rounded-lg text-danger hover:bg-danger-soft border-danger/30"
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
