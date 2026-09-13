import { useState } from 'react';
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
import { Clock, MapPin, MessageSquare } from 'lucide-react';
import { cn } from '../../lib/utils';

interface ColumnConfig {
  id: OrderStatus;
  title: string;
  badgeBg: string;
  badgeText: string;
}

const KANBAN_COLUMNS: ColumnConfig[] = [
  {
    id: 'new',
    title: 'New',
    badgeBg: 'bg-blue-50',
    badgeText: 'text-blue-700',
  },
  {
    id: 'confirmed',
    title: 'Confirmed',
    badgeBg: 'bg-emerald-50',
    badgeText: 'text-emerald-700',
  },
  {
    id: 'preparing',
    title: 'Preparing',
    badgeBg: 'bg-amber-50',
    badgeText: 'text-amber-700',
  },
  {
    id: 'ready',
    title: 'Ready',
    badgeBg: 'bg-purple-50',
    badgeText: 'text-purple-700',
  },
  {
    id: 'completed',
    title: 'Completed',
    badgeBg: 'bg-slate-100',
    badgeText: 'text-slate-700',
  },
];

export function OrdersKanban({ searchQuery = '' }: { searchQuery?: string }) {
  const { orders, updateStatus } = useOrders();
  const { openOrderDetail } = useUIStore();
  const { isDateInFilter } = useDateFilterStore();
  const [activeOrder, setActiveOrder] = useState<Order | null>(null);

  const sensors = useSensors(
    useSensor(PointerSensor, {
      activationConstraint: {
        distance: 5,
      },
    })
  );

  const filteredOrders = orders.filter((o) => {
    if (o.status === 'cancelled') return false; // Cancelled orders shown in Table filter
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

  const handleDragStart = (event: DragStartEvent) => {
    const order = orders.find((o) => o.id === event.active.id);
    if (order) setActiveOrder(order);
  };

  const handleDragEnd = (event: DragEndEvent) => {
    const { active, over } = event;
    setActiveOrder(null);

    if (!over) return;

    const orderId = active.id as string;
    const targetStatus = over.id as OrderStatus;

    if (KANBAN_COLUMNS.some((col) => col.id === targetStatus)) {
      updateStatus({ id: orderId, status: targetStatus });
    }
  };

  return (
    <DndContext
      sensors={sensors}
      onDragStart={handleDragStart}
      onDragEnd={handleDragEnd}
    >
      <div className="grid grid-cols-1 md:grid-cols-3 lg:grid-cols-5 gap-4 items-start overflow-x-auto pb-4">
        {KANBAN_COLUMNS.map((column) => {
          const colOrders = filteredOrders.filter((o) => o.status === column.id);
          return (
            <KanbanLane
              key={column.id}
              column={column}
              orders={colOrders}
              onCardClick={openOrderDetail}
            />
          );
        })}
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
  onCardClick,
}: {
  column: ColumnConfig;
  orders: Order[];
  onCardClick: (orderId: string) => void;
}) {
  const { setNodeRef, isOver } = useDroppable({
    id: column.id,
  });

  return (
    <div
      ref={setNodeRef}
      className={cn(
        'flex flex-col rounded-xl border border-brand-border bg-slate-50/70 p-3 min-h-[560px] transition-colors',
        isOver && 'bg-brand-primary-light/30 border-brand-primary/40'
      )}
    >
      {/* Lane Header */}
      <div className="flex items-center justify-between pb-3 mb-2 border-b border-brand-border/60">
        <span className="font-bold text-xs uppercase tracking-wider text-brand-navy">
          {column.title}
        </span>
        <span
          className={cn(
            'text-xs font-bold px-2 py-0.5 rounded-full',
            column.badgeBg,
            column.badgeText
          )}
        >
          {orders.length}
        </span>
      </div>

      {/* Lane Cards */}
      <div className="space-y-3 flex-1">
        {orders.length === 0 ? (
          <div className="h-28 flex items-center justify-center rounded-lg border border-dashed border-brand-border/80 text-brand-muted text-xs text-center p-4">
            No orders
          </div>
        ) : (
          orders.map((order) => (
            <SortableOrderCard
              key={order.id}
              order={order}
              onClick={() => onCardClick(order.id)}
            />
          ))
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
  const {
    attributes,
    listeners,
    setNodeRef,
    transform,
    transition,
    isDragging,
  } = useSortable({ id: order.id });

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
      {...attributes}
      {...listeners}
      onClick={onClick}
      className="cursor-grab active:cursor-grabbing focus:outline-none"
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
  const totalItemCount = order.items.reduce((sum, item) => sum + item.quantity, 0);

  return (
    <div
      className={cn(
        'p-3.5 rounded-xl border border-brand-border bg-white shadow-subtle hover:shadow-card hover:border-brand-border-dark transition-all duration-150',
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

      {/* Bottom Row: Item Count & Total Amount */}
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
