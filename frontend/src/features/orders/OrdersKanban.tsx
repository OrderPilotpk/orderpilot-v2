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
import { FileText, ChevronDown, ChevronUp, AlertTriangle } from 'lucide-react';
import { cn } from '../../lib/utils';
import { OrderBoardCard, type BoardCardActions } from './OrderBoardCard';
import { isDineInUnpaidCash, isPaymentHold, isTerminalStatus, nextBoardAction } from './orderActionPolicy';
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
    description: 'Needs restaurant confirmation',
    dotColor: 'bg-indigo-500',
    badgeBg: 'bg-indigo-50',
    badgeText: 'text-indigo-700',
    badgeBorder: 'border-indigo-200/70',
  },
  {
    id: 'confirmed',
    title: 'Confirmed',
    shortTitle: 'Confirmed',
    description: 'Accepted & queued',
    dotColor: 'bg-emerald-500',
    badgeBg: 'bg-emerald-50',
    badgeText: 'text-emerald-700',
    badgeBorder: 'border-emerald-200/70',
  },
  {
    id: 'preparing',
    title: 'Preparing',
    shortTitle: 'Preparing',
    description: 'Kitchen is preparing',
    dotColor: 'bg-orange-500',
    badgeBg: 'bg-orange-50',
    badgeText: 'text-orange-700',
    badgeBorder: 'border-orange-200/70',
  },
  {
    id: 'ready',
    title: 'Ready',
    shortTitle: 'Ready',
    description: 'Ready for fulfillment',
    dotColor: 'bg-blue-500',
    badgeBg: 'bg-blue-50',
    badgeText: 'text-blue-700',
    badgeBorder: 'border-blue-200/70',
  },
  {
    id: 'completed',
    title: 'Completed',
    shortTitle: 'Completed',
    description: 'Order completed',
    dotColor: 'bg-teal-500',
    badgeBg: 'bg-teal-50',
    badgeText: 'text-teal-700',
    badgeBorder: 'border-teal-200/70',
  },
];

export type AttentionFilter = PaymentQuickView;

export const ATTENTION_COLUMNS: Record<AttentionFilter, ColumnConfig> = {
  awaiting_receipt: {
    id: 'awaiting_receipt',
    title: 'Awaiting Receipt',
    shortTitle: 'Awaiting Receipt',
    description: 'Waiting for customer payment receipt',
    dotColor: 'bg-sky-500',
    badgeBg: 'bg-sky-50',
    badgeText: 'text-sky-700',
    badgeBorder: 'border-sky-200/70',
  },
  verification_pending: {
    id: 'verification_pending',
    title: 'Payment Verification',
    shortTitle: 'Payment Verification',
    description: 'Payment proof requires review',
    dotColor: 'bg-amber-500',
    badgeBg: 'bg-amber-50',
    badgeText: 'text-amber-700',
    badgeBorder: 'border-amber-200/70',
  },
  rejected: { id: 'rejected', title: 'Payment Rejected', shortTitle: 'Payment Rejected', description: 'Payment needs correction', dotColor: 'bg-rose-500', badgeBg: 'bg-rose-50', badgeText: 'text-rose-700', badgeBorder: 'border-rose-200/70' },
  failed: { id: 'failed', title: 'Payment Failed', shortTitle: 'Payment Failed', description: 'Payment needs recovery', dotColor: 'bg-rose-500', badgeBg: 'bg-rose-50', badgeText: 'text-rose-700', badgeBorder: 'border-rose-200/70' },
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
  dotColor: 'bg-slate-500',
  badgeBg: 'bg-slate-100',
  badgeText: 'text-slate-700',
  badgeBorder: 'border-slate-200',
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
    if (isDineInUnpaidCash(order)) {
      toast.error('Dine-In cash order must be marked as paid / cash collected before completing.');
      return;
    }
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
      if (isDineInUnpaidCash(order)) {
        toast.error('Dine-In cash order must be marked as paid / cash collected before completing.');
        return;
      }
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
          className="hidden md:block w-full overflow-x-auto overflow-y-hidden pb-4 pt-1 overscroll-x-contain h-[calc(100vh-230px)] min-h-[600px]"
        >
          <div className="flex flex-nowrap gap-4 sm:gap-4.5 items-stretch min-w-max h-full pb-1">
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
          {!isFocusedView && <div className="flex items-center gap-2 overflow-x-auto pb-2 scrollbar-none">
            {mobileColumns.map((col) => {
              const count = ordersForLane(col.id).length;
              const isActive = selectedMobileColumn === col.id;
              return (
                <button
                  key={col.id}
                  onClick={() => setSelectedMobileColumn(col.id)}
                  className={cn(
                    'flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold whitespace-nowrap transition-all border shrink-0',
                    isActive
                      ? 'bg-slate-900 text-white border-slate-900 shadow-xs'
                      : 'bg-white text-slate-600 border-slate-200/80 hover:bg-slate-50'
                  )}
                >
                  <span className={cn('w-2 h-2 rounded-full', col.dotColor)} />
                  <span>{col.shortTitle}</span>
                  <span
                    className={cn(
                      'px-2 py-0.2 rounded-full text-[10px] font-bold',
                      isActive
                        ? 'bg-white/20 text-white'
                        : 'bg-slate-100 text-slate-700'
                    )}
                  >
                    {count}
                  </span>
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
                className={cn(
                  'rounded-2xl border p-4 space-y-3.5',
                  activeCol.laneBg || 'bg-slate-50/70',
                  activeCol.laneBorder || 'border-slate-200/80'
                )}
              >
                <div className="flex items-center justify-between pb-3 border-b border-slate-200/70">
                  <div>
                    <div className="flex items-center gap-2">
                      <span className={cn('w-2 h-2 rounded-full shrink-0', activeCol.dotColor)} />
                      <h3 className="font-bold text-[11px] uppercase tracking-wider text-slate-700">
                        {activeCol.title}
                      </h3>
                    </div>
                    <p className="text-xs text-slate-400 mt-0.5 pl-3.5">
                      {activeCol.description}
                    </p>
                  </div>
                  <span
                    className={cn(
                      'text-[11px] font-bold px-2 py-0.5 rounded-full shrink-0 ml-2 border shadow-2xs',
                      activeCol.badgeBg,
                      activeCol.badgeText,
                      activeCol.badgeBorder
                    )}
                  >
                    {colOrders.length}
                  </span>
                </div>

                <div className="space-y-3">
                  {colOrders.length === 0 ? (
                    <div className="h-44 flex flex-col items-center justify-center rounded-2xl border-2 border-dashed border-slate-200/90 bg-transparent text-slate-400 text-xs text-center p-4 gap-2 my-auto">
                      <FileText className="w-6 h-6 text-slate-300 stroke-[1.5]" />
                      <span className="font-medium text-slate-400">No orders</span>
                    </div>
                  ) : (
                    <>
                      {visibleOrders.map((order) => (
                        <div
                          key={order.id}
                          onClick={() => openOrderDetail(order.id)}
                          className="cursor-pointer"
                        >
                          <OrderBoardCard order={order} {...cardProps(order)} />
                        </div>
                      ))}

                      {colOrders.length > DEFAULT_VISIBLE_COUNT && (
                        <div className="pt-1">
                          {!isExpanded ? (
                            <button
                              type="button"
                              onClick={() => toggleColumnExpand(activeCol.id)}
                              className="w-full py-2 px-3 rounded-xl border border-slate-200/90 bg-white hover:bg-slate-50 text-slate-700 hover:text-slate-900 text-xs font-semibold flex items-center justify-center gap-1.5 transition-all shadow-2xs"
                            >
                              <span>View {remainingCount} more</span>
                              <ChevronDown className="w-3.5 h-3.5 text-slate-400" />
                            </button>
                          ) : (
                            <button
                              type="button"
                              onClick={() => toggleColumnExpand(activeCol.id)}
                              className="w-full py-2 px-3 rounded-xl border border-slate-200/90 bg-white hover:bg-slate-50 text-slate-500 hover:text-slate-900 text-xs font-medium flex items-center justify-center gap-1.5 transition-all shadow-2xs"
                            >
                              <span>Show less</span>
                              <ChevronUp className="w-3.5 h-3.5 text-slate-400" />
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
            <div className="rotate-2 scale-105 opacity-95 pointer-events-none">
              <OrderBoardCard order={activeOrder} isOverlay />
            </div>
          ) : null}
        </DragOverlay>
      </DndContext>

      {/* Kanban Drag: Confirm Order Modal */}
      <Dialog open={Boolean(orderToConfirm)} onOpenChange={(open) => !open && setOrderToConfirm(null)}>
        <DialogContent className="max-w-md p-6 rounded-2xl">
          <DialogHeader>
            <DialogTitle className="text-base font-bold text-slate-900">
              Confirm Order {orderToConfirm?.orderNumber}
            </DialogTitle>
            <DialogDescription className="text-xs text-slate-500 mt-1">
              Confirm order for <strong>{orderToConfirm?.customerName || 'Walk-in'}</strong> ({formatPKR(orderToConfirm?.total || 0)}).
              This acknowledges receipt and sends the order into active kitchen workflow.
            </DialogDescription>
          </DialogHeader>

          <DialogFooter className="gap-2 sm:gap-0 pt-4 border-t border-slate-100">
            <Button
              variant="outline"
              size="sm"
              onClick={() => setOrderToConfirm(null)}
              className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 font-semibold h-10 px-4 text-xs"
            >
              Cancel
            </Button>
            <Button
              size="sm"
              disabled={isModalPending}
              onClick={handleModalConfirmOrder}
              className="rounded-xl font-semibold h-10 px-4 text-xs bg-[#16A34A] hover:bg-[#15803D] text-white"
            >
              {isModalPending ? 'Confirming...' : 'Yes, Confirm Order'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={Boolean(orderToComplete)} onOpenChange={(open) => !open && setOrderToComplete(null)}>
        <DialogContent className="max-w-md p-6 rounded-2xl">
          <DialogHeader>
            <DialogTitle className="text-base font-bold text-slate-900">{completionCopy(orderToComplete)[0]}</DialogTitle>
            <DialogDescription className="text-xs text-slate-500 mt-1">This records fulfillment for order {orderToComplete?.orderNumber}.</DialogDescription>
          </DialogHeader>
          <DialogFooter className="gap-2 sm:gap-0 pt-4 border-t border-slate-100">
            <Button variant="outline" size="sm" onClick={() => setOrderToComplete(null)}>Cancel</Button>
            <Button size="sm" disabled={isModalPending} onClick={handleModalCompleteOrder}>{isModalPending ? 'Updating...' : completionCopy(orderToComplete)[1]}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Kanban Drag: Cancel Order Modal */}
      <Dialog open={Boolean(orderToCancel)} onOpenChange={(open) => !open && setOrderToCancel(null)}>
        <DialogContent className="max-w-md p-6 rounded-2xl">
          <DialogHeader>
            <DialogTitle className="text-base font-bold text-slate-900">
              Cancel Order {orderToCancel?.orderNumber}
            </DialogTitle>
            <DialogDescription className="text-xs text-slate-500 mt-1">
              Cancelling an order is permanent. Please provide a reason.
            </DialogDescription>
          </DialogHeader>

          {orderToCancel?.paymentStatus === 'paid' && (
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
              onClick={() => setOrderToCancel(null)}
              className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 font-semibold h-10 px-4 text-xs"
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
              className="rounded-xl font-semibold h-10 px-4 text-xs bg-rose-600 hover:bg-rose-700 text-white"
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
            <DialogTitle className="text-base font-bold text-slate-900">Reject payment for {orderToRejectPayment?.orderNumber}</DialogTitle>
            <DialogDescription className="text-xs text-slate-500 mt-1">
              The customer is asked to send a correct receipt. Write a short reason they will understand.
            </DialogDescription>
          </DialogHeader>
          <div className="space-y-2 my-2">
            <label htmlFor="payment-reject-reason" className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block">
              Reason <span className="text-rose-500">*</span>
            </label>
            <textarea
              id="payment-reject-reason"
              value={paymentRejectReason}
              onChange={(e) => setPaymentRejectReason(e.target.value)}
              placeholder="e.g. The amount does not match, or the receipt is unclear."
              rows={3}
              className="w-full text-xs p-3.5 rounded-xl border border-slate-200 focus:border-rose-500 focus:ring-1 focus:ring-rose-500 outline-none resize-none"
            />
          </div>
          <DialogFooter className="gap-2 sm:gap-0 pt-4 border-t border-slate-100">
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
        mobile ? 'w-full min-w-0' : 'w-[290px] min-w-[290px]',
        'shrink-0 flex flex-col rounded-2xl border p-3.5 h-full overflow-hidden transition-colors',
        column.laneBg || 'bg-slate-50/70',
        column.laneBorder || 'border-slate-200/80',
        isOver && 'bg-emerald-50/30 border-[#16A34A]/50'
      )}
    >
      <div className="shrink-0 flex flex-col gap-0.5 pb-3 mb-3 border-b border-slate-200/70">
        <div className="flex items-center justify-between">
          <div className="flex items-center gap-2 min-w-0">
            <span className={cn('w-2 h-2 rounded-full shrink-0', column.dotColor)} />
            <span className="font-bold text-[11px] uppercase tracking-wider text-slate-700 truncate">
              {column.title}
            </span>
          </div>
          <span
            className={cn(
              'text-[11px] font-bold px-2 py-0.5 rounded-full shrink-0 ml-1.5 border shadow-2xs',
              column.badgeBg,
              column.badgeText,
              column.badgeBorder
            )}
          >
            {orders.length}
          </span>
        </div>
        <p className="text-xs text-slate-400 truncate pl-3.5">
          {column.description}
        </p>
      </div>

      <div
        ref={scrollRef}
        className="flex-1 min-h-0 overflow-y-auto space-y-3 pr-1 scrollbar-none"
      >
        {orders.length === 0 ? (
          <div className="h-44 flex flex-col items-center justify-center rounded-2xl border-2 border-dashed border-slate-200/90 bg-transparent text-slate-400 text-xs text-center p-4 gap-2 my-auto">
            <FileText className="w-6 h-6 text-slate-300 stroke-[1.5]" />
            <span className="font-medium text-slate-400">No orders</span>
          </div>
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
                    className="w-full py-2 px-3 rounded-xl border border-slate-200/90 bg-white hover:bg-slate-50 text-slate-700 hover:text-slate-900 text-xs font-semibold flex items-center justify-center gap-1.5 transition-all shadow-2xs hover:border-slate-300"
                  >
                    <span>View {remainingCount} more</span>
                    <ChevronDown className="w-3.5 h-3.5 text-slate-400" />
                  </button>
                ) : (
                  <button
                    type="button"
                    onClick={handleShowLess}
                    className="w-full py-2 px-3 rounded-xl border border-slate-200/90 bg-white hover:bg-slate-50 text-slate-500 hover:text-slate-900 text-xs font-medium flex items-center justify-center gap-1.5 transition-all shadow-2xs hover:border-slate-300"
                  >
                    <span>Show less</span>
                    <ChevronUp className="w-3.5 h-3.5 text-slate-400" />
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
    attributes,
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
        className="h-24 rounded-xl border-2 border-dashed border-[#16A34A]/50 bg-emerald-50/20 opacity-60"
      />
    );
  }

  return (
    <div
      ref={setNodeRef}
      style={style}
      {...(isDraggable ? attributes : {})}
      {...(isDraggable ? listeners : {})}
      onClick={onClick}
      className={cn(
        'focus:outline-none',
        isDraggable ? 'cursor-grab active:cursor-grabbing' : 'cursor-pointer'
      )}
    >
      <OrderBoardCard order={order} expanded={expanded} onToggleExpand={onToggleExpand} actions={actions} />
    </div>
  );
}
