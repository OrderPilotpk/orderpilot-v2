import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { useUIStore } from '../../store/ui.store';
import { useOrders } from '../../hooks/useOrders';
import {
  Sheet,
  SheetContent,
} from '../../components/ui/sheet';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogDescription,
  DialogFooter,
} from '../../components/ui/dialog';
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
  Eye,
  Image as ImageIcon,
  ShieldCheck,
  CreditCard,
} from 'lucide-react';
import { OrderStatus } from '../../types';

function getReceiptUrl(path: string | null | undefined): string {
  if (!path) return '';
  if (path.startsWith('http://') || path.startsWith('https://') || path.startsWith('data:')) {
    return path;
  }
  const cleanPath = path.startsWith('/') ? path : `/${path}`;
  if (cleanPath.startsWith('/storage/')) {
    return cleanPath;
  }
  return `/storage/${path.replace(/^\/+/, '')}`;
}

export function OrderDetailDrawer() {
  const navigate = useNavigate();
  const { orderDetailOpen, selectedOrderId, closeOrderDetail } = useUIStore();
  const {
    orders,
    updateStatus,
    verifyPaymentAsync,
    isVerifyingPayment,
    rejectPaymentAsync,
    isRejectingPayment,
  } = useOrders();

  const [lightboxOpen, setLightboxOpen] = useState(false);
  const [rejectModalOpen, setRejectModalOpen] = useState(false);
  const [rejectReason, setRejectReason] = useState('');

  const order = orders.find((o) => o.id === selectedOrderId);

  if (!order) return null;

  const nextStatusMap: Partial<Record<OrderStatus, { next: OrderStatus; label: string }>> = {
    new: { next: 'confirmed', label: 'Confirm Order' },
    confirmed: { next: 'preparing', label: 'Send to Kitchen' },
    preparing: { next: 'ready', label: 'Mark Ready for Pickup' },
    ready: { next: 'completed', label: 'Mark as Completed' },
  };

  const nextAction = nextStatusMap[order.status];
  const hasReceipt = Boolean(order.paymentReceiptPath);

  return (
    <>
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

            {/* Payment & Verification Section */}
            <div className="p-4 rounded-xl border border-brand-border bg-white space-y-3">
              <div className="flex items-center justify-between">
                <h4 className="text-xs font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1.5">
                  <CreditCard className="w-3.5 h-3.5" />
                  Payment Details
                </h4>
                <StatusBadge status={order.paymentStatus} />
              </div>

              <div className="grid grid-cols-2 gap-2 text-xs pt-1">
                <div>
                  <span className="text-brand-muted block text-[11px]">Payment Method</span>
                  <span className="font-semibold uppercase tracking-wider text-brand-navy">
                    {order.paymentMethod?.replace('_', ' ')}
                  </span>
                </div>
                <div>
                  <span className="text-brand-muted block text-[11px]">Receipt Attached</span>
                  <span className="font-semibold text-brand-navy">
                    {hasReceipt ? 'Yes (Available)' : 'No Receipt'}
                  </span>
                </div>
              </div>

              {order.paymentRejectionReason && (
                <div className="p-2.5 rounded-lg bg-rose-50 border border-rose-200 text-xs text-rose-800">
                  <div className="flex items-center gap-1.5 font-bold mb-0.5 text-rose-900">
                    <XCircle className="w-3.5 h-3.5 text-rose-600" />
                    Payment Rejection Reason
                  </div>
                  <p>{order.paymentRejectionReason}</p>
                </div>
              )}

              {/* Receipt Preview Thumbnail */}
              {hasReceipt && order.paymentReceiptPath && (
                <div className="pt-2 border-t border-brand-border/60">
                  <span className="text-xs font-semibold text-brand-navy block mb-2">
                    Payment Receipt Proof
                  </span>
                  <div className="flex items-center gap-3">
                    <div
                      onClick={() => setLightboxOpen(true)}
                      className="relative group cursor-pointer w-20 h-20 rounded-lg border border-brand-border overflow-hidden bg-slate-100 flex items-center justify-center shrink-0 hover:border-brand-primary transition-all shadow-subtle"
                      title="Click to enlarge"
                    >
                      <img
                        src={getReceiptUrl(order.paymentReceiptPath)}
                        alt="Payment Receipt"
                        className="w-full h-full object-cover group-hover:scale-105 transition-transform"
                        onError={(e) => {
                          (e.target as HTMLElement).style.display = 'none';
                        }}
                      />
                      <div className="absolute inset-0 bg-brand-navy/40 opacity-0 group-hover:opacity-100 transition-opacity flex items-center justify-center text-white">
                        <Eye className="w-4 h-4" />
                      </div>
                    </div>

                    <div className="space-y-1.5">
                      <p className="text-xs font-medium text-brand-slate flex items-center gap-1">
                        <ImageIcon className="w-3.5 h-3.5 text-brand-muted" />
                        Uploaded Receipt Image
                      </p>
                      <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        className="h-7 text-xs px-2.5"
                        onClick={() => setLightboxOpen(true)}
                      >
                        <Eye className="w-3.5 h-3.5 mr-1" />
                        Preview Full Receipt
                      </Button>
                    </div>
                  </div>
                </div>
              )}

              {/* Informational Banner for Awaiting Receipt */}
              {order.paymentStatus === 'awaiting_receipt' && (
                <div className="pt-2 border-t border-brand-border/60">
                  <div className="p-2.5 rounded-lg bg-slate-50 border border-slate-200 text-xs text-slate-700 flex items-center gap-2">
                    <Clock className="w-3.5 h-3.5 text-slate-500 shrink-0" />
                    <span>Waiting for customer payment receipt.</span>
                  </div>
                </div>
              )}

              {/* Operator Verification Actions - Only for verification_pending */}
              {order.paymentStatus === 'verification_pending' && (
                <div className="pt-3 border-t border-brand-border/60 flex items-center gap-2">
                  <Button
                    className="flex-1 bg-emerald-600 hover:bg-emerald-700 text-white font-bold h-9 text-xs shadow-sm"
                    disabled={isVerifyingPayment || isRejectingPayment}
                    onClick={async () => {
                      await verifyPaymentAsync(order.id);
                    }}
                  >
                    <ShieldCheck className="w-3.5 h-3.5 mr-1.5" />
                    {isVerifyingPayment ? 'Verifying...' : 'Verify Payment'}
                  </Button>

                  <Button
                    variant="outline"
                    className="text-rose-600 border-rose-200 hover:bg-rose-50 hover:text-rose-700 h-9 text-xs font-semibold"
                    disabled={isVerifyingPayment || isRejectingPayment}
                    onClick={() => {
                      setRejectReason('');
                      setRejectModalOpen(true);
                    }}
                  >
                    <XCircle className="w-3.5 h-3.5 mr-1.5" />
                    Reject Payment
                  </Button>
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

            {/* Financial Totals */}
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

      {/* Lightbox Dialog for Receipt */}
      <Dialog open={lightboxOpen} onOpenChange={setLightboxOpen}>
        <DialogContent className="max-w-2xl p-4 overflow-hidden">
          <DialogHeader>
            <DialogTitle className="text-base flex items-center justify-between pr-6">
              <span>Payment Receipt Proof — {order.orderNumber}</span>
            </DialogTitle>
          </DialogHeader>
          <div className="mt-2 max-h-[75vh] overflow-auto flex items-center justify-center bg-slate-900/5 rounded-xl border border-brand-border p-2">
            {hasReceipt && order.paymentReceiptPath && (
              <img
                src={getReceiptUrl(order.paymentReceiptPath)}
                alt="Payment Receipt"
                className="max-h-[70vh] w-auto object-contain rounded-lg shadow-subtle"
              />
            )}
          </div>
        </DialogContent>
      </Dialog>

      {/* Rejection Reason Modal */}
      <Dialog open={rejectModalOpen} onOpenChange={setRejectModalOpen}>
        <DialogContent className="max-w-md">
          <DialogHeader>
            <DialogTitle className="text-base">Reject Payment</DialogTitle>
            <DialogDescription className="text-xs">
              Provide a reason for rejecting payment for order {order.orderNumber}.
            </DialogDescription>
          </DialogHeader>

          <div className="space-y-2 my-2">
            <label className="text-xs font-semibold text-brand-navy block">
              Rejection Reason <span className="text-rose-500">*</span>
            </label>
            <textarea
              value={rejectReason}
              onChange={(e) => setRejectReason(e.target.value)}
              placeholder="e.g. Transaction ID not found in bank statement, blurry receipt image, or invalid amount."
              rows={3}
              className="w-full text-xs p-3 rounded-lg border border-brand-border focus:border-brand-primary focus:ring-1 focus:ring-brand-primary focus:outline-none resize-none"
            />
          </div>

          <DialogFooter className="gap-2 sm:gap-0">
            <Button
              variant="ghost"
              size="sm"
              onClick={() => setRejectModalOpen(false)}
              disabled={isRejectingPayment}
            >
              Cancel
            </Button>
            <Button
              variant="destructive"
              size="sm"
              disabled={!rejectReason.trim() || isRejectingPayment}
              onClick={async () => {
                if (!rejectReason.trim()) return;
                await rejectPaymentAsync({ id: order.id, reason: rejectReason.trim() });
                setRejectModalOpen(false);
              }}
            >
              {isRejectingPayment ? 'Rejecting...' : 'Confirm Rejection'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  );
}

