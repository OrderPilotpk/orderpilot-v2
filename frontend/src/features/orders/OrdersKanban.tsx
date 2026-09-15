import { useState, useRef, useEffect } from 'react';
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
import { formatPKR, timeAgo } from '../../lib/utils';
import { Clock, MapPin, MessageSquare, Image, ChevronDown, ChevronUp } from 'lucide-react';
import { cn } from '../../lib/utils';
import { StatusBadge } from '../../components/shared/StatusBadge';

export interface ColumnConfig {
  id: string;
  title: string;
  shortTitle: string;
  description: string;
  dotColor: string;
  badgeBg: string;
  badgeText: string;
  laneBg: string;
  laneBorder: string;
  isPaymentVerification?: boolean;
  isAwaitingReceipt?: boolean;
  isSpecialPaymentLane?: boolean;
}

export const KANBAN_COLUMNS: ColumnConfig[] = [
  {
    id: 'awaiting_receipt',
    title: 'Awaiting Receipt',
    shortTitle: 'Awaiting',
    description: 'Waiting for customer payment proof',
    dotColor: 'bg-sky-500',
    badgeBg: 'bg-sky-100',
    badgeText: 'text-sky-800',
    laneBg: 'bg-sky-50/20',
    laneBorder: 'border-sky-200/80',
    isAwaitingReceipt: true,
    isSpecialPaymentLane: true,
  },
  {
    id: 'payment_verification',
    title: 'Payment Verification',
    shortTitle: 'Verification',
    description: 'Receipt ready for review',
    dotColor: 'bg-amber-500',
    badgeBg: 'bg-amber-100',
    badgeText: 'text-amber-800',
    laneBg: 'bg-amber-50/20',
    laneBorder: 'border-amber-200/80',
    isPaymentVerification: true,
    isSpecialPaymentLane: true,
  },
  {
    id: 'new',
    title: 'New',
    shortTitle: 'New',
    description: 'Needs restaurant confirmation',
    dotColor: 'bg-indigo-500',
    badgeBg: 'bg-indigo-50',
    badgeText: 'text-indigo-700',
    laneBg: 'bg-indigo-50/15',
    laneBorder: 'border-indigo-100',
  },
  {
    id: 'confirmed',
    title: 'Confirmed',
    shortTitle: 'Confirmed',
    description: 'Accepted by restaurant',
    dotColor: 'bg-emerald-500',
    badgeBg: 'bg-emerald-50',
    badgeText: 'text-emerald-700',
    laneBg: 'bg-emerald-50/15',
    laneBorder: 'border-emerald-100',
  },
  {
    id: 'preparing',
    title: 'Preparing',
    shortTitle: 'Preparing',
    description: 'Kitchen is preparing',
    dotColor: 'bg-orange-500',
    badgeBg: 'bg-orange-50',
    badgeText: 'text-orange-700',
    laneBg: 'bg-orange-50/15',
    laneBorder: 'border-orange-100',
  },
  {
    id: 'ready',
    title: 'Ready',
    shortTitle: 'Ready',
    description: 'Ready for pickup or rider',
    dotColor: 'bg-blue-500',
    badgeBg: 'bg-blue-50',
    badgeText: 'text-blue-700',
    laneBg: 'bg-blue-50/15',
    laneBorder: 'border-blue-100',
  },
  {
    id: 'completed',
    title: 'Completed',
    shortTitle: 'Completed',
    description: 'Order completed',
    dotColor: 'bg-teal-500',
    badgeBg: 'bg-teal-50',
    badgeText: 'text-teal-700',
    laneBg: 'bg-teal-50/15',
    laneBorder: 'border-teal-100',
  },
  {
    id: 'cancelled',
    title: 'Cancelled',
    shortTitle: 'Cancelled',
    description: 'Order stopped',
    dotColor: 'bg-rose-500',
    badgeBg: 'bg-rose-50',
    badgeText: 'text-rose-700',
    laneBg: 'bg-rose-50/15',
    laneBorder: 'border-rose-100',
  },
];

const DEFAULT_VISIBLE_COUNT = 3;

export function OrdersKanban({ searchQuery = '' }: { searchQuery?: string }) {
  const { orders, updateStatus } = useOrders();
  const { openOrderDetail } = useUIStore();
  const { isDateInFilter } = useDateFilterStore();
  const [activeOrder, setActiveOrder] = useState<Order | null>(null);
  const [selectedMobileColumn, setSelectedMobileColumn] = useState<string>('new');
  const [expandedColumns, setExpandedColumns] = useState<Record<string, boolean>>({});
  const boardRef = useRef<HTMLDivElement>(null);

  // Desktop Shift + vertical wheel => intentional horizontal board scroll only
  useEffect(() => {
    const board = boardRef.current;
    if (!board) return;

    const handleWheel = (e: WheelEvent) => {
      // Shift + vertical wheel => horizontal board scroll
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
    o.paymentStatus === 'awaiting_receipt' || o.paymentStatus === 'verification_pending';

  const filteredOrders = orders.filter((o) => {
    if (!isDateInFilter(o.createdAt)) return false; // Filter by Date Range Filter
    if (!searchQuery) return true;
    const query = searchQuery.toLowerCase();
    return (
      o.orderNumber.toLowerCase().includes(query) ||
      o.customerName.toLowerCase().includes(query) ||
      o.customerPhone.includes(query) ||
      o.area.toLowerCase().includes(query)
    );
  });

  const getOrdersForColumn = (columnId: string) => {
    return filteredOrders.filter((o) => {
      if (columnId === 'awaiting_receipt') {
        return o.paymentStatus === 'awaiting_receipt';
      }
      if (columnId === 'payment_verification') {
        return o.paymentStatus === 'verification_pending';
      }
      if (columnId === 'new') {
        return !isSpecialPayment(o) && (o.status === 'new' || o.status === 'pending');
      }
      return !isSpecialPayment(o) && o.status === columnId;
    });
  };

  const handleDragStart = (event: DragStartEvent) => {
    const order = orders.find((o) => o.id === event.active.id);
    if (!order) return;
    if (order.paymentStatus === 'awaiting_receipt' || order.paymentStatus === 'verification_pending') {
      return;
    }
    setActiveOrder(order);
  };

  const handleDragEnd = (event: DragEndEvent) => {
    const { active, over } = event;
    setActiveOrder(null);

    if (!over) return;

    const order = orders.find((o) => o.id === active.id);
    if (!order) return;

    if (order.paymentStatus === 'awaiting_receipt' || order.paymentStatus === 'verification_pending') {
      return;
    }

    const targetStatus = over.id as string;

    if (['new', 'confirmed', 'preparing', 'ready', 'completed', 'cancelled'].includes(targetStatus)) {
      updateStatus({ id: order.id, status: targetStatus as OrderStatus });
    }
  };

  return (
    <DndContext
      sensors={sensors}
      onDragStart={handleDragStart}
      onDragEnd={handleDragEnd}
    >
      {/* Desktop: Compact Horizontal Multi-Lane Operations Board (>= 768px) */}
      <div
        ref={boardRef}
        className="hidden md:block w-full overflow-x-auto overflow-y-hidden pb-3 pt-1 overscroll-x-contain h-[calc(100vh-210px)] min-h-[580px]"
      >
        <div className="flex flex-nowrap gap-3.5 items-stretch min-w-max h-full pb-1">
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
              />
            );
          })}
        </div>
      </div>

      {/* Mobile: Single Active Lane + Horizontal Pipeline Selector (< 768px) */}
      <div className="block md:hidden space-y-3.5">
        {/* Scrollable Pipeline Chips */}
        <div className="flex items-center gap-1.5 overflow-x-auto pb-2 scrollbar-none">
          {KANBAN_COLUMNS.map((col) => {
            const count = getOrdersForColumn(col.id).length;
            const isActive = selectedMobileColumn === col.id;
            return (
              <button
                key={col.id}
                onClick={() => setSelectedMobileColumn(col.id)}
                className={cn(
                  'flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold whitespace-nowrap transition-all border shrink-0',
                  isActive
                    ? 'bg-brand-navy text-white border-brand-navy shadow-sm'
                    : 'bg-white text-brand-slate border-brand-border hover:bg-brand-bg'
                )}
              >
                <span className={cn('w-1.5 h-1.5 rounded-full', col.dotColor)} />
                <span>{col.shortTitle}</span>
                <span
                  className={cn(
                    'px-1.5 py-0.2 rounded-full text-[10px] font-bold',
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
        </div>

        {/* Active Mobile Stage Lane */}
        {(() => {
          const activeCol =
            KANBAN_COLUMNS.find((c) => c.id === selectedMobileColumn) || KANBAN_COLUMNS[0];
          const colOrders = getOrdersForColumn(activeCol.id);
          const isExpanded = Boolean(expandedColumns[activeCol.id]);
          const visibleOrders = isExpanded ? colOrders : colOrders.slice(0, DEFAULT_VISIBLE_COUNT);
          const remainingCount = colOrders.length - DEFAULT_VISIBLE_COUNT;

          return (
            <div
              className={cn(
                'rounded-xl border p-3.5 space-y-3',
                activeCol.laneBg || 'bg-slate-50/70',
                activeCol.laneBorder || 'border-brand-border'
              )}
            >
              <div className="flex items-center justify-between pb-2.5 border-b border-brand-border/60">
                <div>
                  <div className="flex items-center gap-2">
                    <span className={cn('w-2 h-2 rounded-full', activeCol.dotColor)} />
                    <h3 className="font-bold text-xs uppercase tracking-wider text-brand-navy">
                      {activeCol.title}
                    </h3>
                  </div>
                  <p className="text-[11px] text-brand-muted mt-0.5 pl-4">
                    {activeCol.description}
                  </p>
                </div>
                <span
                  className={cn(
                    'text-xs font-bold px-2 py-0.5 rounded-full shrink-0 ml-2',
                    activeCol.badgeBg,
                    activeCol.badgeText
                  )}
                >
                  {colOrders.length}
                </span>
              </div>

              <div className="space-y-2.5">
                {colOrders.length === 0 ? (
                  <div className="h-28 flex items-center justify-center rounded-lg border border-dashed border-brand-border/80 text-brand-muted text-xs text-center p-4">
                    No orders
                  </div>
                ) : (
                  <>
                    {visibleOrders.map((order) => (
                      <div
                        key={order.id}
                        onClick={() => openOrderDetail(order.id)}
                        className="cursor-pointer"
                      >
                        <OrderCardContent order={order} />
                      </div>
                    ))}

                    {/* View More / Show Less for Mobile */}
                    {colOrders.length > DEFAULT_VISIBLE_COUNT && (
                      <div className="pt-1">
                        {!isExpanded ? (
                          <button
                            type="button"
                            onClick={() => toggleColumnExpand(activeCol.id)}
                            className="w-full py-2 px-3 rounded-lg border border-brand-border bg-white hover:bg-brand-bg text-brand-navy hover:text-brand-primary text-xs font-semibold flex items-center justify-center gap-1.5 transition-all shadow-subtle"
                          >
                            <span>View {remainingCount} more</span>
                            <ChevronDown className="w-3.5 h-3.5 text-brand-muted" />
                          </button>
                        ) : (
                          <button
                            type="button"
                            onClick={() => toggleColumnExpand(activeCol.id)}
                            className="w-full py-2 px-3 rounded-lg border border-brand-border bg-white hover:bg-brand-bg text-brand-muted hover:text-brand-navy text-xs font-medium flex items-center justify-center gap-1.5 transition-all shadow-subtle"
                          >
                            <span>Show less</span>
                            <ChevronUp className="w-3.5 h-3.5 text-brand-muted" />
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
            <OrderCardContent order={activeOrder} isOverlay />
          </div>
        ) : null}
      </DragOverlay>
    </DndContext>
  );
}

function KanbanLane({
  column,
  orders,
  isExpanded,
  onToggleExpand,
  onCardClick,
}: {
  column: ColumnConfig;
  orders: Order[];
  isExpanded: boolean;
  onToggleExpand: () => void;
  onCardClick: (orderId: string) => void;
}) {
  const scrollRef = useRef<HTMLDivElement>(null);

  const { setNodeRef, isOver } = useDroppable({
    id: column.id,
    disabled: column.isSpecialPaymentLane,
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
        'w-[295px] min-w-[295px] shrink-0 flex flex-col rounded-xl border p-3 h-full overflow-hidden transition-colors',
        column.laneBg || 'bg-slate-50/70',
        column.laneBorder || 'border-brand-border',
        isOver && 'bg-brand-primary-light/30 border-brand-primary/40'
      )}
    >
      {/* Lane Header (Fixed at top of lane) */}
      <div className="shrink-0 flex flex-col gap-1 pb-2.5 mb-2 border-b border-brand-border/60">
        <div className="flex items-center justify-between">
          <div className="flex items-center gap-1.5 min-w-0">
            <span className={cn('w-2 h-2 rounded-full shrink-0', column.dotColor)} />
            <span className="font-bold text-xs uppercase tracking-wider text-brand-navy truncate">
              {column.title}
            </span>
          </div>
          <span
            className={cn(
              'text-xs font-bold px-2 py-0.5 rounded-full shrink-0 ml-1.5',
              column.badgeBg,
              column.badgeText
            )}
          >
            {orders.length}
          </span>
        </div>
        <p className="text-[11px] text-brand-muted truncate pl-3.5">
          {column.description}
        </p>
      </div>

      {/* Orders Body (Independently Vertically Scrollable per Lane) */}
      <div
        ref={scrollRef}
        className="flex-1 min-h-0 overflow-y-auto space-y-2.5 pr-1 scrollbar-none"
      >
        {orders.length === 0 ? (
          <div className="h-28 flex items-center justify-center rounded-lg border border-dashed border-brand-border/80 text-brand-muted text-xs text-center p-4">
            No orders
          </div>
        ) : (
          <>
            {visibleOrders.map((order) => (
              <SortableOrderCard
                key={order.id}
                order={order}
                onClick={() => onCardClick(order.id)}
              />
            ))}

            {/* View More / Show Less Button */}
            {orders.length > DEFAULT_VISIBLE_COUNT && (
              <div className="pt-1 pb-0.5">
                {!isExpanded ? (
                  <button
                    type="button"
                    onClick={onToggleExpand}
                    className="w-full py-1.5 px-3 rounded-lg border border-brand-border/80 bg-white/90 hover:bg-brand-bg text-brand-navy hover:text-brand-primary text-xs font-semibold flex items-center justify-center gap-1.5 transition-all shadow-subtle hover:border-brand-primary/40"
                  >
                    <span>View {remainingCount} more</span>
                    <ChevronDown className="w-3.5 h-3.5 text-brand-muted" />
                  </button>
                ) : (
                  <button
                    type="button"
                    onClick={handleShowLess}
                    className="w-full py-1.5 px-3 rounded-lg border border-brand-border/80 bg-white/90 hover:bg-brand-bg text-brand-muted hover:text-brand-navy text-xs font-medium flex items-center justify-center gap-1.5 transition-all shadow-subtle hover:border-brand-border"
                  >
                    <span>Show less</span>
                    <ChevronUp className="w-3.5 h-3.5 text-brand-muted" />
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
}: {
  order: Order;
  onClick: () => void;
}) {
  const isDraggable =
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
    disabled: !isDraggable,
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
        className="h-28 rounded-xl border-2 border-dashed border-brand-primary/50 bg-brand-primary-light/20 opacity-60"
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
      <OrderCardContent order={order} />
    </div>
  );
}

function OrderCardContent({
  order,
  isOverlay = false,
}: {
  order: Order;
  isOverlay?: boolean;
}) {
  const hasReceipt = Boolean(order.paymentReceiptPath);

  return (
    <div
      className={cn(
        'p-3 rounded-xl border border-brand-border bg-white shadow-subtle hover:shadow-card hover:border-brand-border-dark transition-all duration-150',
        order.paymentStatus === 'verification_pending' && 'border-amber-300 bg-amber-50/10',
        order.paymentStatus === 'awaiting_receipt' && 'border-slate-300 bg-slate-50/40',
        isOverlay && 'shadow-modal border-brand-primary'
      )}
    >
      {/* Top Meta: Order ID & Time */}
      <div className="flex items-center justify-between mb-1.5">
        <span className="font-bold text-xs text-brand-navy">
          {order.orderNumber}
        </span>
        <span className="flex items-center gap-1 text-[11px] text-brand-muted font-medium">
          <Clock className="w-3 h-3" />
          {timeAgo(order.createdAt)}
        </span>
      </div>

      {/* Customer Name & Location */}
      <div className="mb-2">
        <h4 className="font-semibold text-xs text-brand-slate leading-snug truncate">
          {order.customerName}
        </h4>
        <div className="flex items-center gap-1 text-[11px] text-brand-muted mt-0.5 truncate">
          <MapPin className="w-3 h-3 shrink-0 text-brand-muted" />
          <span>{order.area}</span>
        </div>
      </div>

      {/* Items Preview */}
      <div className="p-2 rounded-lg bg-brand-bg/80 border border-brand-border/40 text-[11px] text-brand-muted mb-2 line-clamp-2">
        {order.items.map((i) => `${i.quantity}× ${i.name}`).join(', ')}
      </div>

      {/* Payment Method & Status Information */}
      <div className="flex flex-wrap items-center gap-1.5 mb-2 text-[11px]">
        <span className="font-semibold text-[10px] uppercase tracking-wider text-brand-navy bg-slate-100 px-1.5 py-0.5 rounded border border-slate-200">
          {order.paymentMethod?.replace('_', ' ')}
        </span>
        <StatusBadge status={order.paymentStatus} className="text-[10px] py-0 px-1.5" />
        {hasReceipt ? (
          <span className="inline-flex items-center gap-0.5 text-[10px] font-medium text-emerald-700 bg-emerald-50 px-1.5 py-0.5 rounded border border-emerald-200">
            <Image className="w-2.5 h-2.5" />
            Receipt: Yes
          </span>
        ) : (
          <span className="inline-flex items-center gap-0.5 text-[10px] font-medium text-slate-500 bg-slate-50 px-1.5 py-0.5 rounded border border-slate-200">
            Receipt: No
          </span>
        )}
      </div>

      {/* Bottom Row: Source Channel & Total Amount */}
      <div className="flex items-center justify-between pt-2 border-t border-brand-border/60">
        <span className="inline-flex items-center gap-1 text-[10px] font-semibold text-status-success-text px-1.5 py-0.5 rounded bg-status-success-bg">
          <MessageSquare className="w-2.5 h-2.5" />
          WhatsApp
        </span>
        <span className="font-bold text-xs text-brand-primary">
          {formatPKR(order.total)}
        </span>
      </div>
    </div>
  );
}
