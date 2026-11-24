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
import { RotateCw, AlertTriangle } from 'lucide-react';
import { ticketNextAction } from './kitchenTicketUi';
import { cn } from '../../lib/utils';

export function KitchenPage() {
  const [searchQuery, setSearchQuery] = useState('');
  const [activeOrder, setActiveOrder] = useState<KitchenOrder | null>(null);
  const [selectedTicket, setSelectedTicket] = useState<KitchenOrder | null>(null);
  const [advancingId, setAdvancingId] = useState<string | null>(null);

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

  // The one next step on a ticket uses the same rules as dragging it (role and forward-only checks) and the same calls.
  const advanceTicket = async (order: KitchenOrder) => {
    const next = ticketNextAction(order.status);
    if (!next) return;
    const targetLane: KitchenLaneKey = next.target === 'preparing' ? 'preparing' : 'ready';
    const validation = validateKitchenTransition(order, targetLane, userRole);
    if (!validation.allowed) {
      if (validation.reason) toast.error(validation.reason);
      return;
    }
    setAdvancingId(order.id);
    try {
      if (targetLane === 'preparing') {
        await startPreparingMutation.mutateAsync(order.id);
        toast.success(`Order ${order.orderNumber} is preparing`);
      } else {
        await markReadyMutation.mutateAsync(order.id);
        toast.success(`Order ${order.orderNumber} marked ready`);
      }
    } catch (err: any) {
      toast.error(err.message || (targetLane === 'preparing' ? 'Failed to start preparation' : 'Failed to mark order ready'));
    } finally {
      setAdvancingId(null);
    }
  };

  return (
    <div className="space-y-5 pb-12">
      <header className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div className="min-w-0">
          <h1 className="text-2xl font-semibold text-ink">Kitchen</h1>
          <p className="mt-1 text-base text-ink-muted" data-testid="kitchen-summary">
            {totalActiveKitchenOrders} ticket{totalActiveKitchenOrders === 1 ? '' : 's'} in the kitchen · updates every 3 seconds
          </p>
        </div>
        <div className="flex items-center gap-2">
          <div className="min-w-0 flex-1 sm:w-72 sm:flex-none">
            <SearchInput
              value={searchQuery}
              onChange={(e) => setSearchQuery(e.target.value)}
              placeholder="Order number, table or dish"
              aria-label="Search kitchen tickets"
            />
          </div>
          <Button variant="outline" onClick={() => refetch()} disabled={isLoading} className="h-11 shrink-0 gap-2 sm:h-10">
            <RotateCw className={cn('h-4 w-4', isLoading && 'animate-spin')} aria-hidden="true" />
            Refresh
          </Button>
        </div>
      </header>

      {error && (
        <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-danger/30 bg-danger-soft p-4">
          <div className="flex items-start gap-2.5">
            <AlertTriangle className="mt-0.5 h-5 w-5 shrink-0 text-danger" aria-hidden="true" />
            <div>
              <p className="font-semibold text-ink">The kitchen tickets could not be loaded</p>
              <p className="text-sm text-ink-muted">
                {(error as any)?.message || 'Check the connection. The board tries again every 3 seconds.'}
              </p>
            </div>
          </div>
          <Button variant="outline" onClick={() => refetch()} className="h-11 shrink-0 gap-2 sm:h-10">
            <RotateCw className="h-4 w-4" aria-hidden="true" />
            Try again
          </Button>
        </div>
      )}

      <DndContext sensors={sensors} onDragStart={handleDragStart} onDragEnd={handleDragEnd}>
        <div className="grid grid-cols-1 items-start gap-4 md:grid-cols-2 xl:grid-cols-3">
          {KITCHEN_LANES.map((lane) => (
            <DroppableKitchenLane
              key={lane.key}
              column={lane}
              orders={lanes[lane.key] || []}
              onCardClick={(order) => setSelectedTicket(order)}
              onAdvance={advanceTicket}
              advancingId={advancingId}
            />
          ))}
        </div>

        <DragOverlay>
          {activeOrder ? (
            <div className="pointer-events-none opacity-95">
              <KitchenOrderCard order={activeOrder} isOverlay />
            </div>
          ) : null}
        </DragOverlay>
      </DndContext>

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

const LANE_EMPTY: Record<KitchenLaneKey, string> = {
  to_prepare: 'Confirmed orders appear here.',
  preparing: 'Tickets you start preparing appear here.',
  ready: 'Finished tickets wait here for service, pick-up or the rider.',
};

function DroppableKitchenLane({
  column,
  orders,
  onCardClick,
  onAdvance,
  advancingId,
}: {
  column: KitchenLaneConfig;
  orders: KitchenOrder[];
  onCardClick: (order: KitchenOrder) => void;
  onAdvance: (order: KitchenOrder) => void;
  advancingId: string | null;
}) {
  const { setNodeRef, isOver } = useDroppable({
    id: column.key,
  });

  return (
    <section
      ref={setNodeRef}
      aria-label={`${column.label}, ${orders.length} ticket${orders.length === 1 ? '' : 's'}`}
      className={cn(
        'flex flex-col rounded-xl border bg-counter p-3',
        isOver ? 'border-accent ring-2 ring-accent/20' : 'border-line',
      )}
    >
      <header className="mb-3 flex items-baseline justify-between gap-2 border-b border-line px-1 pb-2">
        <h2 className="text-base font-semibold text-ink">{column.label}</h2>
        <span className="text-base font-semibold tabular-nums text-ink-muted">{orders.length}</span>
      </header>

      <div className="flex-1 space-y-3">
        {orders.length === 0 ? (
          <p className="rounded-lg border border-dashed border-line-strong px-4 py-8 text-center text-sm text-ink-muted">
            {LANE_EMPTY[column.key]}
          </p>
        ) : (
          orders.map((order) => (
            <DraggableKitchenOrderCard
              key={order.id}
              order={order}
              onClick={() => onCardClick(order)}
              onAdvance={onAdvance}
              advancePending={advancingId === order.id}
            />
          ))
        )}
      </div>
    </section>
  );
}

function DraggableKitchenOrderCard({
  order,
  onClick,
  onAdvance,
  advancePending,
}: {
  order: KitchenOrder;
  onClick: () => void;
  onAdvance: (order: KitchenOrder) => void;
  advancePending: boolean;
}) {
  const isDraggable = isKitchenDraggable(order);

  const {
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

  // Only pointer listeners are spread: the card is not one big focusable button. Keyboard users use the next-step button.
  return (
    <div ref={setNodeRef} style={style} {...listeners} className="touch-pan-y">
      <KitchenOrderCard
        order={order}
        onClick={onClick}
        onAdvance={onAdvance}
        advancePending={advancePending}
        isDragging={isDragging}
        isDraggable={isDraggable}
      />
    </div>
  );
}
