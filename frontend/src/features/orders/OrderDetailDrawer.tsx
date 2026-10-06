import { useState, useEffect } from 'react';
import { useNavigate } from 'react-router-dom';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { useUIStore } from '../../store/ui.store';
import { useWorkspaceStore } from '../../store/workspace.store';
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
import { OrderStatusBadge, PaymentStatusBadge } from '../../components/shared/StatusBadge';
import { formatPKR, timeAgo, cn } from '../../lib/utils';
import {
  Clock,
  MapPin,
  CheckCircle2,
  XCircle,
  MessageSquare,
  AlertCircle,
  Eye,
  ImageIcon,
  FileText,
  ShieldCheck,
  CreditCard,
  Download,
  Utensils,
  Store,
  Truck,
  Globe,
  RotateCcw,
  AlertTriangle,
} from 'lucide-react';
import { getOrderActions, isTerminalStatus } from './orderActionPolicy';

export function OrderDetailDrawer() {
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const { orderDetailOpen, selectedOrderId, closeOrderDetail } = useUIStore();
  const currentUser = useWorkspaceStore((state) => state.currentUser);
  const userRole = currentUser?.role || 'owner';

  const {
    orders,
    confirmOrderAsync,
    unconfirmOrderAsync,
    startPreparingAsync,
    markReadyAsync,
    completeOrderAsync,
    cancelOrderAsync,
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
  const [cancelReason, setCancelReason] = useState('');
  const [unconfirmModalOpen, setUnconfirmModalOpen] = useState(false);
  const [unconfirmReason, setUnconfirmReason] = useState('Manual unconfirm by staff');
  const [confirmModalOpen, setConfirmModalOpen] = useState(false);
  const [isActionPending, setIsActionPending] = useState(false);

  const [receiptBlobUrl, setReceiptBlobUrl] = useState<string | null>(null);
  const [receiptLoading, setReceiptLoading] = useState(false);
  const [receiptError, setReceiptError] = useState(false);

  // Authoritative fresh order detail fetch on drawer open
  const { data: freshOrder } = useQuery({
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

  const hasReceipt = Boolean(order.paymentReceiptPath);
  const isPdfReceipt = Boolean(order.paymentReceiptPath?.toLowerCase().endsWith('.pdf'));
  const isReceiptRelevant = order.paymentMethod !== 'cod' && order.paymentMethod !== 'cash';

  const actions = getOrderActions(order, { role: userRole });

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

  const handleAction = async (key: string) => {
    try {
      setIsActionPending(true);
      switch (key) {
        case 'confirm':
          setConfirmModalOpen(true);
          break;
        case 'unconfirm':
          setUnconfirmModalOpen(true);
          break;
        case 'start_preparing':
          await startPreparingAsync(order.id);
          toast.success(`Order ${order.orderNumber} sent to preparation`);
          break;
        case 'mark_ready':
          await markReadyAsync(order.id);
          toast.success(`Order ${order.orderNumber} marked as ready`);
          break;
        case 'complete':
          await completeOrderAsync(order.id);
          toast.success(`Order ${order.orderNumber} completed`);
          break;
        case 'settle_cash':
          await settleCashPayment(order.id);
          toast.success(`Cash collected for order ${order.orderNumber}`);
          break;
        case 'verify_payment':
          await verifyPaymentAsync(order.id);
          toast.success(`Payment verified for order ${order.orderNumber}`);
          break;
        case 'reject_payment':
          setRejectModalOpen(true);
          break;
        case 'cancel':
          setCancelModalOpen(true);
          break;
      }
    } catch (err: any) {
      toast.error(err.message || 'Action failed');
    } finally {
      setIsActionPending(false);
    }
  };

  const handleConfirmOrder = async () => {
    try {
      setIsActionPending(true);
      await confirmOrderAsync(order.id);
      setConfirmModalOpen(false);
      toast.success(`Order ${order.orderNumber} confirmed`, {
        duration: 8000,
        action: userRole !== 'operator' ? {
          label: 'Undo',
          onClick: async () => {
            try {
              await unconfirmOrderAsync({ id: order.id, reason: 'Quick undo' });
              toast.success(`Order ${order.orderNumber} returned to New`);
            } catch (err: any) {
              toast.error(err.message || 'Failed to undo confirmation');
            }
          },
        } : undefined,
      });
    } catch (err: any) {
      toast.error(err.message || 'Failed to confirm order');
    } finally {
      setIsActionPending(false);
    }
  };

  const handleUnconfirmOrder = async () => {
    if (!unconfirmReason.trim()) {
      toast.error('Please specify a reason for undoing confirmation');
      return;
    }
    try {
      setIsActionPending(true);
      await unconfirmOrderAsync({ id: order.id, reason: unconfirmReason.trim() });
      setUnconfirmModalOpen(false);
      toast.success(`Order ${order.orderNumber} returned to New`);
    } catch (err: any) {
      toast.error(err.message || 'Failed to undo confirmation');
    } finally {
      setIsActionPending(false);
    }
  };

  const handleCancelOrder = async () => {
    if (!cancelReason.trim() || cancelReason.trim().length < 3) {
      toast.error('Cancellation reason must be at least 3 characters');
      return;
    }
    try {
      setIsActionPending(true);
      await cancelOrderAsync({ id: order.id, reason: cancelReason.trim() });
      setCancelModalOpen(false);
      toast.success(`Order ${order.orderNumber} cancelled`);
    } catch (err: any) {
      toast.error(err.message || 'Failed to cancel order');
    } finally {
      setIsActionPending(false);
    }
  };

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
                <OrderStatusBadge status={order.status} fulfillmentType={order.fulfillmentType} />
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
                {order.hasConversation && (
                  <button
                    onClick={() => {
                      closeOrderDetail();
                      navigate(`/inbox?customer=${order.customerId}&phone=${order.customerPhone}`);
                    }}
                    className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-emerald-50 text-[#16A34A] border border-emerald-200/60 text-xs font-semibold hover:bg-emerald-100 transition-colors"
                  >
                    <MessageSquare className="w-3.5 h-3.5" />
                    Open Chat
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
                <PaymentStatusBadge
                  status={order.paymentStatus}
                  isCod={order.paymentMethod === 'cod' || order.paymentMethod === 'cash'}
                  fulfillmentType={order.fulfillmentType}
                />
              </div>

              <div className={cn("grid gap-2 text-xs pt-1", isReceiptRelevant ? "grid-cols-2" : "grid-cols-1")}>
                <div>
                  <span className="text-slate-400 block text-[11px]">Payment Method</span>
                  <span className="font-semibold uppercase tracking-wider text-slate-900">
                    {order.fulfillmentType === 'dine_in' && (order.paymentMethod === 'cod' || order.paymentMethod === 'cash')
                      ? 'Pay at Table'
                      : order.fulfillmentType === 'pickup' && (order.paymentMethod === 'cod' || order.paymentMethod === 'cash')
                      ? 'Pay at Pickup'
                      : order.paymentMethod
                      ? order.paymentMethod.replace('_', ' ')
                      : 'Not set'}
                  </span>
                </div>
                {isReceiptRelevant && (
                  <div>
                    <span className="text-slate-400 block text-[11px]">Receipt Attached</span>
                    <span className="font-semibold text-slate-900">
                      {hasReceipt ? (isPdfReceipt ? 'PDF Document' : 'Image Proof') : 'No Receipt'}
                    </span>
                  </div>
                )}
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

              {/* Receipt Preview if Available */}
              {isReceiptRelevant && hasReceipt && (
                <div className="pt-2 border-t border-slate-100">
                  <span className="text-[11px] font-bold uppercase tracking-wider text-slate-400 block mb-2">
                    Customer Payment Proof
                  </span>
                  {receiptLoading ? (
                    <div className="p-4 rounded-xl border border-slate-200 bg-slate-50 text-xs text-slate-500 flex items-center justify-center gap-2">
                      <Clock className="w-4 h-4 animate-spin text-[#16A34A]" />
                      Loading receipt...
                    </div>
                  ) : receiptError ? (
                    <div className="p-3 rounded-xl border border-rose-200 bg-rose-50 text-xs text-rose-600">
                      Failed to load receipt proof.
                    </div>
                  ) : isPdfReceipt ? (
                    <div className="p-3 rounded-xl border border-slate-200 bg-slate-50 flex items-center justify-between">
                      <div className="flex items-center gap-2 text-xs font-semibold text-slate-700">
                        <FileText className="w-4 h-4 text-red-500" />
                        <span>PDF Payment Receipt</span>
                      </div>
                      {receiptBlobUrl && (
                        <a
                          href={receiptBlobUrl}
                          download={`order-${order.orderNumber}-receipt.pdf`}
                          className="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg bg-white border border-slate-200 text-xs font-medium text-slate-700 hover:bg-slate-50"
                        >
                          <Download className="w-3.5 h-3.5" />
                          Download
                        </a>
                      )}
                    </div>
                  ) : receiptBlobUrl ? (
                    <div className="relative group rounded-xl overflow-hidden border border-slate-200 bg-slate-50">
                      <img
                        src={receiptBlobUrl}
                        alt="Receipt"
                        className="w-full h-40 object-cover"
                      />
                      <div className="absolute inset-0 bg-black/40 opacity-0 group-hover:opacity-100 transition-opacity flex items-center justify-center gap-2">
                        <button
                          onClick={() => setLightboxOpen(true)}
                          className="px-3 py-1.5 rounded-lg bg-white text-slate-900 text-xs font-semibold flex items-center gap-1.5 shadow-md hover:bg-slate-100"
                        >
                          <Eye className="w-3.5 h-3.5" />
                          View Full
                        </button>
                      </div>
                    </div>
                  ) : null}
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
                        {item.specialInstructions && (
                          <div className="mt-2 rounded-lg border border-amber-300 bg-amber-50 px-2.5 py-2 text-amber-950">
                            <p className="flex items-center gap-1 text-[10px] font-bold uppercase tracking-wide text-amber-800">
                              <AlertCircle className="h-3.5 w-3.5 shrink-0" />
                              Special instruction
                            </p>
                            <p className="mt-0.5 text-xs font-semibold leading-snug">{item.specialInstructions}</p>
                          </div>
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

            {/* Cancellation info if cancelled */}
            {order.status === 'cancelled' && (
              <div className="p-4 rounded-2xl border border-rose-200 bg-rose-50/50 space-y-1.5 text-xs">
                <div className="flex items-center gap-1.5 font-bold text-rose-800">
                  <XCircle className="w-4 h-4 text-rose-600" />
                  Order Cancelled
                </div>
                <p className="text-rose-700">
                  Reason: <strong>{order.cancellationReason || 'No reason specified'}</strong>
                </p>
                {order.cancelledAt && (
                  <p className="text-slate-400 text-[11px]">
                    Cancelled {timeAgo(order.cancelledAt)}
                  </p>
                )}
              </div>
            )}
          </div>

          {/* Drawer Action Footer */}
          <div className="p-4 border-t border-slate-100 bg-white sticky bottom-0 flex flex-wrap items-center gap-2.5">
            {actions.primaryAction && (
              <Button
                className="flex-1 font-semibold h-11 rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white shadow-xs disabled:opacity-50"
                disabled={actions.primaryAction.disabled || isActionPending}
                title={actions.primaryAction.disabledReason}
                onClick={() => handleAction(actions.primaryAction!.key)}
              >
                <CheckCircle2 className="w-4 h-4 mr-2" />
                {actions.primaryAction.label}
              </Button>
            )}

            {actions.secondaryActions.map((sec) => (
              <Button
                key={sec.key}
                variant="outline"
                disabled={sec.disabled || isActionPending}
                title={sec.disabledReason}
                onClick={() => handleAction(sec.key)}
                className="h-11 rounded-xl font-semibold border-slate-200 hover:bg-slate-50 text-slate-700"
              >
                {sec.key === 'unconfirm' && <RotateCcw className="w-4 h-4 mr-1.5" />}
                {sec.key === 'settle_cash' && <CreditCard className="w-4 h-4 mr-1.5" />}
                {sec.label}
              </Button>
            ))}

            {actions.dangerActions.map((dang) => (
              <Button
                key={dang.key}
                variant="outline"
                disabled={dang.disabled || isActionPending}
                title={dang.disabledReason}
                onClick={() => handleAction(dang.key)}
                className="text-rose-600 border-rose-200 hover:bg-rose-50 hover:text-rose-700 h-11 rounded-xl font-semibold"
              >
                <XCircle className="w-4 h-4 mr-1" />
                {dang.label}
              </Button>
            ))}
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

      {/* Confirm Order Modal */}
      <Dialog open={confirmModalOpen} onOpenChange={setConfirmModalOpen}>
        <DialogContent className="max-w-md p-6 rounded-2xl">
          <DialogHeader>
            <DialogTitle className="text-base font-bold text-slate-900">Confirm Order {order.orderNumber}</DialogTitle>
            <DialogDescription className="text-xs text-slate-500 mt-1">
              Confirm order for <strong>{order.customerName || 'Walk-in'}</strong> ({formatPKR(order.total)}).
              This acknowledges receipt and sends the order into active kitchen workflow.
            </DialogDescription>
          </DialogHeader>

          <DialogFooter className="gap-2 sm:gap-0 pt-4 border-t border-slate-100">
            <Button
              variant="outline"
              size="sm"
              onClick={() => setConfirmModalOpen(false)}
              className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 font-semibold h-10 px-4 text-xs"
            >
              Back
            </Button>
            <Button
              size="sm"
              disabled={isActionPending}
              onClick={handleConfirmOrder}
              className="rounded-xl font-semibold h-10 px-4 text-xs bg-[#16A34A] hover:bg-[#15803D] text-white"
            >
              {isActionPending ? 'Confirming...' : 'Yes, Confirm Order'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Undo Confirmation Reason Modal */}
      <Dialog open={unconfirmModalOpen} onOpenChange={setUnconfirmModalOpen}>
        <DialogContent className="max-w-md p-6 rounded-2xl">
          <DialogHeader>
            <DialogTitle className="text-base font-bold text-slate-900">Undo Confirmation</DialogTitle>
            <DialogDescription className="text-xs text-slate-500 mt-1">
              Return order <strong>{order.orderNumber}</strong> to New state. This is allowed only before kitchen preparation begins.
            </DialogDescription>
          </DialogHeader>

          <div className="space-y-2 my-2">
            <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
              Reason for Undo <span className="text-rose-500">*</span>
            </label>
            <textarea
              value={unconfirmReason}
              onChange={(e) => setUnconfirmReason(e.target.value)}
              placeholder="e.g. Accidental confirmation or customer called immediately to edit items."
              rows={3}
              className="w-full text-xs p-3.5 rounded-xl border border-slate-200 focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] outline-none resize-none"
            />
          </div>

          <DialogFooter className="gap-2 sm:gap-0 pt-2 border-t border-slate-100">
            <Button
              variant="outline"
              size="sm"
              onClick={() => setUnconfirmModalOpen(false)}
              disabled={isActionPending}
              className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 font-semibold h-10 px-4 text-xs"
            >
              Cancel
            </Button>
            <Button
              size="sm"
              disabled={!unconfirmReason.trim() || isActionPending}
              onClick={handleUnconfirmOrder}
              className="rounded-xl font-semibold h-10 px-4 text-xs bg-amber-600 hover:bg-amber-700 text-white"
            >
              {isActionPending ? 'Undoing...' : 'Confirm Undo'}
            </Button>
          </DialogFooter>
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

      {/* Terminal Cancellation Confirmation Modal with Mandatory Reason */}
      <Dialog open={cancelModalOpen} onOpenChange={setCancelModalOpen}>
        <DialogContent className="max-w-md p-6 rounded-2xl">
          <DialogHeader>
            <DialogTitle className="text-base font-bold text-slate-900">Cancel Order {order.orderNumber}</DialogTitle>
            <DialogDescription className="text-xs text-slate-500 mt-1">
              Cancelling an order is permanent and cannot be undone. Please state why this order is being cancelled.
            </DialogDescription>
          </DialogHeader>

          {order.paymentStatus === 'paid' && (
            <div className="p-3.5 rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-xs flex items-start gap-2.5 my-2">
              <AlertTriangle className="w-5 h-5 text-amber-600 shrink-0 mt-0.5" />
              <div>
                <strong className="block font-semibold">Payment Notice</strong>
                This order is marked as paid. Cancelling it does not automatically refund the customer. You must process any refund manually.
              </div>
            </div>
          )}

          <div className="space-y-2 my-2">
            <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
              Cancellation Reason <span className="text-rose-500">*</span>
            </label>
            <textarea
              value={cancelReason}
              onChange={(e) => setCancelReason(e.target.value)}
              placeholder="e.g. Customer cancelled order, out of stock ingredients, or kitchen closing."
              rows={3}
              className="w-full text-xs p-3.5 rounded-xl border border-slate-200 focus:border-rose-500 focus:ring-1 focus:ring-rose-500 outline-none resize-none"
            />
          </div>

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
              disabled={!cancelReason.trim() || cancelReason.trim().length < 3 || isActionPending}
              onClick={handleCancelOrder}
              className="rounded-xl font-semibold h-10 px-4 text-xs bg-rose-600 hover:bg-rose-700 text-white"
            >
              {isActionPending ? 'Cancelling...' : 'Confirm Cancellation'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  );
}
