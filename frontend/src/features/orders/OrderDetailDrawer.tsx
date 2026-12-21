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
  SheetDescription,
  SheetTitle,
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
import { StatusLabel } from './orderStatusUi';
import { ContactActions, OrderProgress, SendStatusButton, StatusHistory } from './OrderSheetParts';
import { paymentBadgeFor, type PaymentBadge } from './OrderBoardCard';
import { onlineMethodName, paymentStateNote } from './orderPresentation';
import { formatPKR, timeAgo, cn } from '../../lib/utils';
import {
  MessageSquare,
  Eye,
  FileText,
  Download,
  Utensils,
  Store,
  Globe,
  AlertTriangle,
} from 'lucide-react';
import { getOrderActions, isTerminalStatus } from './orderActionPolicy';

/** Colour only where it means something: paid is calm, waiting is warning, a problem is danger. */
const PAYMENT_TONE: Record<PaymentBadge['tone'], { text: string; dot: string }> = {
  green: { text: 'text-success', dot: 'bg-success' },
  amber: { text: 'text-warning', dot: 'bg-warning' },
  sky: { text: 'text-ink-muted', dot: 'bg-ink-subtle' },
  rose: { text: 'text-danger', dot: 'bg-danger' },
  slate: { text: 'text-ink-muted', dot: 'bg-ink-subtle' },
};

const stamp = (value?: string | null) => (value ? Date.parse(value) : NaN);

/** True when `a` is a later time than `b` (a missing or unreadable time is never later). */
export function isNewer(a?: string | null, b?: string | null): boolean {
  const left = stamp(a);
  const right = stamp(b);

  return !Number.isNaN(left) && (Number.isNaN(right) || left > right);
}

/**
 * The order to show: the full copy fetched for the drawer, unless the board's own list has a later one (then the later one, until the
 * fetch catches up). Two copies with the same time: the full one. The list carries no status history (only the order's own fetch
 * does), so a later listed copy keeps the history already fetched.
 */
export function newestOrder<T extends { updatedAt?: string | null; statusEvents?: unknown }>(fetched: T | undefined, listed: T | undefined): T | undefined {
  if (!fetched) return listed;
  if (!listed) return fetched;

  return isNewer(listed.updatedAt, fetched.updatedAt) ? { ...listed, statusEvents: listed.statusEvents ?? fetched.statusEvents } : fetched;
}

export function OrderDetailDrawer() {
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const { orderDetailOpen, selectedOrderId, closeOrderDetail } = useUIStore();
  const currentUser = useWorkspaceStore((state) => state.currentUser);
  const businessName = useWorkspaceStore((state) => state.currentWorkspace?.name) ?? '';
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
    // Reads the shared list without its own interval: the alert center polls it, and the open drawer polls its own order below.
  } = useOrders({ pollingInterval: false });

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
    // Never trust an earlier copy: ask again whenever the drawer opens, and every few seconds while it stays open (the board polls too).
    staleTime: 0,
    refetchOnMount: 'always',
    refetchInterval: orderDetailOpen ? 3000 : false,
  });

  const cachedOrder = orders.find((o) => o.id === selectedOrderId);
  const order = newestOrder(freshOrder, cachedOrder);

  // The board already knows something newer (a receipt arrived, a status moved): fetch the full order again straight away.
  const cachedStamp = cachedOrder?.updatedAt;
  useEffect(() => {
    if (!orderDetailOpen || !selectedOrderId || !cachedStamp) return;
    if (!freshOrder || isNewer(cachedStamp, freshOrder.updatedAt)) {
      void queryClient.invalidateQueries({ queryKey: ['order', selectedOrderId] });
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [cachedStamp, orderDetailOpen, selectedOrderId]);

  // Authenticated receipt blob fetch and object URL management
  useEffect(() => {
    let active = true;
    let urlToRevoke: string | null = null;

    if (order?.id && order?.hasPaymentReceipt) {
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
  }, [order?.id, order?.hasPaymentReceipt]);

  if (!order) return null;

  const hasReceipt = Boolean(order.hasPaymentReceipt);
  const isPdfReceipt = order.paymentReceiptKind === 'pdf';
  const isReceiptRelevant = order.paymentMethod !== 'cod' && order.paymentMethod !== 'cash';

  const actions = getOrderActions(order, { role: userRole });
  const payment = paymentBadgeFor(order);
  const paymentNote = paymentStateNote(order);
  const paymentTone = PAYMENT_TONE[payment.tone];

  const getSourceIconAndLabel = () => {
    switch (order.source) {
      case 'qr_menu':
        return { icon: <Utensils className="h-4 w-4" aria-hidden="true" />, label: 'QR menu' };
      case 'manual':
        return { icon: <Store className="h-4 w-4" aria-hidden="true" />, label: 'Entered by staff' };
      case 'web':
        return { icon: <Globe className="h-4 w-4" aria-hidden="true" />, label: 'Web store' };
      case 'whatsapp':
      default:
        return { icon: <MessageSquare className="h-4 w-4" aria-hidden="true" />, label: 'WhatsApp' };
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
        {/* A full-height sheet: the header and the action footer stay put, only the middle scrolls, so the primary action is always in reach. */}
        <SheetContent side="right" className="flex w-full flex-col gap-0 overflow-hidden p-0 sm:max-w-lg" data-testid="order-sheet">
          <div className="shrink-0 border-b border-line bg-paper px-4 pb-4 pt-4 pr-16 sm:px-6">
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
              <SheetTitle className="text-xl font-bold tabular-nums text-ink">{order.orderNumber}</SheetTitle>
              <StatusLabel status={order.status} fulfillmentType={order.fulfillmentType} />
            </div>
            <SheetDescription className="mt-1 flex flex-wrap items-center gap-x-2 text-sm text-ink-muted">
              <span>{timeAgo(order.createdAt)}</span>
              <span aria-hidden="true">·</span>
              <span className="inline-flex items-center gap-1">{sourceInfo.icon}{sourceInfo.label}</span>
            </SheetDescription>
            <div className="mt-4"><OrderProgress order={order} /></div>
          </div>

          <div className="flex-1 space-y-6 overflow-y-auto px-4 py-5 sm:px-6" data-testid="order-sheet-body">
            {/* Who and where */}
            <section aria-label="Customer" className="space-y-3">
              <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                  <h3 className="text-base font-semibold text-ink">{order.customerName || 'Walk-in customer'}</h3>
                  <p className="text-sm text-ink-muted">{order.customerPhone || 'No phone number'}</p>
                </div>
                {order.hasConversation && (
                  <Button
                    variant="outline"
                    className="shrink-0"
                    onClick={() => {
                      closeOrderDetail();
                      navigate(`/inbox?customer=${order.customerId}&phone=${order.customerPhone}`);
                    }}
                  >
                    <MessageSquare className="mr-2 h-4 w-4" aria-hidden="true" />Open chat
                  </Button>
                )}
              </div>

              <div className="rounded-xl border border-line bg-paper p-4 text-sm">
                {order.fulfillmentType === 'dine_in' ? (
                  <>
                    <p className="font-semibold text-ink">Dine-in</p>
                    <p className="text-ink-muted">Table {order.tableNumber || 'not assigned'}</p>
                  </>
                ) : order.fulfillmentType === 'pickup' ? (
                  <>
                    <p className="font-semibold text-ink">Pickup</p>
                    <p className="text-ink-muted">The customer collects it from your counter.</p>
                  </>
                ) : (
                  <>
                    <p className="font-semibold text-ink">Delivery · {order.area || 'Standard area'}</p>
                    <p className="leading-relaxed text-ink-muted">{order.deliveryAddress || 'No address was given.'}</p>
                  </>
                )}
              </div>

              <ContactActions phone={order.customerPhone} address={order.fulfillmentType === 'delivery' ? order.deliveryAddress : null} />
              <SendStatusButton order={order} businessName={businessName} />

              {order.notes && (
                <p className="rounded-lg border border-warning/30 bg-warning-soft p-3 text-sm text-ink">
                  <span className="font-semibold">Note from the customer: </span>{order.notes}
                </p>
              )}
            </section>

            {/* What was ordered */}
            <section aria-label="Items">
              <h3 className="mb-2 text-base font-semibold text-ink">Items ({order.items.reduce((sum, i) => sum + i.quantity, 0)})</h3>
              <ul className="divide-y divide-line rounded-xl border border-line bg-paper">
                {order.items.map((item) => (
                  <li key={item.id} className="flex items-start justify-between gap-3 p-4 text-sm">
                    <div className="flex min-w-0 items-start gap-3">
                      <span className="w-8 shrink-0 font-bold tabular-nums text-ink">{item.quantity}×</span>
                      <div className="min-w-0">
                        <p className="font-semibold leading-tight text-ink">{item.name}</p>
                        {item.variant && <p className="mt-0.5 text-ink-muted">{item.variant}</p>}
                        {item.addOns && item.addOns.length > 0 && <p className="mt-0.5 text-ink-muted">With {item.addOns.map((a) => a.name).join(', ')}</p>}
                        {item.specialInstructions && (
                          <p className="mt-2 rounded-lg border border-warning/30 bg-warning-soft px-3 py-2 text-ink">
                            <span className="font-semibold">Special instruction: </span>{item.specialInstructions}
                          </p>
                        )}
                      </div>
                    </div>
                    <span className="shrink-0 font-semibold tabular-nums text-ink">{formatPKR(item.price * item.quantity)}</span>
                  </li>
                ))}
              </ul>
              <dl className="mt-3 space-y-1.5 text-sm">
                <div className="flex items-center justify-between text-ink-muted"><dt>Subtotal</dt><dd className="tabular-nums text-ink">{formatPKR(order.subtotal)}</dd></div>
                {order.fulfillmentType === 'delivery' && (
                  <div className="flex items-center justify-between text-ink-muted"><dt>Delivery fee ({order.area || 'standard'})</dt><dd className="tabular-nums text-ink">{formatPKR(order.deliveryFee)}</dd></div>
                )}
                {order.discount > 0 && (
                  <div className="flex items-center justify-between text-ink-muted"><dt>Discount</dt><dd className="tabular-nums text-success">-{formatPKR(order.discount)}</dd></div>
                )}
                <div className="flex items-center justify-between border-t border-line pt-2 text-base font-bold text-ink"><dt>Total</dt><dd className="tabular-nums">{formatPKR(order.total)}</dd></div>
              </dl>
            </section>

            {/* Payment */}
            <section aria-label="Payment" className="space-y-3">
              <div className="flex items-baseline justify-between gap-3">
                <h3 className="text-base font-semibold text-ink">Payment</h3>
                <span className={cn('inline-flex items-center gap-1.5 text-sm font-medium', paymentTone.text)} data-testid="order-payment-status">
                  <span className={cn('h-2 w-2 rounded-full', paymentTone.dot)} aria-hidden="true" />{payment.label}
                </span>
              </div>
              <dl className="grid grid-cols-2 gap-3 text-sm">
                <div>
                  <dt className="text-ink-muted">Method</dt>
                  <dd className="font-semibold text-ink">
                    {order.fulfillmentType === 'dine_in' && (order.paymentMethod === 'cod' || order.paymentMethod === 'cash')
                      ? 'Pay at table'
                      : order.fulfillmentType === 'pickup' && (order.paymentMethod === 'cod' || order.paymentMethod === 'cash')
                      ? 'Pay at pickup'
                      : order.paymentMethod
                      ? onlineMethodName(order.paymentMethod)
                      : 'Not set'}
                  </dd>
                </div>
                {isReceiptRelevant && (
                  <div>
                    <dt className="text-ink-muted">Receipt</dt>
                    <dd className="font-semibold text-ink">{hasReceipt ? (isPdfReceipt ? 'PDF document' : 'Photo') : 'None yet'}</dd>
                  </div>
                )}
              </dl>

              {paymentNote && (
                <div className="rounded-lg border border-line bg-counter p-3 text-sm" role="status" data-testid="order-payment-note">
                  <p className="font-semibold text-ink">{paymentNote.title}</p>
                  <p className="mt-0.5 text-ink-muted">{paymentNote.detail}</p>
                </div>
              )}

              {order.paymentRejectionReason && (
                <p className="rounded-lg border border-danger/30 bg-danger-soft p-3 text-sm text-ink">
                  <span className="font-semibold text-danger">Payment rejected: </span>{order.paymentRejectionReason}
                </p>
              )}

              {isReceiptRelevant && hasReceipt && (
                <div>
                  {receiptLoading ? (
                    <p className="rounded-lg border border-line bg-counter p-4 text-center text-sm text-ink-muted" role="status">Loading the receipt…</p>
                  ) : receiptError ? (
                    <p className="rounded-lg border border-danger/30 bg-danger-soft p-3 text-sm text-danger" role="alert">The receipt could not be loaded. Close this order and open it again.</p>
                  ) : isPdfReceipt ? (
                    <div className="flex items-center justify-between gap-3 rounded-lg border border-line bg-counter p-3">
                      <span className="flex items-center gap-2 text-sm font-semibold text-ink"><FileText className="h-4 w-4 text-ink-muted" aria-hidden="true" />PDF receipt</span>
                      {receiptBlobUrl && (
                        <a href={receiptBlobUrl} download={`order-${order.orderNumber}-receipt.pdf`} className="inline-flex min-h-11 items-center gap-1.5 rounded-lg border border-line-strong bg-paper px-3 text-sm font-semibold text-ink hover:bg-counter">
                          <Download className="h-4 w-4" aria-hidden="true" />Download
                        </a>
                      )}
                    </div>
                  ) : receiptBlobUrl ? (
                    <button type="button" onClick={() => setLightboxOpen(true)} className="group relative block w-full overflow-hidden rounded-lg border border-line bg-counter" aria-label="View the receipt in full">
                      <img src={receiptBlobUrl} alt="Payment receipt" className="h-44 w-full object-cover" />
                      <span className="absolute bottom-2 right-2 inline-flex min-h-9 items-center gap-1.5 rounded-lg bg-paper px-3 text-sm font-semibold text-ink shadow-raised"><Eye className="h-4 w-4" aria-hidden="true" />View full</span>
                    </button>
                  ) : null}
                </div>
              )}
            </section>

            <StatusHistory events={order.statusEvents ?? []} />

            {order.status === 'cancelled' && (
              <section aria-label="Cancellation" className="rounded-xl border border-danger/30 bg-danger-soft p-4 text-sm">
                <p className="font-semibold text-danger">This order was cancelled</p>
                <p className="mt-1 text-ink">Reason: {order.cancellationReason || 'none given'}</p>
                {order.cancelledAt && <p className="mt-1 text-xs text-ink-muted">{timeAgo(order.cancelledAt)}</p>}
              </section>
            )}
          </div>

          {/* The actions stay pinned under the scrolling part, above the phone's home bar. */}
          <div className="flex shrink-0 flex-wrap items-center gap-2 border-t border-line bg-paper px-4 pt-3 sm:px-6" style={{ paddingBottom: 'max(0.75rem, env(safe-area-inset-bottom))' }} data-testid="order-sheet-actions">
            {actions.primaryAction && (
              <Button
                className="min-w-40 flex-1"
                disabled={actions.primaryAction.disabled || isActionPending}
                title={actions.primaryAction.disabledReason}
                onClick={() => handleAction(actions.primaryAction!.key)}
                data-testid="order-primary-action"
              >
                {actions.primaryAction.label}
              </Button>
            )}
            {actions.primaryAction?.disabled && actions.primaryAction.disabledReason && (
              <p className="basis-full text-sm text-ink-muted" role="status">{actions.primaryAction.disabledReason}</p>
            )}

            {actions.secondaryActions.map((sec) => (
              <Button key={sec.key} variant="outline" disabled={sec.disabled || isActionPending} title={sec.disabledReason} onClick={() => handleAction(sec.key)}>
                {sec.label}
              </Button>
            ))}

            {actions.dangerActions.map((dang) => (
              <Button key={dang.key} variant="outline" disabled={dang.disabled || isActionPending} title={dang.disabledReason} onClick={() => handleAction(dang.key)} className="border-danger/40 text-danger hover:bg-danger-soft">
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
            <DialogTitle className="flex items-center justify-between pr-6 text-lg font-semibold text-ink">
              <span>Payment Receipt Proof — {order.orderNumber}</span>
            </DialogTitle>
          </DialogHeader>
          <div className="mt-2 max-h-[75vh] overflow-auto flex items-center justify-center bg-counter rounded-xl border border-line p-2">
            {hasReceipt && !isPdfReceipt && receiptBlobUrl && (
              <img
                src={receiptBlobUrl}
                alt="Payment Receipt"
                className="max-h-[70vh] w-auto object-contain rounded-lg shadow-subtle"
              />
            )}
          </div>
        </DialogContent>
      </Dialog>

      {/* Confirm Order Modal */}
      <Dialog open={confirmModalOpen} onOpenChange={setConfirmModalOpen}>
        <DialogContent className="max-w-md p-6 rounded-2xl">
          <DialogHeader>
            <DialogTitle className="text-lg font-semibold text-ink">Confirm Order {order.orderNumber}</DialogTitle>
            <DialogDescription className="mt-1 text-sm text-ink-muted">
              Confirm order for <strong>{order.customerName || 'Walk-in'}</strong> ({formatPKR(order.total)}).
              This acknowledges receipt and sends the order into active kitchen workflow.
            </DialogDescription>
          </DialogHeader>

          <DialogFooter className="gap-2 sm:gap-0 pt-4">
            <Button
              variant="outline"
              size="sm"
              onClick={() => setConfirmModalOpen(false)}
            >
              Back
            </Button>
            <Button
              size="sm"
              disabled={isActionPending}
              onClick={handleConfirmOrder}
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
            <DialogTitle className="text-lg font-semibold text-ink">Undo Confirmation</DialogTitle>
            <DialogDescription className="mt-1 text-sm text-ink-muted">
              Return order <strong>{order.orderNumber}</strong> to New state. This is allowed only before kitchen preparation begins.
            </DialogDescription>
          </DialogHeader>

          <div className="space-y-2 my-2">
            <label className="block text-sm font-medium text-ink">
              Reason for Undo <span className="text-danger" aria-hidden="true">*</span>
            </label>
            <textarea
              value={unconfirmReason}
              onChange={(e) => setUnconfirmReason(e.target.value)}
              placeholder="e.g. Accidental confirmation or customer called immediately to edit items."
              rows={3}
              className="control min-h-24 resize-none py-2.5"
            />
          </div>

          <DialogFooter className="gap-2 sm:gap-0 pt-2">
            <Button
              variant="outline"
              size="sm"
              onClick={() => setUnconfirmModalOpen(false)}
              disabled={isActionPending}
            >
              Cancel
            </Button>
            <Button
              size="sm"
              disabled={!unconfirmReason.trim() || isActionPending}
              onClick={handleUnconfirmOrder}
              variant="default"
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
            <DialogTitle className="text-lg font-semibold text-ink">Reject Payment</DialogTitle>
            <DialogDescription className="mt-1 text-sm text-ink-muted">
              Provide a reason for rejecting payment for order {order.orderNumber}.
            </DialogDescription>
          </DialogHeader>

          <div className="space-y-2 my-2">
            <label className="block text-sm font-medium text-ink">
              Rejection Reason <span className="text-danger" aria-hidden="true">*</span>
            </label>
            <textarea
              value={rejectReason}
              onChange={(e) => setRejectReason(e.target.value)}
              placeholder="e.g. Transaction ID not found in bank statement, blurry receipt image, or invalid amount."
              rows={3}
              className="control min-h-24 resize-none py-2.5"
            />
          </div>

          <DialogFooter className="gap-2 sm:gap-0 pt-2">
            <Button
              variant="outline"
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
                queryClient.invalidateQueries({ queryKey: ['order', order.id] });
                setRejectModalOpen(false);
              }}
              className="rounded-lg font-semibold h-10 px-4 text-xs"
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
            <DialogTitle className="text-lg font-semibold text-ink">Cancel Order {order.orderNumber}</DialogTitle>
            <DialogDescription className="mt-1 text-sm text-ink-muted">
              Cancelling an order is permanent and cannot be undone. Please state why this order is being cancelled.
            </DialogDescription>
          </DialogHeader>

          {order.paymentStatus === 'paid' && (
            <div className="my-2 flex items-start gap-2.5 rounded-lg border border-warning/30 bg-warning-soft p-3 text-sm text-ink">
              <AlertTriangle className="mt-0.5 h-5 w-5 shrink-0 text-warning" />
              <div>
                <strong className="block font-semibold">Payment Notice</strong>
                This order is marked as paid. Cancelling it does not automatically refund the customer. You must process any refund manually.
              </div>
            </div>
          )}

          <div className="space-y-2 my-2">
            <label className="block text-sm font-medium text-ink">
              Reason for cancelling <span className="text-danger" aria-hidden="true">*</span>
            </label>
            <textarea
              value={cancelReason}
              onChange={(e) => setCancelReason(e.target.value)}
              placeholder="e.g. Customer cancelled order, out of stock ingredients, or kitchen closing."
              rows={3}
              className="control min-h-24 resize-none py-2.5"
            />
          </div>

          <DialogFooter className="gap-2 sm:gap-0 pt-4">
            <Button
              variant="outline"
              size="sm"
              onClick={() => setCancelModalOpen(false)}
            >
              Back
            </Button>
            <Button
              variant="destructive"
              size="sm"
              disabled={!cancelReason.trim() || cancelReason.trim().length < 3 || isActionPending}
              onClick={handleCancelOrder}
            >
              {isActionPending ? 'Cancelling...' : 'Confirm Cancellation'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  );
}
