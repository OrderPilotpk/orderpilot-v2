import { useState, useEffect } from 'react';
import { useNavigate } from 'react-router-dom';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useUIStore } from '../../store/ui.store';
import { useOrders } from '../../hooks/useOrders';
import { ordersApi } from '../../api/orders.api';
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
  FileText,
  ShieldCheck,
  CreditCard,
  Download,
  Utensils,
  Store,
  Truck,
  Globe,
} from 'lucide-react';
import { OrderStatus } from '../../types';

export function OrderDetailDrawer() {
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const { orderDetailOpen, selectedOrderId, closeOrderDetail } = useUIStore();
  const {
    orders,
    updateStatus,
    verifyPaymentAsync,
    isVerifyingPayment,
    settleCashPayment,
    isSettlingCash,
    rejectPaymentAsync,
    isRejectingPayment,
  } = useOrders();

  const [lightboxOpen, setLightboxOpen] = useState(false);
  const [rejectModalOpen, setRejectModalOpen] = useState(false);
  const [rejectReason, setRejectReason] = useState('');
  const [cancelModalOpen, setCancelModalOpen] = useState(false);
  const [receiptBlobUrl, setReceiptBlobUrl] = useState<string | null>(null);
  const [receiptLoading, setReceiptLoading] = useState(false);
  const [receiptError, setReceiptError] = useState(false);

  // Authoritative fresh order detail fetch on drawer open
  const { data: freshOrder, isLoading: isFreshLoading } = useQuery({
    queryKey: ['order', selectedOrderId],
    queryFn: () => (selectedOrderId ? ordersApi.getOrderById(selectedOrderId) : undefined),
    enabled: orderDetailOpen && Boolean(selectedOrderId),
  });

  const cachedOrder = orders.find((o) => o.id === selectedOrderId);
  const order = freshOrder || cachedOrder;

  // Authenticated receipt blob fetch and object URL management
  useEffect(() => {
    let active = true;
    let urlToRevoke: string | null = null;

    if (order?.id && order?.paymentReceiptPath) {
      setReceiptLoading(true);
      setReceiptError(false);
      ordersApi.getReceiptBlob(order.id)
        .then(({ blob }) => {
          if (!active) return;
          const objectUrl = URL.createObjectURL(blob);
          urlToRevoke = objectUrl;
          setReceiptBlobUrl(objectUrl);
        })
        .catch(() => {
          if (!active) return;
          setReceiptError(true);
        })
        .finally(() => {
          if (!active) return;
          setReceiptLoading(false);
        });
    } else {
      setReceiptBlobUrl(null);
    }

    return () => {
      active = false;
      if (urlToRevoke) {
        URL.revokeObjectURL(urlToRevoke);
      }
    };
  }, [order?.id, order?.paymentReceiptPath]);

  if (!order) return null;

  const nextStatusMap: Partial<Record<OrderStatus, { next: OrderStatus; label: string }>> = {
    new: { next: 'confirmed', label: 'Confirm Order' },
    confirmed: { next: 'preparing', label: 'Send to Kitchen' },
    preparing: { next: 'ready', label: 'Mark Ready' },
    ready: { next: 'completed', label: 'Mark as Completed' },
  };

  const nextAction = nextStatusMap[order.status];
  const hasReceipt = Boolean(order.paymentReceiptPath);
  const isPdfReceipt = Boolean(order.paymentReceiptPath?.toLowerCase().endsWith('.pdf'));

  // Check if status advancement is gated by payment
  const isPaymentPending =
    order.paymentStatus === 'awaiting_receipt' || order.paymentStatus === 'verification_pending';
  const isStatusAdvancementBlocked =
    isPaymentPending && ['new', 'confirmed', 'preparing', 'ready'].includes(order.status);
  const isDineInCashOrder =
    order.fulfillmentType === 'dine_in' &&
    (order.paymentMethod === 'cod' || order.paymentMethod === 'cash');
  const canMarkCashPaid = isDineInCashOrder && order.paymentStatus !== 'paid' && order.status !== 'cancelled';

  const getSourceIconAndLabel = () => {
    switch (order.source) {
      case 'qr_menu':
        return { icon: <Utensils className="w-3.5 h-3.5" />, label: 'QR Menu' };
      case 'manual':
        return { icon: <Store className="w-3.5 h-3.5" />, label: 'Manual Order' };
      case 'web':
        return { icon: <Globe className="w-3.5 h-3.5" />, label: 'Web Storefront' };
      case 'whatsapp':
      default:
        return { icon: <MessageSquare className="w-3.5 h-3.5" />, label: 'WhatsApp' };
    }
  };

  const sourceInfo = getSourceIconAndLabel();

  return (
    <>
      <Sheet open={orderDetailOpen} onOpenChange={(open) => !open && closeOrderDetail()}>
        <SheetContent side="right" className="overflow-y-auto w-full sm:max-w-lg p-0">
          {/* Drawer Header */}
          <div className="p-6 border-b border-slate-100 bg-slate-50/50">
            <div className="flex items-center justify-between pr-6 mb-2">
              <div className="flex items-center gap-2.5">
                <span className="text-xl font-bold text-slate-900">
                  {order.orderNumber}
                </span>
                <StatusBadge status={order.status} />
              </div>
            </div>
            <div className="flex items-center gap-3 text-xs text-slate-500">
              <span className="flex items-center gap-1">
                <Clock className="w-3.5 h-3.5" />
                {timeAgo(order.createdAt)}
              </span>
              <span>•</span>
              <span className="text-slate-700 font-semibold flex items-center gap-1">
                {sourceInfo.icon}
                {sourceInfo.label}
              </span>
            </div>
          </div>

          <div className="p-6 space-y-6">
            {/* Customer Info Card */}
            <div className="p-5 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-3.5">
              <div className="flex items-center justify-between">
                <div>
                  <h4 className="font-bold text-sm text-slate-900">
                    {order.customerName || 'Walk-in / Guest Customer'}
                  </h4>
                  <p className="text-xs text-slate-500 mt-0.5">
                    {order.customerPhone || 'No phone provided'}
                  </p>
                </div>
                {order.customerPhone && (
                  <button
                    onClick={() => {
                      closeOrderDetail();
                      navigate(`/inbox?customer=${order.customerId}&phone=${order.customerPhone}`);
                    }}
                    className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-emerald-50 text-[#16A34A] border border-emerald-200/60 text-xs font-semibold hover:bg-emerald-100 transition-colors"
                  >
                    <MessageSquare className="w-3.5 h-3.5" />
                    WhatsApp
                  </button>
                )}
              </div>

              {/* Fulfillment Details */}
              <div className="flex items-start gap-2 pt-3 border-t border-slate-100 text-xs text-slate-600">
                {order.fulfillmentType === 'dine_in' ? (
                  <>
                    <Utensils className="w-4 h-4 text-emerald-600 shrink-0 mt-0.5" />
                    <div>
                      <span className="font-semibold text-slate-900 block mb-0.5">
                        Dine-In Service
                      </span>
                      <span className="text-slate-500">
                        Table Number: <strong>{order.tableNumber || 'Unassigned'}</strong>
                      </span>
                    </div>
                  </>
                ) : order.fulfillmentType === 'pickup' ? (
                  <>
                    <Store className="w-4 h-4 text-indigo-600 shrink-0 mt-0.5" />
                    <div>
                      <span className="font-semibold text-slate-900 block mb-0.5">
                        Takeaway / Pickup Order
                      </span>
                      <span className="text-slate-500">Customer will collect from restaurant counter</span>
                    </div>
                  </>
                ) : (
                  <>
                    <MapPin className="w-4 h-4 text-slate-400 shrink-0 mt-0.5" />
                    <div>
                      <span className="font-semibold text-slate-900 block mb-0.5">
                        Delivery Area: {order.area || 'Standard'}
                      </span>
                      <span className="text-slate-500 leading-relaxed">
                        {order.deliveryAddress || 'No address specified'}
                      </span>
                    </div>
                  </>
                )}
              </div>

              {order.notes && (
                <div className="p-3 rounded-xl bg-amber-50 border border-amber-200/80 text-xs text-amber-800 flex items-start gap-2">
                  <AlertCircle className="w-4 h-4 shrink-0 mt-0.5 text-amber-600" />
                  <span><strong>Special Note:</strong> {order.notes}</span>
                </div>
              )}
            </div>

            {/* Payment & Verification Section */}
            <div className="p-5 rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] space-y-3.5">
              <div className="flex items-center justify-between">
                <h4 className="text-[11px] font-bold uppercase tracking-wider text-slate-500 flex items-center gap-1.5">
                  <CreditCard className="w-3.5 h-3.5 text-[#16A34A]" />
                  Payment Details
                </h4>
                <StatusBadge status={order.paymentStatus} />
              </div>

              <div className="grid grid-cols-2 gap-2 text-xs pt-1">
                <div>
                  <span className="text-slate-400 block text-[11px]">Payment Method</span>
                  <span className="font-semibold uppercase tracking-wider text-slate-900">
                    {order.paymentMethod ? order.paymentMethod.replace('_', ' ') : 'Not set'}
                  </span>
                </div>
                <div>
                  <span className="text-slate-400 block text-[11px]">Receipt Attached</span>
                  <span className="font-semibold text-slate-900">
                    {hasReceipt ? (isPdfReceipt ? 'PDF Document' : 'Image Proof') : 'No Receipt'}
                  </span>
                </div>
              </div>

              {order.paymentRejectionReason && (
                <div className="p-3 rounded-xl bg-rose-50 border border-rose-200 text-xs text-rose-800">
                  <div className="flex items-center gap-1.5 font-bold mb-0.5 text-rose-900">
                    <XCircle className="w-3.5 h-3.5 text-rose-600" />
                    Payment Rejection Reason
                  </div>
                  <p>{order.paymentRejectionReason}</p>
                </div>
              )}

              {/* Receipt Preview Thumbnail / PDF Action */}
              {hasReceipt && order.paymentReceiptPath && (
                <div className="pt-3 border-t border-slate-100">
                  <span className="text-xs font-semibold text-slate-900 block mb-2">
                    Payment Receipt Proof
                  </span>
                  <div className="flex items-center gap-3">
                    {isPdfReceipt ? (
                      <div className="w-16 h-16 rounded-xl border border-slate-200 bg-rose-50 flex items-center justify-center shrink-0 text-rose-600">
                        <FileText className="w-8 h-8" />
                      </div>
                    ) : (
                      <div
                        onClick={() => {
                          if (receiptBlobUrl) setLightboxOpen(true);
                        }}
                        className="relative group cursor-pointer w-20 h-20 rounded-xl border border-slate-200 overflow-hidden bg-slate-100 flex items-center justify-center shrink-0 hover:border-[#16A34A] transition-all shadow-xs"
                        title={receiptBlobUrl ? "Click to enlarge" : "Loading receipt..."}
                      >
                        {receiptLoading ? (
                          <div className="w-4 h-4 border-2 border-[#16A34A] border-t-transparent rounded-full animate-spin" />
                        ) : receiptError ? (
                          <span className="text-[10px] text-rose-500 font-medium text-center px-1">Failed to load</span>
                        ) : receiptBlobUrl ? (
                          <>
                            <img
                              src={receiptBlobUrl}
                              alt="Payment Receipt"
                              className="w-full h-full object-cover group-hover:scale-105 transition-transform"
                            />
                            <div className="absolute inset-0 bg-slate-900/40 opacity-0 group-hover:opacity-100 transition-opacity flex items-center justify-center text-white">
                              <Eye className="w-4 h-4" />
                            </div>
                          </>
                        ) : (
                          <ImageIcon className="w-6 h-6 text-slate-400" />
                        )}
                      </div>
                    )}

                    <div className="space-y-1.5">
                      <p className="text-xs font-medium text-slate-600 flex items-center gap-1">
                        {isPdfReceipt ? <FileText className="w-3.5 h-3.5 text-rose-500" /> : <ImageIcon className="w-3.5 h-3.5 text-slate-400" />}
                        {isPdfReceipt ? 'PDF Receipt Document' : 'Uploaded Receipt Image'}
                      </p>
                      {isPdfReceipt ? (
                        receiptBlobUrl ? (
                          <a
                            href={receiptBlobUrl}
                            download={`receipt-${order.orderNumber}.pdf`}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="inline-flex items-center gap-1 h-8 text-xs px-3 rounded-xl border border-slate-200 text-slate-700 bg-white hover:bg-slate-50 font-semibold"
                          >
                            <Download className="w-3.5 h-3.5 mr-1" />
                            View / Download PDF
                          </a>
                        ) : receiptLoading ? (
                          <span className="text-xs text-slate-400">Loading document...</span>
                        ) : (
                          <span className="text-xs text-rose-500">Failed to load PDF</span>
                        )
                      ) : (
                        <Button
                          type="button"
                          variant="outline"
                          size="sm"
                          disabled={!receiptBlobUrl || receiptLoading}
                          className="h-8 text-xs px-3 rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 font-semibold"
                          onClick={() => setLightboxOpen(true)}
                        >
                          <Eye className="w-3.5 h-3.5 mr-1" />
                          Preview Full Receipt
                        </Button>
                      )}
                    </div>
                  </div>
                </div>
              )}

              {/* Informational Banner for Awaiting Receipt */}
              {order.paymentStatus === 'awaiting_receipt' && (
                <div className="pt-3 border-t border-slate-100">
                  <div className="p-3 rounded-xl bg-amber-50 border border-amber-200 text-xs text-amber-800 flex items-center gap-2">
                    <Clock className="w-3.5 h-3.5 text-amber-600 shrink-0" />
                    <span>Waiting for customer payment receipt. Order advancement is gated.</span>
                  </div>
                </div>
              )}

              {/* Operator Verification Actions - Only for verification_pending */}
              {order.paymentStatus === 'verification_pending' && (
                <div className="pt-3.5 border-t border-slate-100 flex items-center gap-2.5">
                  <Button
                    className="flex-1 bg-[#16A34A] hover:bg-[#15803D] text-white font-semibold h-10 text-xs rounded-xl shadow-xs"
                    disabled={isVerifyingPayment || isRejectingPayment}
                    onClick={async () => {
                      await verifyPaymentAsync(order.id);
                      queryClient.invalidateQueries({ queryKey: ['order', order.id] });
                    }}
                  >
                    <ShieldCheck className="w-4 h-4 mr-1.5" />
                    {isVerifyingPayment ? 'Verifying...' : 'Verify Payment'}
                  </Button>

                  <Button
                    variant="outline"
                    className="text-rose-600 border-rose-200 hover:bg-rose-50 hover:text-rose-700 h-10 text-xs font-semibold rounded-xl"
                    disabled={isVerifyingPayment || isRejectingPayment}
                    onClick={() => {
                      setRejectReason('');
                      setRejectModalOpen(true);
                    }}
                  >
                    <XCircle className="w-4 h-4 mr-1.5" />
                    Reject Payment
                  </Button>
                </div>
              )}

              {canMarkCashPaid && (
                <div className="pt-3.5 border-t border-slate-100">
                  <Button
                    className="w-full bg-[#16A34A] hover:bg-[#15803D] text-white font-semibold h-10 text-xs rounded-xl shadow-xs"
                    disabled={isSettlingCash}
                    onClick={async () => {
                      await settleCashPayment(order.id);
                      queryClient.invalidateQueries({ queryKey: ['order', order.id] });
                    }}
                  >
                    <CreditCard className="w-4 h-4 mr-1.5" />
                    {isSettlingCash ? 'Saving...' : 'Mark Paid / Cash Collected'}
                  </Button>
                </div>
              )}
            </div>

            {/* Items Breakdown */}
            <div>
              <h4 className="text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-2.5">
                Order Items ({order.items.reduce((sum, i) => sum + i.quantity, 0)})
              </h4>
              <div className="border border-slate-200/80 rounded-2xl divide-y divide-slate-100 bg-white overflow-hidden shadow-[0_1px_3px_rgba(0,0,0,0.02)]">
                {order.items.map((item) => (
                  <div key={item.id} className="p-4 flex items-start justify-between gap-3 text-sm">
                    <div className="flex items-start gap-3">
                      <span className="w-6 h-6 rounded-lg bg-slate-100 border border-slate-200 flex items-center justify-center font-bold text-xs text-slate-900 shrink-0">
                        {item.quantity}×
                      </span>
                      <div>
                        <p className="font-semibold text-slate-900 leading-tight">
                          {item.name}
                        </p>
                        {item.variant && (
                          <p className="text-xs text-slate-500 mt-0.5">
                            Variant: {item.variant}
                          </p>
                        )}
                        {item.addOns && item.addOns.length > 0 && (
                          <p className="text-xs text-slate-500 mt-0.5">
                            Add-ons: {item.addOns.map((a) => a.name).join(', ')}
                          </p>
                        )}
                        {item.dealComponents && item.dealComponents.length > 0 && (
                          <div className="mt-1 text-xs text-slate-500">
                            {item.dealComponents.map((component, index) => (
                              <p key={`${component.item_name ?? 'component'}-${index}`}>
                                + {component.quantity}× {component.item_name ?? 'Included item'}
                                {component.variant_name ? ` (${component.variant_name})` : ''}
                              </p>
                            ))}
                          </div>
                        )}
                        {item.specialInstructions && (
                          <p className="text-xs text-slate-500 italic mt-0.5">
                            Note: {item.specialInstructions}
                          </p>
                        )}
                      </div>
                    </div>
                    <span className="font-semibold text-slate-900 shrink-0">
                      {formatPKR(item.price * item.quantity)}
                    </span>
                  </div>
                ))}
              </div>
            </div>

            {/* Financial Totals */}
            <div className="p-5 rounded-2xl border border-slate-200/80 bg-white space-y-2.5 text-xs shadow-[0_1px_3px_rgba(0,0,0,0.02)]">
              <div className="flex items-center justify-between text-slate-500">
                <span>Subtotal</span>
                <span className="font-medium text-slate-900">{formatPKR(order.subtotal)}</span>
              </div>
              {order.fulfillmentType === 'delivery' && (
                <div className="flex items-center justify-between text-slate-500">
                  <span>Delivery Fee ({order.area || 'Standard'})</span>
                  <span className="font-medium text-slate-900">{formatPKR(order.deliveryFee)}</span>
                </div>
              )}
              {order.discount > 0 && (
                <div className="flex items-center justify-between text-[#16A34A]">
                  <span>Discount / Promo</span>
                  <span className="font-semibold">-{formatPKR(order.discount)}</span>
                </div>
              )}
              <div className="pt-2.5 border-t border-slate-100 flex items-center justify-between text-sm font-bold text-slate-900">
                <span>Grand Total</span>
                <span className="text-base text-[#16A34A]">{formatPKR(order.total)}</span>
              </div>
            </div>
          </div>

          {/* Drawer Action Footer */}
          <div className="p-4 border-t border-slate-100 bg-white sticky bottom-0 flex items-center gap-2.5">
            {nextAction && (
              <Button
                className="flex-1 font-semibold h-11 rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white shadow-xs disabled:opacity-50"
                disabled={isStatusAdvancementBlocked}
                title={isStatusAdvancementBlocked ? 'Payment verification required before order can be advanced.' : undefined}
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
                className="text-rose-600 border-rose-200 hover:bg-rose-50 hover:text-rose-700 h-11 rounded-xl font-semibold"
                onClick={() => setCancelModalOpen(true)}
              >
                <XCircle className="w-4 h-4 mr-1" />
                Cancel
              </Button>
            )}
          </div>
        </SheetContent>
      </Sheet>

      {/* Lightbox Dialog for Image Receipt */}
      <Dialog open={lightboxOpen} onOpenChange={setLightboxOpen}>
        <DialogContent className="max-w-2xl p-4 overflow-hidden rounded-2xl">
          <DialogHeader>
            <DialogTitle className="text-base flex items-center justify-between pr-6 font-bold text-slate-900">
              <span>Payment Receipt Proof — {order.orderNumber}</span>
            </DialogTitle>
          </DialogHeader>
          <div className="mt-2 max-h-[75vh] overflow-auto flex items-center justify-center bg-slate-50 rounded-xl border border-slate-200/80 p-2">
            {hasReceipt && !isPdfReceipt && receiptBlobUrl && (
              <img
                src={receiptBlobUrl}
                alt="Payment Receipt"
                className="max-h-[70vh] w-auto object-contain rounded-lg shadow-xs"
              />
            )}
          </div>
        </DialogContent>
      </Dialog>

      {/* Rejection Reason Modal */}
      <Dialog open={rejectModalOpen} onOpenChange={setRejectModalOpen}>
        <DialogContent className="max-w-md p-6 rounded-2xl">
          <DialogHeader>
            <DialogTitle className="text-base font-bold text-slate-900">Reject Payment</DialogTitle>
            <DialogDescription className="text-xs text-slate-500 mt-1">
              Provide a reason for rejecting payment for order {order.orderNumber}.
            </DialogDescription>
          </DialogHeader>

          <div className="space-y-2 my-2">
            <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
              Rejection Reason <span className="text-rose-500">*</span>
            </label>
            <textarea
              value={rejectReason}
              onChange={(e) => setRejectReason(e.target.value)}
              placeholder="e.g. Transaction ID not found in bank statement, blurry receipt image, or invalid amount."
              rows={3}
              className="w-full text-xs p-3.5 rounded-xl border border-slate-200 focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] outline-none resize-none"
            />
          </div>

          <DialogFooter className="gap-2 sm:gap-0 pt-2 border-t border-slate-100">
            <Button
              variant="outline"
              size="sm"
              onClick={() => setRejectModalOpen(false)}
              disabled={isRejectingPayment}
              className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 font-semibold h-10 px-4 text-xs"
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
                queryClient.invalidateQueries({ queryKey: ['order', order.id] });
                setRejectModalOpen(false);
              }}
              className="rounded-xl font-semibold h-10 px-4 text-xs"
            >
              {isRejectingPayment ? 'Rejecting...' : 'Confirm Rejection'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Terminal Cancellation Confirmation Modal (Fix 21) */}
      <Dialog open={cancelModalOpen} onOpenChange={setCancelModalOpen}>
        <DialogContent className="max-w-md p-6 rounded-2xl">
          <DialogHeader>
            <DialogTitle className="text-base font-bold text-slate-900">Cancel Order {order.orderNumber}</DialogTitle>
            <DialogDescription className="text-xs text-slate-500 mt-1">
              Are you sure you want to cancel order <strong>{order.orderNumber}</strong>? This action is terminal and cannot be undone.
            </DialogDescription>
          </DialogHeader>

          <DialogFooter className="gap-2 sm:gap-0 pt-4 border-t border-slate-100">
            <Button
              variant="outline"
              size="sm"
              onClick={() => setCancelModalOpen(false)}
              className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 font-semibold h-10 px-4 text-xs"
            >
              Back
            </Button>
            <Button
              variant="destructive"
              size="sm"
              onClick={() => {
                updateStatus({ id: order.id, status: 'cancelled' });
                setCancelModalOpen(false);
                closeOrderDetail();
              }}
              className="rounded-xl font-semibold h-10 px-4 text-xs bg-rose-600 hover:bg-rose-700 text-white"
            >
              Confirm Cancellation
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  );
}
