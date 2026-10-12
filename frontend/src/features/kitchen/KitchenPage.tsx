import { useState, useEffect } from 'react';
import { toast } from 'sonner';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import {
  DndContext,
  DragOverlay,
  useSensor,
  useSensors,
  PointerSensor,
  DragStartEvent,
  DragEndEvent,
  useDroppable,
  useDraggable,
} from '@dnd-kit/core';
import { CSS } from '@dnd-kit/utilities';
import { kitchenApi, KitchenOrder } from '../../api/kitchen.api';
import { ordersApi } from '../../api/orders.api';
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
import { KitchenTicketDrawer } from './KitchenTicketDrawer';
import { SearchInput } from '../../components/shared/SearchInput';
import { Button } from '../../components/ui/button';
import {
  ChefHat,
  RotateCw,
  AlertTriangle,
  Clock,
  Sparkles,
} from 'lucide-react';
import { cn } from '../../lib/utils';

export function KitchenPage() {
  const [searchQuery, setSearchQuery] = useState('');
  const [activeOrder, setActiveOrder] = useState<KitchenOrder | null>(null);
  const [selectedTicket, setSelectedTicket] = useState<KitchenOrder | null>(null);

  const queryClient = useQueryClient();
  const { currentWorkspace, currentUser } = useWorkspaceStore();
  const userRole = currentUser?.role || 'owner';
  const businessId = currentWorkspace?.id;

  const [isVisible, setIsVisible] = useState(() =>
    typeof document !== 'undefined' ? document.visibilityState === 'visible' : true
  );

  const kitchenQuery = useQuery({
    queryKey: ['kitchen-orders', businessId],
    queryFn: kitchenApi.list,
    enabled: !!businessId,
    refetchInterval: isVisible ? 3000 : false,
  });

  const orders = kitchenQuery.data ?? [];
  const isLoading = kitchenQuery.isLoading;
  const error = kitchenQuery.error;
  const refetch = kitchenQuery.refetch;

  useEffect(() => {
    setSelectedTicket((ticket) => ticket ? orders.find((order) => order.id === ticket.id) ?? null : null);
  }, [orders]);

  useEffect(() => {
    const handleVisibilityChange = () => {
      const visible = document.visibilityState === 'visible';
      setIsVisible(visible);
      if (visible) {
        kitchenQuery.refetch();
      }
    };
    document.addEventListener('visibilitychange', handleVisibilityChange);
    return () => {
      document.removeEventListener('visibilitychange', handleVisibilityChange);
    };
  }, [kitchenQuery]);

  const invalidateKitchenAndOrders = () => {
    queryClient.invalidateQueries({ queryKey: ['kitchen-orders'] });
    queryClient.invalidateQueries({ queryKey: ['orders'] });
  };

  const startPreparingMutation = useMutation({
    mutationFn: (id: string) => ordersApi.startPreparing(id),
    onSuccess: invalidateKitchenAndOrders,
  });

  const markReadyMutation = useMutation({
    mutationFn: (id: string) => ordersApi.markReady(id),
    onSuccess: invalidateKitchenAndOrders,
  });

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
    const tableNum = order.tableNumber?.toLowerCase() || '';
    const notes = order.orderNote?.toLowerCase() || '';
    const itemNames = order.items?.map((i) => i.name.toLowerCase()).join(' ') || '';
    return (
      orderNum.includes(q) ||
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
      toast.error('This ticket cannot be moved on the Kitchen screen.');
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

    // To Prepare -> Preparing
    if (targetLane === 'preparing') {
      try {
        await startPreparingMutation.mutateAsync(order.id);
        toast.success(`Order ${order.orderNumber} is preparing`);
      } catch (err: any) {
        toast.error(err.message || 'Failed to start preparation');
      }
      return;
    }

    // Preparing -> Ready
    if (targetLane === 'ready') {
      try {
        await markReadyMutation.mutateAsync(order.id);
        toast.success(`Order ${order.orderNumber} marked ready`);
      } catch (err: any) {
        toast.error(err.message || 'Failed to mark order ready');
      }
      return;
    }
  };

  return (
    <div className="space-y-5 pb-12">
      {/* Header Banner */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-white p-5 rounded-3xl border border-slate-200/80 shadow-sm">
        <div className="flex items-center gap-3">
          <div className="w-12 h-12 rounded-2xl bg-slate-900 text-white flex items-center justify-center shadow-md shadow-slate-900/10">
            <ChefHat className="w-6 h-6" />
          </div>
          <div>
            <div className="flex items-center gap-2">
              <h1 className="text-xl font-bold text-slate-900 tracking-tight">Kitchen Screen</h1>
              <span className="flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200">
                <span className="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse" />
                Auto-refreshing (3s)
              </span>
            </div>
            <p className="text-xs text-slate-500 mt-0.5">
              Dedicated food-preparation queue • {totalActiveKitchenOrders} active ticket{totalActiveKitchenOrders === 1 ? '' : 's'}
            </p>
          </div>
        </div>

        <div className="flex items-center gap-2.5">
          <div className="w-full sm:w-64">
            <SearchInput
              value={searchQuery}
              onChange={(e) => setSearchQuery(e.target.value)}
              placeholder="Filter by #, table, item..."
            />
          </div>
          <Button
            variant="outline"
            size="sm"
            onClick={() => refetch()}
            disabled={isLoading}
            className="rounded-2xl border-slate-200 text-slate-700 hover:bg-slate-50 font-semibold h-10 px-3.5 text-xs shrink-0"
          >
            <RotateCw className={cn('w-3.5 h-3.5 mr-1.5', isLoading && 'animate-spin')} />
            Refresh
          </Button>
        </div>
      </div>

      {/* Error state if query fails */}
      {error && (
        <div className="rounded-2xl bg-rose-50 border border-rose-200 p-4 flex items-center justify-between gap-3">
          <div className="flex items-center gap-2.5">
            <AlertTriangle className="w-5 h-5 text-rose-600 shrink-0" />
            <div>
              <p className="font-semibold text-rose-900">Failed to load kitchen tickets</p>
              <p className="text-xs text-rose-700">
                {(error as any)?.message || 'Could not communicate with the kitchen service.'}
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

      {/* Three-lane food preparation board */}
      <DndContext sensors={sensors} onDragStart={handleDragStart} onDragEnd={handleDragEnd}>
        <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4 items-start">
          {KITCHEN_LANES.map((lane) => {
            const laneOrders = lanes[lane.key] || [];

            return (
              <DroppableKitchenLane
                key={lane.key}
                column={lane}
                orders={laneOrders}
                onCardClick={(order) => setSelectedTicket(order)}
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

      {/* Dedicated Kitchen Ticket Drawer */}
      <KitchenTicketDrawer
        order={selectedTicket}
        open={Boolean(selectedTicket)}
        onClose={() => setSelectedTicket(null)}
        onStartPreparing={async (order) => {
          try {
            await startPreparingMutation.mutateAsync(order.id);
            setSelectedTicket((curr) => curr ? { ...curr, status: 'preparing' } : null);
            toast.success(`Order ${order.orderNumber} is preparing`);
          } catch (err: any) {
            toast.error(err.message || 'Failed to start preparation');
          }
        }}
        onMarkReady={async (order) => {
          try {
            await markReadyMutation.mutateAsync(order.id);
            setSelectedTicket((curr) => curr ? { ...curr, status: 'ready' } : null);
            toast.success(`Order ${order.orderNumber} marked ready`);
          } catch (err: any) {
            toast.error(err.message || 'Failed to mark order ready');
          }
        }}
        isActionPending={
          startPreparingMutation.isPending ||
          markReadyMutation.isPending
        }
      />

    </div>
  );
}

function DroppableKitchenLane({
  column,
  orders,
  onCardClick,
}: {
  column: KitchenLaneConfig;
  orders: KitchenOrder[];
  onCardClick: (order: KitchenOrder) => void;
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
            <DraggableKitchenOrderCard
              key={order.id}
              order={order}
              onClick={() => onCardClick(order)}
            />
          ))
        )}
      </div>
    </div>
  );
}

function DraggableKitchenOrderCard({
  order,
  onClick,
}: {
  order: KitchenOrder;
  onClick: () => void;
}) {
  const isDraggable = isKitchenDraggable(order);

  const {
    attributes,
    listeners,
    setNodeRef,
    transform,
    isDragging,
  } = useDraggable({
    id: order.id,
    disabled: !isDraggable,
  });

  const style = transform
    ? {
        transform: CSS.Translate.toString(transform),
      }
    : undefined;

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
