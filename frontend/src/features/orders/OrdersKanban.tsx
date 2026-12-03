import { useState, useRef, useEffect } from 'react';
import { toast } from 'sonner';
import {
  DndContext,
  DragOverlay,
  useSensor,
  useSensors,
  PointerSensor,
  DragStartEvent,
  DragEndEvent,
  useDroppable,
} from '@dnd-kit/core';
import { useSortable } from '@dnd-kit/sortable';
import { CSS } from '@dnd-kit/utilities';
import { Order, OrderStatus } from '../../types';
import { useOrders } from '../../hooks/useOrders';
import { useUIStore } from '../../store/ui.store';
import { useDateFilterStore } from '../../store/dateFilter.store';
import { useWorkspaceStore } from '../../store/workspace.store';
import { formatPKR } from '../../lib/utils';
import { ChevronDown, ChevronUp, AlertTriangle } from 'lucide-react';
import { cn } from '../../lib/utils';
import { OrderBoardCard, type BoardCardActions } from './OrderBoardCard';
import { isPaymentHold, isTerminalStatus, nextBoardAction } from './orderActionPolicy';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogDescription,
  DialogFooter,
} from '../../components/ui/dialog';
import { Button } from '../../components/ui/button';
import { getQuickViewOrders, matchesOrderFilters, matchesOrderSearch, orderSourceLabel, type FulfillmentFilter, type PaymentQuickView, type OrderSourceFilter, type QuickView } from './orderPresentation';

const ALLOWED_STATUS_TRANSITIONS: Record<OrderStatus, OrderStatus[]> = {
  new: ['confirmed', 'cancelled'],
  pending: ['confirmed', 'cancelled'],
  confirmed: ['preparing', 'ready', 'cancelled'],
  preparing: ['ready', 'cancelled'],
  ready: ['completed', 'cancelled'],
  completed: [],
  cancelled: [],
};

export { orderSourceLabel } from './orderPresentation';

export interface ColumnConfig {
  id: string;
  title: string;
  shortTitle: string;
  description: string;
  dotColor: string;
  badgeBg: string;
  badgeText: string;
  badgeBorder: string;
  laneBg?: string;
  laneBorder?: string;
}

export const KANBAN_COLUMNS: ColumnConfig[] = [
  {
    id: 'new',
    title: 'New',
    shortTitle: 'New',
    description: 'Waiting for you to confirm',
    dotColor: 'bg-warning',
    badgeBg: 'bg-warning-soft',
    badgeText: 'text-warning',
    badgeBorder: 'border-warning/30',
  },
  {
    id: 'confirmed',
    title: 'Confirmed',
    shortTitle: 'Confirmed',
    description: 'Accepted and queued',
    dotColor: 'bg-ink-subtle',
    badgeBg: 'bg-counter',
    badgeText: 'text-ink',
    badgeBorder: 'border-line',
  },
  {
    id: 'preparing',
    title: 'Preparing',
    shortTitle: 'Preparing',
    description: 'Kitchen is preparing',
    dotColor: 'bg-ink-subtle',
    badgeBg: 'bg-counter',
    badgeText: 'text-ink',
    badgeBorder: 'border-line',
  },
  {
    id: 'ready',
    title: 'Ready',
    shortTitle: 'Ready',
    description: 'Ready to hand over',
    dotColor: 'bg-accent',
    badgeBg: 'bg-accent-soft',
    badgeText: 'text-accent-strong',
    badgeBorder: 'border-accent/30',
  },
  {
    id: 'completed',
    title: 'Completed',
    shortTitle: 'Completed',
    description: 'Order completed',
    dotColor: 'bg-success',
    badgeBg: 'bg-success-soft',
    badgeText: 'text-success',
    badgeBorder: 'border-success/30',
  },
];

export type AttentionFilter = PaymentQuickView;

export const ATTENTION_COLUMNS: Record<AttentionFilter, ColumnConfig> = {
  awaiting_receipt: {
    id: 'awaiting_receipt',
    title: 'Awaiting receipt',
    shortTitle: 'Awaiting receipt',
    description: 'Waiting for customer payment receipt',
    dotColor: 'bg-ink-subtle',
    badgeBg: 'bg-counter',
    badgeText: 'text-ink',
    badgeBorder: 'border-line',
  },
  verification_pending: {
    id: 'verification_pending',
    title: 'Payment verification',
    shortTitle: 'Payment verification',
    description: 'Payment proof requires review',
    dotColor: 'bg-warning',
    badgeBg: 'bg-warning-soft',
    badgeText: 'text-warning',
    badgeBorder: 'border-warning/30',
  },
  rejected: { id: 'rejected', title: 'Payment rejected', shortTitle: 'Payment rejected', description: 'Payment needs correction', dotColor: 'bg-danger', badgeBg: 'bg-danger-soft', badgeText: 'text-danger', badgeBorder: 'border-danger/30' },
  failed: { id: 'failed', title: 'Payment failed', shortTitle: 'Payment failed', description: 'Payment needs recovery', dotColor: 'bg-danger', badgeBg: 'bg-danger-soft', badgeText: 'text-danger', badgeBorder: 'border-danger/30' },
};

/** Orders waiting on a payment decision get their own lanes on the board, in front of the kitchen stages. */
export const PAYMENT_LANE_IDS = ['awaiting_receipt', 'verification_pending'] as const;
export type PaymentLaneId = (typeof PAYMENT_LANE_IDS)[number];
export const PAYMENT_LANES: ColumnConfig[] = PAYMENT_LANE_IDS.map((id) => ATTENTION_COLUMNS[id]);

export const CANCELLED_COLUMN: ColumnConfig = {
  id: 'cancelled',
  title: 'Cancelled',
  shortTitle: 'Cancelled',
  description: 'Cancelled orders',
  dotColor: 'bg-danger',
  badgeBg: 'bg-danger-soft',
  badgeText: 'text-danger',
  badgeBorder: 'border-danger/30',
};

export type OrdersKanbanProps = {
  searchQuery?: string;
  sourceFilter?: OrderSourceFilter;
  fulfillmentFilter?: FulfillmentFilter;
  quickView?: QuickView;
  ordersOverride?: Order[];
};

export { getQuickViewOrders } from './orderPresentation';

const DEFAULT_VISIBLE_COUNT = 3;

export function OrdersKanban({
  searchQuery = '',
  sourceFilter = 'all',
  fulfillmentFilter = 'all',
  quickView = 'all',
  ordersOverride,
}: OrdersKanbanProps) {
  const ordersData = useOrders({ enabled: ordersOverride === undefined });
  const {
    confirmOrderAsync,
    unconfirmOrderAsync,
    startPreparingAsync,
    markReadyAsync,
    completeOrderAsync,
    cancelOrderAsync,
    verifyPaymentAsync,
    rejectPaymentAsync,
  } = ordersData;
  const orders = ordersOverride ?? ordersData.orders;
  const { openOrderDetail } = useUIStore();
  const { isDateInFilter } = useDateFilterStore();
  const currentUser = useWorkspaceStore((state) => state.currentUser);
  const userRole = currentUser?.role || 'owner';

  const [activeOrder, setActiveOrder] = useState<Order | null>(null);
  const [selectedMobileColumn, setSelectedMobileColumn] = useState<string>('new');
  const [expandedColumns, setExpandedColumns] = useState<Record<string, boolean>>({});
  const boardRef = useRef<HTMLDivElement>(null);

  // Drag modals
  const [orderToConfirm, setOrderToConfirm] = useState<Order | null>(null);
  const [orderToComplete, setOrderToComplete] = useState<Order | null>(null);
  const [orderToCancel, setOrderToCancel] = useState<Order | null>(null);
  const [cancelReason, setCancelReason] = useState('');
  const [isModalPending, setIsModalPending] = useState(false);
  const [orderToRejectPayment, setOrderToRejectPayment] = useState<Order | null>(null);
  const [paymentRejectReason, setPaymentRejectReason] = useState('');
  const [expandedCards, setExpandedCards] = useState<Record<string, boolean>>({});
  const [busyOrderId, setBusyOrderId] = useState<string | null>(null);

  // Desktop Shift + vertical wheel => intentional horizontal board scroll only
  useEffect(() => {
    const board = boardRef.current;
    if (!board) return;

    const handleWheel = (e: WheelEvent) => {
      if (e.shiftKey && e.deltaY !== 0) {
        board.scrollLeft += e.deltaY;
        e.preventDefault();
      }
    };

    board.addEventListener('wheel', handleWheel, { passive: false });
    return () => {
      board.removeEventListener('wheel', handleWheel);
    };
  }, []);

  const toggleColumnExpand = (columnId: string) => {
    setExpandedColumns((prev) => ({
      ...prev,
      [columnId]: !prev[columnId],
    }));
  };

  const sensors = useSensors(
    useSensor(PointerSensor, {
      activationConstraint: {
        distance: 5,
      },
    })
  );

  const isSpecialPayment = (o: Order) =>
    ['awaiting_receipt', 'verification_pending', 'rejected', 'failed'].includes(o.paymentStatus);

  const filteredOrders = orders.filter((o) => {
    if (!isDateInFilter(o.createdAt)) return false;
    return matchesOrderFilters(o, sourceFilter, fulfillmentFilter) && matchesOrderSearch(o, searchQuery);
  });

  const isFocusedView = quickView !== 'all';
  const focusedColumn = quickView === 'cancelled' ? CANCELLED_COLUMN : isFocusedView ? ATTENTION_COLUMNS[quickView] : null;
  const focusedOrders = isFocusedView ? getQuickViewOrders(filteredOrders, quickView) : [];

  const getOrdersForColumn = (columnId: string) => {
    return filteredOrders.filter((o) => {
      if (o.status === 'cancelled' || isSpecialPayment(o)) return false;
      if (columnId === 'new') {
        return o.status === 'new' || o.status === 'pending';
      }
      return o.status === columnId;
    });
  };

  const paymentLaneOrders = (laneId: string) =>
    filteredOrders.filter((o) => o.status !== 'cancelled' && o.status !== 'completed' && o.paymentStatus === laneId);
  // A payment lane is on the board only while it has orders: an empty one would just take room.
  const visiblePaymentLanes = PAYMENT_LANES.filter((lane) => paymentLaneOrders(lane.id).length > 0);
  const mobileColumns: ColumnConfig[] = [...visiblePaymentLanes, ...KANBAN_COLUMNS];
  const ordersForLane = (laneId: string) => (PAYMENT_LANE_IDS as readonly string[]).includes(laneId) ? paymentLaneOrders(laneId) : getOrdersForColumn(laneId);

  const runForOrder = async (order: Order, work: () => Promise<void>, failure: string) => {
    setBusyOrderId(order.id);
    try {
      await work();
    } catch (err: any) {
      toast.error(err?.message || failure);
    } finally {
      setBusyOrderId(null);
    }
  };

  const startPreparing = (order: Order) => runForOrder(order, async () => {
    await startPreparingAsync(order.id);
    toast.success(`Order ${order.orderNumber} is preparing`);
  }, 'Failed to start preparation');

  const markReady = (order: Order) => runForOrder(order, async () => {
    await markReadyAsync(order.id);
    toast.success(`Order ${order.orderNumber} marked ready`);
  }, 'Failed to mark order ready');

  // The kitchen flow is confirmed, then preparing, then ready, and the server records every step. Skipping ahead
  // therefore runs both steps one after the other.
  const skipToReady = (order: Order) => runForOrder(order, async () => {
    await startPreparingAsync(order.id);
    await markReadyAsync(order.id);
    toast.success(`Order ${order.orderNumber} marked ready`);
  }, 'Failed to mark order ready');

  const verifyPayment = (order: Order) => runForOrder(order, async () => {
    await verifyPaymentAsync(order.id);
    toast.success(`Payment verified for ${order.orderNumber}`);
  }, 'Failed to verify payment');

  const askToComplete = (order: Order) => {
    setOrderToComplete(order);
  };

  const advanceOrder = (order: Order) => {
    const next = nextBoardAction(order);
    if (!next) return;
    if (next.key === 'confirm') setOrderToConfirm(order);
    else if (next.key === 'start_preparing') void startPreparing(order);
    else if (next.key === 'mark_ready') void markReady(order);
    else askToComplete(order);
  };

  const askToCancel = (order: Order) => {
    setCancelReason('');
    setOrderToCancel(order);
  };

  const cardProps = (order: Order) => ({
    expanded: Boolean(expandedCards[order.id]),
    onToggleExpand: () => setExpandedCards((prev) => ({ ...prev, [order.id]: !prev[order.id] })),
    actions: {
      busy: busyOrderId === order.id,
      onAdvance: () => advanceOrder(order),
      onSkipToReady: order.status === 'confirmed' ? () => void skipToReady(order) : undefined,
      onVerifyPayment: () => void verifyPayment(order),
      onRejectPayment: () => {
        setPaymentRejectReason('');
        setOrderToRejectPayment(order);
      },
      onCancel: isTerminalStatus(order.status) ? undefined : () => askToCancel(order),
    } as BoardCardActions,
  });

  const handleModalRejectPayment = async () => {
    if (!orderToRejectPayment) return;
    if (paymentRejectReason.trim().length < 3) {
      toast.error('Write a short reason for the customer');
      return;
    }
    try {
      setIsModalPending(true);
      await rejectPaymentAsync({ id: orderToRejectPayment.id, reason: paymentRejectReason.trim() });
      toast.success(`Payment rejected for ${orderToRejectPayment.orderNumber}`);
      setOrderToRejectPayment(null);
    } catch (err: any) {
      toast.error(err?.message || 'Failed to reject payment');
    } finally {
      setIsModalPending(false);
    }
  };

  const handleDragStart = (event: DragStartEvent) => {
    if (isFocusedView) return;
    const order = orders.find((o) => o.id === event.active.id);
    if (!order) return;
    if (isTerminalStatus(order.status)) {
      toast.error('Terminal orders cannot be moved.');
      return;
    }
    if (isPaymentHold(order)) {
      toast.error('Payment hold must be resolved before order status can be advanced.');
      return;
    }
    setActiveOrder(order);
  };

  const handleDragEnd = async (event: DragEndEvent) => {
    if (isFocusedView) {
      setActiveOrder(null);
      return;
    }
    const { active, over } = event;
    setActiveOrder(null);

    if (!over) return;

    const order = orders.find((o) => o.id === active.id);
    if (!order) return;

    const targetStatus = (over.data.current?.columnId || over.id) as OrderStatus;
    if (targetStatus === order.status) return;

    if (isTerminalStatus(order.status)) {
      toast.error('Terminal order cannot be transitioned.');
      return;
    }

    if (isPaymentHold(order)) {
      if (targetStatus !== 'cancelled') {
        toast.error('Payment hold must be resolved before order status can be advanced.');
        return;
      }
    }

    const allowed = ALLOWED_STATUS_TRANSITIONS[order.status] || [];
    if (!allowed.includes(targetStatus)) {
      toast.error(`Invalid transition: cannot move order from ${order.status} to ${targetStatus}`);
      return;
    }

    // 1. New -> Confirmed: Requires confirmation modal
    if (targetStatus === 'confirmed' && (order.status === 'new' || order.status === 'pending')) {
      setOrderToConfirm(order);
      return;
    }

    // 2. Cancellation: Requires reason modal
    if (targetStatus === 'cancelled') {
      setCancelReason('');
      setOrderToCancel(order);
      return;
    }

    // 3. Ready -> Completed: explicit fulfillment confirmation is required.
    if (targetStatus === 'completed') {
      setOrderToComplete(order);
      return;
    }

    // 4. Confirmed -> Preparing
    if (targetStatus === 'preparing') {
      try {
        await startPreparingAsync(order.id);
        toast.success(`Order ${order.orderNumber} is preparing`);
      } catch (err: any) {
        toast.error(err.message || 'Failed to start preparation');
      }
      return;
    }

    // 5a. Confirmed -> Ready: preparing is recorded first, then ready
    if (targetStatus === 'ready' && order.status === 'confirmed') {
      await skipToReady(order);
      return;
    }

    // 5. Preparing -> Ready
    if (targetStatus === 'ready') {
      try {
        await markReadyAsync(order.id);
        toast.success(`Order ${order.orderNumber} marked ready`);
      } catch (err: any) {
        toast.error(err.message || 'Failed to mark order ready');
      }
      return;
    }
  };

  const handleModalConfirmOrder = async () => {
    if (!orderToConfirm) return;
    try {
      setIsModalPending(true);
      await confirmOrderAsync(orderToConfirm.id);
      const confirmedOrder = orderToConfirm;
      setOrderToConfirm(null);

      // Trigger 8-second Quick Undo Toast
      toast.success(`Order ${confirmedOrder.orderNumber} confirmed`, {
        duration: 8000,
        action: userRole !== 'operator' ? {
          label: 'Undo',
          onClick: async () => {
            try {
              await unconfirmOrderAsync({ id: confirmedOrder.id, reason: 'Quick undo from Kanban' });
              toast.success(`Order ${confirmedOrder.orderNumber} returned to New`);
            } catch (err: any) {
              toast.error(err.message || 'Failed to undo confirmation');
            }
          },
        } : undefined,
      });
    } catch (err: any) {
      toast.error(err.message || 'Failed to confirm order');
    } finally {
      setIsModalPending(false);
    }
  };

  const handleModalCancelOrder = async () => {
    if (!orderToCancel) return;
    if (!cancelReason.trim() || cancelReason.trim().length < 3) {
      toast.error('Cancellation reason must be at least 3 characters');
      return;
    }
    if (orderToCancel.paymentStatus === 'paid' && userRole === 'operator') {
      toast.error('Only owners and managers can cancel paid orders');
      return;
    }
    try {
      setIsModalPending(true);
      await cancelOrderAsync({ id: orderToCancel.id, reason: cancelReason.trim() });
      toast.success(`Order ${orderToCancel.orderNumber} cancelled`);
      setOrderToCancel(null);
    } catch (err: any) {
      toast.error(err.message || 'Failed to cancel order');
    } finally {
      setIsModalPending(false);
    }
  };

  const completionCopy = (order: Order | null) => order?.fulfillmentType === 'dine_in'
    ? ['Confirm this order has been served?', 'Mark Served']
    : order?.fulfillmentType === 'pickup'
      ? ['Confirm this order has been collected?', 'Mark Collected']
      : ['Confirm this order has been delivered?', 'Mark Delivered'];

  const handleModalCompleteOrder = async () => {
    if (!orderToComplete) return;
    try {
      setIsModalPending(true);
      await completeOrderAsync(orderToComplete.id);
      toast.success(`Order ${orderToComplete.orderNumber} completed`);
      setOrderToComplete(null);
    } catch (err: any) {
      toast.error(err.message || 'Failed to complete order');
    } finally {
      setIsModalPending(false);
    }
  };

  return (
    <>
      <DndContext
        sensors={sensors}
        onDragStart={handleDragStart}
        onDragEnd={handleDragEnd}
      >
        {/* Desktop: Clean & Airy Horizontal Multi-Lane Operations Board (>= 768px) */}
        <div
          ref={boardRef}
          className="hidden md:block w-full overflow-x-auto overflow-y-hidden pb-4 pt-1 overscroll-x-contain h-[calc(100vh-260px)] min-h-[560px]"
        >
          <div className="flex flex-nowrap gap-3 items-stretch w-full h-full pb-1">
            {isFocusedView && focusedColumn ? (
              <KanbanLane
                column={focusedColumn}
                orders={focusedOrders}
                isExpanded={Boolean(expandedColumns[focusedColumn.id])}
                onToggleExpand={() => toggleColumnExpand(focusedColumn.id)}
                onCardClick={openOrderDetail}
                cardProps={cardProps}
                isAttention
              />
            ) : (
              <>
                {visiblePaymentLanes.map((lane) => (
                  <KanbanLane
                    key={lane.id}
                    column={lane}
                    orders={paymentLaneOrders(lane.id)}
                    isExpanded={Boolean(expandedColumns[lane.id])}
                    onToggleExpand={() => toggleColumnExpand(lane.id)}
                    onCardClick={openOrderDetail}
                    cardProps={cardProps}
                    isAttention
                  />
                ))}
                {KANBAN_COLUMNS.map((column) => {
                  const colOrders = getOrdersForColumn(column.id);
                  const isExpanded = Boolean(expandedColumns[column.id]);
                  return (
                    <KanbanLane
                      key={column.id}
                      column={column}
                      orders={colOrders}
                      isExpanded={isExpanded}
                      onToggleExpand={() => toggleColumnExpand(column.id)}
                      onCardClick={openOrderDetail}
                      cardProps={cardProps}
                    />
                  );
                })}
              </>
            )}
          </div>
        </div>

        {/* Mobile: Single Active Lane + Horizontal Pipeline Selector (< 768px) */}
        <div className="block md:hidden space-y-4">
          {!isFocusedView && <div className="flex items-center gap-2 overflow-x-auto pb-2 scrollbar-none" role="group" aria-label="Order stages">
            {mobileColumns.map((col) => {
              const count = ordersForLane(col.id).length;
              const isActive = selectedMobileColumn === col.id;
              return (
                <button
                  key={col.id}
                  type="button"
                  aria-pressed={isActive}
                  onClick={() => setSelectedMobileColumn(col.id)}
                  className={cn(
                    'flex min-h-11 shrink-0 items-center gap-2 whitespace-nowrap rounded-lg border px-3 text-sm font-semibold transition-colors',
                    isActive ? 'border-ink bg-ink text-paper' : 'border-line bg-paper text-ink hover:bg-counter'
                  )}
                >
                  <span className={cn('h-2 w-2 rounded-full', isActive ? 'bg-paper' : col.dotColor)} aria-hidden="true" />
                  <span>{col.shortTitle}</span>
                  <span className="tabular-nums opacity-80">{count}</span>
                </button>
              );
            })}
          </div>}

          {isFocusedView && focusedColumn ? (
            <KanbanLane
              column={focusedColumn}
              orders={focusedOrders}
              isExpanded={Boolean(expandedColumns[focusedColumn.id])}
              onToggleExpand={() => toggleColumnExpand(focusedColumn.id)}
              onCardClick={openOrderDetail}
              cardProps={cardProps}
              isAttention
              mobile
            />
          ) : (() => {
            const activeCol =
              mobileColumns.find((c) => c.id === selectedMobileColumn) || KANBAN_COLUMNS[0];
            const colOrders = ordersForLane(activeCol.id);
            const isExpanded = Boolean(expandedColumns[activeCol.id]);
            const visibleOrders = isExpanded ? colOrders : colOrders.slice(0, DEFAULT_VISIBLE_COUNT);
            const remainingCount = colOrders.length - DEFAULT_VISIBLE_COUNT;

            return (
              <div
                className="space-y-3 rounded-xl border border-line bg-counter p-3"
              >
                <div className="flex items-baseline justify-between gap-2 border-b border-line pb-2">
                  <div className="min-w-0">
                    <h3 className="flex items-center gap-2 text-base font-semibold text-ink">
                      <span className={cn('h-2 w-2 shrink-0 rounded-full', activeCol.dotColor)} aria-hidden="true" />
                      {activeCol.title}
                    </h3>
                    <p className="text-sm text-ink-muted">{activeCol.description}</p>
                  </div>
                  <span className="shrink-0 text-base font-bold tabular-nums text-ink">{colOrders.length}</span>
                </div>

                <div className="space-y-3">
                  {colOrders.length === 0 ? (
                    <p className="rounded-lg border border-dashed border-line-strong p-6 text-center text-sm text-ink-muted">No orders in this stage.</p>
                  ) : (
                    <>
                      {visibleOrders.map((order) => (
                        <div
                          key={order.id}
                          onClick={() => openOrderDetail(order.id)}
                          className="cursor-pointer"
                        >
                          <OrderBoardCard order={order} onOpen={() => openOrderDetail(order.id)} {...cardProps(order)} />
                        </div>
                      ))}

                      {colOrders.length > DEFAULT_VISIBLE_COUNT && (
                        <div className="pt-1">
                          {!isExpanded ? (
                            <button
                              type="button"
                              onClick={() => toggleColumnExpand(activeCol.id)}
                              className="flex min-h-11 w-full items-center justify-center gap-1.5 rounded-lg border border-line-strong bg-paper px-3 text-sm font-semibold text-ink hover:bg-counter"
                            >
                              <span>View {remainingCount} more</span>
                              <ChevronDown className="h-4 w-4 text-ink-muted" aria-hidden="true" />
                            </button>
                          ) : (
                            <button
                              type="button"
                              onClick={() => toggleColumnExpand(activeCol.id)}
                              className="flex min-h-11 w-full items-center justify-center gap-1.5 rounded-lg border border-line-strong bg-paper px-3 text-sm font-medium text-ink-muted hover:bg-counter"
                            >
                              <span>Show less</span>
                              <ChevronUp className="h-4 w-4 text-ink-muted" aria-hidden="true" />
                            </button>
                          )}
                        </div>
                      )}
                    </>
                  )}
                </div>
              </div>
            );
          })()}
        </div>

        <DragOverlay>
          {activeOrder ? (
            <div className="pointer-events-none opacity-95">
              <OrderBoardCard order={activeOrder} isOverlay />
            </div>
          ) : null}
        </DragOverlay>
      </DndContext>

      {/* Kanban Drag: Confirm Order Modal */}
      <Dialog open={Boolean(orderToConfirm)} onOpenChange={(open) => !open && setOrderToConfirm(null)}>
        <DialogContent className="max-w-md p-6 rounded-2xl">
          <DialogHeader>
            <DialogTitle className="text-lg font-semibold text-ink">
              Confirm Order {orderToConfirm?.orderNumber}
            </DialogTitle>
            <DialogDescription className="mt-1 text-sm text-ink-muted">
              Confirm order for <strong>{orderToConfirm?.customerName || 'Walk-in'}</strong> ({formatPKR(orderToConfirm?.total || 0)}).
              This acknowledges receipt and sends the order into active kitchen workflow.
            </DialogDescription>
          </DialogHeader>

          <DialogFooter className="gap-2 sm:gap-0 pt-4">
            <Button
              variant="outline"
              size="sm"
              onClick={() => setOrderToConfirm(null)}
            >
              Cancel
            </Button>
            <Button
              size="sm"
              disabled={isModalPending}
              onClick={handleModalConfirmOrder}
            >
              {isModalPending ? 'Confirming...' : 'Yes, Confirm Order'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={Boolean(orderToComplete)} onOpenChange={(open) => !open && setOrderToComplete(null)}>
        <DialogContent className="max-w-md p-6 rounded-2xl">
          <DialogHeader>
            <DialogTitle className="text-lg font-semibold text-ink">{completionCopy(orderToComplete)[0]}</DialogTitle>
            <DialogDescription className="mt-1 text-sm text-ink-muted">This records fulfillment for order {orderToComplete?.orderNumber}.</DialogDescription>
          </DialogHeader>
          <DialogFooter className="gap-2 sm:gap-0 pt-4">
            <Button variant="outline" size="sm" onClick={() => setOrderToComplete(null)}>Cancel</Button>
            <Button size="sm" disabled={isModalPending} onClick={handleModalCompleteOrder}>{isModalPending ? 'Updating...' : completionCopy(orderToComplete)[1]}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Kanban Drag: Cancel Order Modal */}
      <Dialog open={Boolean(orderToCancel)} onOpenChange={(open) => !open && setOrderToCancel(null)}>
        <DialogContent className="max-w-md p-6 rounded-2xl">
          <DialogHeader>
            <DialogTitle className="text-lg font-semibold text-ink">
              Cancel Order {orderToCancel?.orderNumber}
            </DialogTitle>
            <DialogDescription className="mt-1 text-sm text-ink-muted">
              Cancelling an order is permanent. Please provide a reason.
            </DialogDescription>
          </DialogHeader>

          {orderToCancel?.paymentStatus === 'paid' && (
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
              onClick={() => setOrderToCancel(null)}
            >
              Back
            </Button>
            <Button
              variant="destructive"
              size="sm"
              disabled={
                !cancelReason.trim() ||
                cancelReason.trim().length < 3 ||
                isModalPending ||
                (orderToCancel?.paymentStatus === 'paid' && userRole === 'operator')
              }
              onClick={handleModalCancelOrder}
            >
              {isModalPending ? 'Cancelling...' : 'Confirm Cancellation'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Reject a payment receipt: the customer is told why */}
      <Dialog open={Boolean(orderToRejectPayment)} onOpenChange={(open) => !open && setOrderToRejectPayment(null)}>
        <DialogContent className="max-w-md p-6 rounded-2xl">
          <DialogHeader>
            <DialogTitle className="text-lg font-semibold text-ink">Reject payment for {orderToRejectPayment?.orderNumber}</DialogTitle>
            <DialogDescription className="mt-1 text-sm text-ink-muted">
              The customer is asked to send a correct receipt. Write a short reason they will understand.
            </DialogDescription>
          </DialogHeader>
          <div className="space-y-2 my-2">
            <label htmlFor="payment-reject-reason" className="block text-sm font-medium text-ink">
              Reason <span className="text-danger" aria-hidden="true">*</span>
            </label>
            <textarea
              id="payment-reject-reason"
              value={paymentRejectReason}
              onChange={(e) => setPaymentRejectReason(e.target.value)}
              placeholder="e.g. The amount does not match, or the receipt is unclear."
              rows={3}
              className="control min-h-24 resize-none py-2.5"
            />
          </div>
          <DialogFooter className="gap-2 sm:gap-0 pt-4">
            <Button variant="outline" size="sm" onClick={() => setOrderToRejectPayment(null)}>Back</Button>
            <Button variant="destructive" size="sm" disabled={isModalPending || paymentRejectReason.trim().length < 3} onClick={handleModalRejectPayment}>
              {isModalPending ? 'Rejecting...' : 'Reject Payment'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  );
}

function KanbanLane({
  column,
  orders,
  isExpanded,
  onToggleExpand,
  onCardClick,
  cardProps,
  isAttention = false,
  mobile = false,
}: {
  column: ColumnConfig;
  orders: Order[];
  isExpanded: boolean;
  onToggleExpand: () => void;
  onCardClick: (orderId: string) => void;
  cardProps: (order: Order) => { expanded: boolean; onToggleExpand: () => void; actions: BoardCardActions };
  isAttention?: boolean;
  mobile?: boolean;
}) {
  const scrollRef = useRef<HTMLDivElement>(null);

  const { setNodeRef, isOver } = useDroppable({
    id: column.id,
    data: { columnId: column.id },
    disabled: isAttention,
  });

  const visibleOrders = isExpanded ? orders : orders.slice(0, DEFAULT_VISIBLE_COUNT);
  const remainingCount = orders.length - DEFAULT_VISIBLE_COUNT;

  const handleShowLess = () => {
    onToggleExpand();
    if (scrollRef.current) {
      scrollRef.current.scrollTop = 0;
    }
  };

  return (
    <div
      ref={setNodeRef}
      className={cn(
        // Desktop lanes share the board's width (four fit on a 1280 px screen) instead of a fixed 300 px: they shrink to 230 px, then
        // the board scrolls sideways; on a wide screen they grow up to 340 px.
        mobile ? 'w-full min-w-0 shrink-0' : 'w-[260px] min-w-[230px] max-w-[340px] shrink grow',
        'flex h-full flex-col overflow-hidden rounded-xl border border-line bg-counter p-3 transition-colors',
        isOver && 'border-accent bg-accent-soft'
      )}
    >
      <div className="mb-3 flex shrink-0 flex-col gap-0.5 border-b border-line pb-2">
        <div className="flex items-baseline justify-between gap-2">
          <h3 className="flex min-w-0 items-center gap-2 text-base font-semibold text-ink">
            <span className={cn('h-2 w-2 shrink-0 rounded-full', column.dotColor)} aria-hidden="true" />
            <span className="truncate">{column.title}</span>
          </h3>
          <span className="shrink-0 text-base font-bold tabular-nums text-ink" aria-label={`${orders.length} orders`}>{orders.length}</span>
        </div>
        <p className="truncate text-sm text-ink-muted">{column.description}</p>
      </div>

      <div
        ref={scrollRef}
        className="flex-1 min-h-0 overflow-y-auto space-y-3 pr-1 scrollbar-none"
      >
        {orders.length === 0 ? (
          <p className="rounded-lg border border-dashed border-line-strong p-6 text-center text-sm text-ink-muted">No orders in this stage.</p>
        ) : (
          <>
            {visibleOrders.map((order) => (
              <SortableOrderCard
                key={order.id}
                order={order}
                onClick={() => onCardClick(order.id)}
                disableDrag={isAttention}
                {...cardProps(order)}
              />
            ))}

            {orders.length > DEFAULT_VISIBLE_COUNT && (
              <div className="pt-1 pb-0.5">
                {!isExpanded ? (
                  <button
                    type="button"
                    onClick={onToggleExpand}
                    className="flex min-h-11 w-full items-center justify-center gap-1.5 rounded-lg border border-line-strong bg-paper px-3 text-sm font-semibold text-ink hover:bg-counter"
                  >
                    <span>View {remainingCount} more</span>
                    <ChevronDown className="h-4 w-4 text-ink-muted" aria-hidden="true" />
                  </button>
                ) : (
                  <button
                    type="button"
                    onClick={handleShowLess}
                    className="flex min-h-11 w-full items-center justify-center gap-1.5 rounded-lg border border-line-strong bg-paper px-3 text-sm font-medium text-ink-muted hover:bg-counter"
                  >
                    <span>Show less</span>
                    <ChevronUp className="h-4 w-4 text-ink-muted" aria-hidden="true" />
                  </button>
                )}
              </div>
            )}
          </>
        )}
      </div>
    </div>
  );
}

function SortableOrderCard({
  order,
  onClick,
  disableDrag = false,
  expanded,
  onToggleExpand,
  actions,
}: {
  order: Order;
  onClick: () => void;
  disableDrag?: boolean;
  expanded: boolean;
  onToggleExpand: () => void;
  actions: BoardCardActions;
}) {
  const isDraggable =
    !isTerminalStatus(order.status) &&
    order.paymentStatus !== 'awaiting_receipt' &&
    order.paymentStatus !== 'verification_pending';

  const {
    listeners,
    setNodeRef,
    transform,
    transition,
    isDragging,
  } = useSortable({
    id: order.id,
    data: { columnId: order.status === 'pending' ? 'new' : order.status },
    disabled: disableDrag || !isDraggable,
  });

  const style = {
    transform: CSS.Transform.toString(transform),
    transition,
  };

  if (isDragging) {
    return (
      <div
        ref={setNodeRef}
        style={style}
        className="h-24 rounded-xl border-2 border-dashed border-accent/50 bg-accent-soft/40 opacity-60"
      />
    );
  }

  return (
    <div
      ref={setNodeRef}
      style={style}
      {...(isDraggable ? listeners : {})}
      onClick={onClick}
      className={cn(
        'focus:outline-none',
        isDraggable ? 'cursor-grab active:cursor-grabbing' : 'cursor-pointer'
      )}
    >
      {/* The slip is a plain container with its own separate buttons. dnd-kit's "button" role and tab stop are left off the
          container on purpose: a button must not contain other buttons. Dragging is by pointer; every action has a button. */}
      <OrderBoardCard order={order} expanded={expanded} onToggleExpand={onToggleExpand} onOpen={onClick} actions={actions} />
    </div>
  );
}
