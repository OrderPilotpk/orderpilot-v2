import { useState } from 'react';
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
import { Order } from '../../types';
import { useOrders } from '../../hooks/useOrders';
import { useUIStore } from '../../store/ui.store';
import { useWorkspaceStore } from '../../store/workspace.store';
import {
  KITCHEN_LANES,
  KitchenLaneKey,
  KitchenLaneConfig,
  groupKitchenOrders,
  isKitchenVisibleOrder,
  isKitchenDraggable,
  validateKitchenTransition,
} from './kitchenOrderPolicy';
import { KitchenOrderCard } from './KitchenOrderCard';
import { SearchInput } from '../../components/shared/SearchInput';
import { Button } from '../../components/ui/button';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogDescription,
  DialogFooter,
} from '../../components/ui/dialog';
import {
  ChefHat,
  RotateCw,
  AlertTriangle,
  Clock,
} from 'lucide-react';
import { cn, formatPKR } from '../../lib/utils';

export function KitchenPage() {
  const [searchQuery, setSearchQuery] = useState('');
  const [activeOrder, setActiveOrder] = useState<Order | null>(null);
  const [orderToConfirm, setOrderToConfirm] = useState<Order | null>(null);
  const [isConfirmPending, setIsConfirmPending] = useState(false);

  const currentUser = useWorkspaceStore((state) => state.currentUser);
  const userRole = currentUser?.role || 'owner';
  const { openOrderDetail } = useUIStore();

  const {
    orders,
    isLoading,
    error,
    refetch,
    confirmOrderAsync,
    unconfirmOrderAsync,
    startPreparingAsync,
    markReadyAsync,
  } = useOrders({ pollingInterval: 10000 });

  const sensors = useSensors(
    useSensor(PointerSensor, {
      activationConstraint: {
        distance: 5,
      },
    })
  );

  // Filter orders by search query if present
  const queryFilteredOrders = orders.filter((order) => {
    if (!isKitchenVisibleOrder(order)) return false;
    if (!searchQuery.trim()) return true;
    const q = searchQuery.toLowerCase().trim();
    const orderNum = order.orderNumber?.toLowerCase() || '';
    const custName = order.customerName?.toLowerCase() || '';
    const tableNum = order.tableNumber?.toLowerCase() || '';
    const notes = order.notes?.toLowerCase() || '';
    const itemNames = order.items?.map((i) => i.name.toLowerCase()).join(' ') || '';
    return (
      orderNum.includes(q) ||
      custName.includes(q) ||
      tableNum.includes(q) ||
      notes.includes(q) ||
      itemNames.includes(q)
    );
  });

  const lanes = groupKitchenOrders(queryFilteredOrders);
  const totalActiveKitchenOrders = queryFilteredOrders.length;

  const handleDragStart = (event: DragStartEvent) => {
    const order = orders.find((o) => o.id === event.active.id);
    if (!order) return;
    if (!isKitchenDraggable(order)) {
      if (order.status === 'ready') {
        toast.error('Ready orders are read-only on the Kitchen screen.');
      } else {
        toast.error('This order cannot be moved on the Kitchen screen.');
      }
      return;
    }
    setActiveOrder(order);
  };

  const handleDragEnd = async (event: DragEndEvent) => {
    const { active, over } = event;
    setActiveOrder(null);

    if (!over) return;

    const order = orders.find((o) => o.id === active.id);
    if (!order) return;

    const targetLane = over.id as KitchenLaneKey;
    const validation = validateKitchenTransition(order, targetLane, userRole);

    if (!validation.allowed) {
      if (validation.reason) {
        toast.error(validation.reason);
      }
      return;
    }

    // 1. New -> To Prepare (Confirmed): Requires confirmation dialog first
    if (validation.requiresConfirmationModal && targetLane === 'to_prepare') {
      setOrderToConfirm(order);
      return;
    }

    // 2. To Prepare -> Preparing
    if (targetLane === 'preparing') {
      try {
        await startPreparingAsync(order.id);
        toast.success(`Order ${order.orderNumber} is preparing`);
      } catch (err: any) {
        toast.error(err.message || 'Failed to start preparation');
      }
      return;
    }

    // 3. Preparing -> Ready
    if (targetLane === 'ready') {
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
    const confirmedOrder = orderToConfirm;
    try {
      setIsConfirmPending(true);
      await confirmOrderAsync(confirmedOrder.id);
      setOrderToConfirm(null);

      // Trigger 8-second Quick Undo Toast for Owner/Manager only
      toast.success(`Order ${confirmedOrder.orderNumber} confirmed`, {
        duration: 8000,
        action:
          userRole !== 'operator'
            ? {
                label: 'Undo',
                onClick: async () => {
                  try {
                    await unconfirmOrderAsync({
                      id: confirmedOrder.id,
                      reason: 'Quick undo from Kitchen',
                    });
                    toast.success(`Order ${confirmedOrder.orderNumber} returned to New`);
                  } catch (err: any) {
                    toast.error(err.message || 'Failed to undo confirmation');
                  }
                },
              }
            : undefined,
      });
    } catch (err: any) {
      toast.error(err.message || 'Failed to confirm order');
    } finally {
      setIsConfirmPending(false);
    }
  };

  return (
    <div className="space-y-6">
      {/* Header & Status Bar */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <div className="flex items-center gap-2.5">
            <div className="w-10 h-10 rounded-xl bg-emerald-50 border border-emerald-200/70 flex items-center justify-center text-[#16A34A] shrink-0 shadow-xs">
              <ChefHat className="w-5 h-5 stroke-[2]" />
            </div>
            <div>
              <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
                Kitchen Screen
              </h1>
              <p className="text-xs sm:text-sm text-slate-500 mt-0.5">
                Drag tickets forward as food is prepared or click any card for details.
              </p>
            </div>
          </div>
        </div>

        {/* Live sync badge & manual refresh */}
        <div className="flex items-center gap-2.5 shrink-0 flex-wrap">
          <div className="flex items-center gap-2 px-3 py-1.5 rounded-xl bg-slate-50 border border-slate-200 text-xs">
            <span className="w-2 h-2 rounded-full bg-[#16A34A] animate-pulse" />
            <span className="text-slate-600 font-medium">Live Kitchen Queue:</span>
            <span className="font-bold text-slate-900">{totalActiveKitchenOrders}</span>
          </div>

          <Button
            variant="outline"
            size="sm"
            onClick={() => refetch()}
            disabled={isLoading}
            className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 font-semibold h-9 px-3 text-xs gap-1.5"
          >
            <RotateCw className={cn('w-3.5 h-3.5', isLoading && 'animate-spin')} />
            <span>Refresh</span>
          </Button>
        </div>
      </div>

      {/* Filter Ribbon */}
      <div className="max-w-md">
        <SearchInput
          value={searchQuery}
          onChange={(e) => setSearchQuery(e.target.value)}
          placeholder="Filter by ticket #, table, item, or note..."
        />
      </div>

      {/* Error state if backend retrieval failed */}
      {error && (
        <div className="p-4 rounded-2xl bg-rose-50 border border-rose-200 text-rose-800 text-sm flex items-center justify-between gap-4">
          <div className="flex items-center gap-2.5">
            <AlertTriangle className="w-5 h-5 text-rose-600 shrink-0" />
            <div>
              <p className="font-semibold text-rose-900">Failed to load kitchen tickets</p>
              <p className="text-xs text-rose-700">
                {(error as any)?.message || 'Could not communicate with the orders service.'}
              </p>
            </div>
          </div>
          <Button
            variant="outline"
            size="sm"
            onClick={() => refetch()}
            className="rounded-xl border-rose-200 text-rose-700 hover:bg-rose-100 font-semibold h-9 px-3 text-xs bg-white shrink-0"
          >
            <RotateCw className="w-3.5 h-3.5 mr-1" />
            Retry
          </Button>
        </div>
      )}

      {/* 4-Lane Drag & Drop Kitchen Board */}
      <DndContext sensors={sensors} onDragStart={handleDragStart} onDragEnd={handleDragEnd}>
        <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-4 items-start">
          {KITCHEN_LANES.map((lane) => {
            const laneOrders = lanes[lane.key] || [];

            return (
              <DroppableKitchenLane
                key={lane.key}
                column={lane}
                orders={laneOrders}
                onCardClick={(orderId) => openOrderDetail(orderId)}
              />
            );
          })}
        </div>

        <DragOverlay>
          {activeOrder ? (
            <div className="rotate-1 scale-102 opacity-95 pointer-events-none">
              <KitchenOrderCard order={activeOrder} isOverlay />
            </div>
          ) : null}
        </DragOverlay>
      </DndContext>

      {/* New -> To Prepare Confirmation Modal */}
      <Dialog
        open={Boolean(orderToConfirm)}
        onOpenChange={(open) => !open && setOrderToConfirm(null)}
      >
        <DialogContent className="max-w-md p-6 rounded-2xl">
          <DialogHeader>
            <DialogTitle className="text-base font-bold text-slate-900">
              Confirm Order {orderToConfirm?.orderNumber}
            </DialogTitle>
            <DialogDescription className="text-xs text-slate-500 mt-1">
              Confirm order for <strong>{orderToConfirm?.customerName || 'Walk-in'}</strong>{' '}
              ({formatPKR(orderToConfirm?.total || 0)}). This moves the ticket to{' '}
              <strong>To Prepare</strong> for the kitchen line.
            </DialogDescription>
          </DialogHeader>

          <DialogFooter className="gap-2 sm:gap-0 pt-4 border-t border-slate-100">
            <Button
              variant="outline"
              size="sm"
              onClick={() => setOrderToConfirm(null)}
              disabled={isConfirmPending}
              className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 font-semibold h-10 px-4 text-xs"
            >
              Cancel
            </Button>
            <Button
              size="sm"
              disabled={isConfirmPending}
              onClick={handleModalConfirmOrder}
              className="rounded-xl font-semibold h-10 px-4 text-xs bg-[#16A34A] hover:bg-[#15803D] text-white"
            >
              {isConfirmPending ? 'Confirming...' : 'Yes, Confirm Order'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}

function DroppableKitchenLane({
  column,
  orders,
  onCardClick,
}: {
  column: KitchenLaneConfig;
  orders: Order[];
  onCardClick: (orderId: string) => void;
}) {
  const { setNodeRef, isOver } = useDroppable({
    id: column.key,
  });

  return (
    <div
      ref={setNodeRef}
      className={cn(
        'flex flex-col rounded-2xl border p-3.5 min-h-[520px] transition-colors',
        'bg-slate-100/70 border-slate-200/80',
        isOver && 'bg-emerald-50/40 border-[#16A34A]/50 ring-2 ring-[#16A34A]/20'
      )}
    >
      {/* Column Header */}
      <div className="flex items-center justify-between pb-3 mb-3 border-b border-slate-200/60">
        <div className="flex items-center gap-2 min-w-0">
          <span className={cn('w-2.5 h-2.5 rounded-full border shrink-0', column.badgeBg, column.color)} />
          <h3 className="font-bold text-sm text-slate-800 tracking-tight truncate">
            {column.label}
          </h3>
        </div>
        <span
          className={cn(
            'text-xs font-bold px-2 py-0.5 rounded-full border shrink-0',
            column.badgeBg,
            column.badgeText
          )}
        >
          {orders.length}
        </span>
      </div>

      {/* Order Cards Container */}
      <div className="space-y-3 flex-1 overflow-y-auto max-h-[calc(100vh-280px)] pr-0.5">
        {orders.length === 0 ? (
          <div className="h-40 flex flex-col items-center justify-center text-center p-4 border border-dashed border-slate-300/80 rounded-xl bg-white/40 text-slate-400">
            <Clock className="w-6 h-6 stroke-[1.5] mb-1 text-slate-300" />
            <p className="text-xs font-medium">No tickets in this stage</p>
          </div>
        ) : (
          orders.map((order) => (
            <SortableKitchenOrderCard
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

function SortableKitchenOrderCard({
  order,
  onClick,
}: {
  order: Order;
  onClick: () => void;
}) {
  const isDraggable = isKitchenDraggable(order);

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
    transform: CSS.Translate.toString(transform),
    transition,
  };

  return (
    <div
      ref={setNodeRef}
      style={style}
      {...attributes}
      {...listeners}
      className="touch-none"
    >
      <KitchenOrderCard
        order={order}
        onClick={onClick}
        isDragging={isDragging}
        isDraggable={isDraggable}
      />
    </div>
  );
}
