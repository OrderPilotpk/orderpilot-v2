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
    confirmed: { label: 'Confirmed', bg: 'bg-emerald-50', text: 'text-[#16A34A]', border: 'border-emerald-200/60' },
    processing: { label: 'Processing', bg: 'bg-amber-50', text: 'text-amber-700', border: 'border-amber-200' },
    shipped: { label: 'Shipped', bg: 'bg-indigo-50', text: 'text-indigo-700', border: 'border-indigo-200' },
    delivered: { label: 'Delivered', bg: 'bg-slate-100', text: 'text-slate-700', border: 'border-slate-200' },
    cancelled: { label: 'Cancelled', bg: 'bg-rose-50', text: 'text-rose-700', border: 'border-rose-200' },
  };

  const currentBadge = statusBadges[order.status] || statusBadges.new;

  return (
    <Sheet open={orderDetailOpen} onOpenChange={(open) => !open && closeOrderDetail()}>
      <SheetContent side="right" className="overflow-y-auto w-full sm:max-w-lg p-0">
        {/* Drawer Header */}
        <div className="p-6 border-b border-slate-200/80 bg-slate-50/70">
          <div className="flex items-center justify-between pr-6 mb-2">
            <div className="flex items-center gap-2.5">
              <span className="text-xl font-bold text-slate-900">
                {order.orderNumber}
              </span>
              <span className={`text-xs font-semibold px-2.5 py-0.5 rounded-full border ${currentBadge.bg} ${currentBadge.text} ${currentBadge.border}`}>
                {currentBadge.label}
              </span>
            </div>
          </div>
          <div className="flex items-center gap-3 text-xs text-slate-500">
            <span className="flex items-center gap-1">
              <Clock className="w-3.5 h-3.5" />
              {timeAgo(order.createdAt)}
            </span>
            <span>•</span>
            <span className="text-[#16A34A] font-semibold flex items-center gap-1">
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
          <div className="p-6 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-3">
            <div className="flex items-center justify-between">
              <span className="text-[11px] font-bold uppercase tracking-wider text-slate-400 flex items-center gap-1.5">
                <User className="w-3.5 h-3.5 text-[#16A34A]" />
                Customer Details
              </span>
              <button
                onClick={() => {
                  closeOrderDetail();
                  navigate(`/inbox?phone=${order.customerPhone}`);
                }}
                className="text-xs font-semibold text-[#16A34A] hover:underline flex items-center gap-1"
              >
                <MessageSquare className="w-3 h-3" />
                Chat on WhatsApp
              </button>
            </div>
            <div>
              <p className="text-sm font-bold text-slate-900">
                {order.customerName}
              </p>
              <p className="text-xs text-slate-500 mt-0.5 flex items-center gap-1">
                <Phone className="w-3 h-3 text-slate-400" />
                {order.customerPhone}
              </p>
              {order.customerEmail && (
                <p className="text-xs text-slate-500 mt-0.5 flex items-center gap-1">
                  <Mail className="w-3 h-3 text-slate-400" />
                  {order.customerEmail}
                </p>
              )}
            </div>

            {/* Delivery Address */}
            <div className="pt-2 border-t border-slate-100 flex items-start gap-2 text-xs">
              <MapPin className="w-3.5 h-3.5 text-[#16A34A] shrink-0 mt-0.5" />
              <div>
                <span className="font-semibold text-slate-900">{order.area}, {order.city}</span>
                <p className="text-slate-500 mt-0.5">{order.deliveryAddress}</p>
              </div>
            </div>
          </div>

          {/* Fulfillment & Payment Meta */}
          <div className="grid grid-cols-2 gap-3">
            <div className="p-4 rounded-xl border border-slate-200/80 bg-white space-y-1">
              <span className="text-[10px] font-bold uppercase tracking-wider text-slate-400 flex items-center gap-1">
                <CreditCard className="w-3 h-3 text-[#16A34A]" />
                Payment Method
              </span>
              <p className="text-xs font-bold text-slate-900 uppercase">{order.paymentMethod}</p>
              <div className="flex items-center gap-1.5 pt-0.5">
                <span
                  className={`text-[10px] font-semibold px-2 py-0.5 rounded-full ${
                    order.paymentStatus === 'paid'
                      ? 'bg-emerald-50 text-[#16A34A] border border-emerald-200/60'
                      : 'bg-amber-50 text-amber-700 border border-amber-200'
                  }`}
                >
                  {order.paymentStatus === 'paid' ? 'Paid' : 'Pending Payment'}
                </span>
                {order.paymentStatus === 'pending' && (
                  <button
                    onClick={() => updateOrderPaymentStatus({ id: order.id, status: 'paid' })}
                    className="text-[10px] text-[#16A34A] hover:underline font-semibold"
                  >
                    Mark Paid
                  </button>
                )}
              </div>
            </div>

            <div className="p-4 rounded-xl border border-slate-200/80 bg-white space-y-1">
              <span className="text-[10px] font-bold uppercase tracking-wider text-slate-400 flex items-center gap-1">
                <Truck className="w-3 h-3 text-[#16A34A]" />
                Fulfillment
              </span>
              <p className="text-xs font-bold text-slate-900 capitalize">{order.fulfillmentType}</p>
              <span className="text-[10px] text-slate-500 block">Doorstep Dispatch</span>
            </div>
          </div>

          {/* Ordered Products with Variants */}
          <div className="space-y-3">
            <span className="text-xs font-bold uppercase tracking-wider text-slate-500 flex items-center gap-1.5">
              <Package className="w-3.5 h-3.5 text-[#16A34A]" />
              Products Ordered ({order.items.reduce((acc, i) => acc + i.quantity, 0)})
            </span>
            <div className="divide-y divide-slate-100 border border-slate-200/80 rounded-2xl bg-white overflow-hidden shadow-[0_1px_3px_rgba(0,0,0,0.02)]">
              {order.items.map((item) => (
                <div key={item.id} className="p-4 flex items-start justify-between gap-3">
                  <div className="space-y-1">
                    <div className="flex items-center gap-2">
                      <span className="w-5 h-5 rounded-md bg-emerald-50 text-[#16A34A] border border-emerald-200/60 font-bold text-xs flex items-center justify-center shrink-0">
                        {item.quantity}×
                      </span>
                      <p className="font-semibold text-xs text-slate-900">
                        {item.name}
                      </p>
                    </div>
                    {item.variant && (
                      <span className="inline-block text-[11px] font-medium text-slate-600 bg-slate-100 px-2 py-0.5 rounded-md ml-7">
                        {item.variant}
                      </span>
                    )}
                    {item.sku && (
                      <p className="text-[10px] text-slate-400 font-mono ml-7">SKU: {item.sku}</p>
                    )}
                  </div>
                  <div className="text-right shrink-0">
                    <span className="font-bold text-xs text-slate-900 block">
                      {formatPKR(item.price * item.quantity)}
                    </span>
                    {item.quantity > 1 && (
                      <span className="text-[10px] text-slate-400 block">
                        {formatPKR(item.price)} each
                      </span>
                    )}
                  </div>
                </div>
              ))}
            </div>
          </div>

          {/* Financial Breakdown */}
          <div className="p-4 rounded-xl border border-slate-200/80 bg-slate-50/80 space-y-2 text-xs">
            <div className="flex justify-between text-slate-500">
              <span>Subtotal</span>
              <span className="text-slate-900 font-medium">{formatPKR(order.subtotal)}</span>
            </div>
            <div className="flex justify-between text-slate-500">
              <span>Delivery Charge</span>
              <span className="text-slate-900 font-medium">{order.deliveryFee ? formatPKR(order.deliveryFee) : 'Free'}</span>
            </div>
            {order.discount > 0 && (
              <div className="flex justify-between text-[#16A34A] font-medium">
                <span>Discount / Promo</span>
                <span>-{formatPKR(order.discount)}</span>
              </div>
            )}
            <div className="pt-2 border-t border-slate-200 flex justify-between font-bold text-sm text-slate-900">
              <span>Total Bill</span>
              <span>{formatPKR(order.total)}</span>
            </div>
          </div>

          {/* Customer Notes */}
          {order.notes && (
            <div className="p-4 rounded-xl border border-amber-200 bg-amber-50/60 space-y-1">
              <span className="text-[10px] font-bold uppercase tracking-wider text-amber-900 flex items-center gap-1">
                <FileText className="w-3 h-3 text-amber-700" />
                Customer Notes
              </span>
              <p className="text-xs text-amber-950 italic">"{order.notes}"</p>
            </div>
          )}

          {/* Action Lifecycle Buttons */}
          <div className="space-y-2 pt-2 border-t border-slate-100">
            {nextAction && (
              <Button
                className="w-full font-bold gap-2 py-2.5 h-11 text-sm rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white shadow-xs"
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
                className="w-full text-xs h-10 rounded-xl text-rose-600 hover:bg-rose-50 border-rose-200"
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
