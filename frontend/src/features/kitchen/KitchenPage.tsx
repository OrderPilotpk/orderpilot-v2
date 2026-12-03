import { useState, useEffect, useRef } from 'react';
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
import { useInAppShell } from '../../components/layout/appShellContext';
import {
  KITCHEN_LANES,
  KitchenLaneKey,
  KitchenLaneConfig,
  groupKitchenOrders,
  isKitchenVisibleOrder,
  isKitchenDraggable,
  validateKitchenTransition,
} from './kitchenOrderPolicy';
import { AllDayPrepPanel, KitchenOrderCard } from './KitchenOrderCard';
import { KitchenTicketDrawer } from './KitchenTicketDrawer';
import { KitchenDisplaysSection } from '../settings/KitchenDisplaysSection';
import { SearchInput } from '../../components/shared/SearchInput';
import { Button } from '../../components/ui/button';
import { RotateCw, AlertTriangle, ClipboardList, Clock, Volume2, VolumeX, Monitor, ChefHat } from 'lucide-react';
import { ticketAgeMinutes, ticketAgeTone, ticketNextAction } from './kitchenTicketUi';
import { computeAllDayItems, playNewTicketChime, useKitchenPrepChecklist } from './kitchenPrepState';
import { cn } from '../../lib/utils';

export function KitchenPage() {
  const inAppShell = useInAppShell();
  const [searchQuery, setSearchQuery] = useState('');
  const [activeOrder, setActiveOrder] = useState<KitchenOrder | null>(null);
  const [selectedTicket, setSelectedTicket] = useState<KitchenOrder | null>(null);
  const [advancingId, setAdvancingId] = useState<string | null>(null);
  const [showAllDay, setShowAllDay] = useState(false);
  const [lateOnly, setLateOnly] = useState(false);
  const [soundEnabled, setSoundEnabled] = useState(
    () => typeof window !== 'undefined' && typeof window.localStorage?.getItem === 'function' && window.localStorage.getItem('orderpilot_kitchen_sound') === 'on',
  );
  const seenConfirmedIds = useRef(new Set<string>());
  const hasBaseline = useRef(false);

  const queryClient = useQueryClient();
  const { currentWorkspace, currentUser } = useWorkspaceStore();
  const userRole = currentUser?.role || 'owner';
  const businessId = currentWorkspace?.id;
  const canManageKitchenDisplays = ['owner', 'manager'].includes(String(currentUser?.role || '').toLowerCase());
  const [activeTab, setActiveTab] = useState<'board' | 'displays'>(() => {
    if (typeof window === 'undefined') return 'board';
    return new URLSearchParams(window.location.search).get('tab') === 'displays' ? 'displays' : 'board';
  });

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
  const { checkedByOrder, toggleItem } = useKitchenPrepChecklist(businessId, orders);

  useEffect(() => {
    setSelectedTicket((ticket) => ticket ? orders.find((order) => order.id === ticket.id) ?? null : null);
  }, [orders]);

  useEffect(() => {
    if (!kitchenQuery.isSuccess) return;
    const confirmedIds = orders.filter((o) => o.status === 'confirmed').map((o) => o.id);
    if (!hasBaseline.current) {
      confirmedIds.forEach((id) => seenConfirmedIds.current.add(id));
      hasBaseline.current = true;
      return;
    }
    const newIds = confirmedIds.filter((id) => !seenConfirmedIds.current.has(id));
    if (newIds.length > 0) {
      newIds.forEach((id) => seenConfirmedIds.current.add(id));
      if (soundEnabled) {
        playNewTicketChime();
      }
    }
  }, [kitchenQuery.isSuccess, orders, soundEnabled]);

  const toggleSound = () => {
    const next = !soundEnabled;
    setSoundEnabled(next);
    if (typeof window !== 'undefined' && typeof window.localStorage?.setItem === 'function') {
      window.localStorage.setItem('orderpilot_kitchen_sound', next ? 'on' : 'off');
    }
  };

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

  // Filter orders by search query and optional late-only urgency filter
  const searchMatchedOrders = orders.filter((order) => {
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

  const lateCount = searchMatchedOrders.filter((order) => {
    if (order.status === 'ready') return false;
    return ticketAgeTone(ticketAgeMinutes(order.placedAt || order.createdAt), order.status) === 'danger';
  }).length;

  useEffect(() => {
    if (lateOnly && lateCount === 0) setLateOnly(false);
  }, [lateOnly, lateCount]);

  const queryFilteredOrders = lateOnly
    ? searchMatchedOrders.filter(
        (order) =>
          order.status !== 'ready' &&
          ticketAgeTone(ticketAgeMinutes(order.placedAt || order.createdAt), order.status) === 'danger',
      )
    : searchMatchedOrders;

  const allDayItems = computeAllDayItems(searchMatchedOrders, checkedByOrder);
  const allDayRemainingCount = allDayItems.reduce((sum, item) => sum + item.remaining, 0);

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
    <div className={cn('pb-12', inAppShell ? 'space-y-3' : 'space-y-5')}>
      <header className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        {!inAppShell && (
          <div className="min-w-0">
            <h1 className="text-2xl font-semibold text-ink">Kitchen</h1>
            <p className="mt-1 text-base text-ink-muted" data-testid="kitchen-summary">
              {totalActiveKitchenOrders} ticket{totalActiveKitchenOrders === 1 ? '' : 's'} in the kitchen · updates every 3 seconds
            </p>
          </div>
        )}
        <div className={cn('flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center', inAppShell && 'w-full sm:justify-between')}>
          <div className="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center sm:min-w-0 sm:flex-1">
            {canManageKitchenDisplays && (
              <div
                role="tablist"
                aria-label="Kitchen views"
                className="grid w-full grid-cols-2 items-center rounded-lg border border-line bg-paper p-1 sm:inline-flex sm:h-10 sm:w-auto sm:shrink-0"
              >
                <button
                  type="button"
                  role="tab"
                  aria-selected={activeTab === 'board'}
                  onClick={() => setActiveTab('board')}
                  className={cn(
                    'inline-flex h-full items-center justify-center gap-1.5 rounded-md px-2.5 sm:px-3 text-sm font-medium transition-colors',
                    activeTab === 'board' ? 'bg-counter text-ink font-semibold' : 'text-ink-muted hover:text-ink',
                  )}
                >
                  <ChefHat className="h-4 w-4 shrink-0 stroke-[1.75]" aria-hidden="true" />
                  <span>Preparation</span>
                </button>
                <button
                  type="button"
                  role="tab"
                  aria-selected={activeTab === 'displays'}
                  onClick={() => setActiveTab('displays')}
                  className={cn(
                    'inline-flex h-full items-center justify-center gap-1.5 rounded-md px-2.5 sm:px-3 text-sm font-medium transition-colors',
                    activeTab === 'displays' ? 'bg-counter text-ink font-semibold' : 'text-ink-muted hover:text-ink',
                  )}
                >
                  <Monitor className="h-4 w-4 shrink-0 stroke-[1.75]" aria-hidden="true" />
                  <span>Kitchen displays</span>
                </button>
              </div>
            )}
            {activeTab === 'board' && (
              <div className={cn('w-full', inAppShell ? 'sm:max-w-sm sm:flex-1' : 'sm:w-72 sm:flex-none')}>
                <SearchInput
                  value={searchQuery}
                  onChange={(e) => setSearchQuery(e.target.value)}
                  placeholder="Order number, table or dish"
                  aria-label="Search kitchen tickets"
                />
              </div>
            )}
          </div>
          {activeTab === 'board' && (
            <div className="flex flex-wrap items-center gap-2">
              <Button
                type="button"
                variant={showAllDay ? 'default' : 'outline'}
                onClick={() => setShowAllDay((v) => !v)}
                aria-pressed={showAllDay}
                className="h-11 shrink-0 gap-1.5 sm:h-10"
              >
                <ClipboardList className="h-4 w-4 stroke-[1.75]" aria-hidden="true" />
                <span>All day</span>
                {allDayRemainingCount > 0 && (
                  <span
                    className={cn(
                      'rounded-full px-1.5 py-0.5 text-xs font-semibold tabular-nums',
                      showAllDay ? 'bg-accent-on/20 text-accent-on' : 'bg-counter text-ink',
                    )}
                  >
                    {allDayRemainingCount}
                  </span>
                )}
              </Button>

              {lateCount > 0 && (
                <Button
                  type="button"
                  variant="outline"
                  onClick={() => setLateOnly((v) => !v)}
                  aria-pressed={lateOnly}
                  className={cn(
                    'h-11 shrink-0 gap-1.5 sm:h-10',
                    lateOnly
                      ? 'border-danger/40 bg-danger-soft text-danger hover:bg-danger-soft hover:text-danger'
                      : 'border-danger/30 text-danger hover:bg-danger-soft hover:text-danger',
                  )}
                >
                  <Clock className="h-4 w-4 stroke-[1.75]" aria-hidden="true" />
                  <span className="tabular-nums">{lateCount} late</span>
                </Button>
              )}

              <Button
                type="button"
                variant="outline"
                onClick={toggleSound}
                aria-pressed={soundEnabled}
                aria-label={soundEnabled ? 'Turn kitchen sound off' : 'Turn kitchen sound on'}
                title={soundEnabled ? 'Sound alert on' : 'Sound alert off'}
                className={cn(
                  'h-11 w-11 shrink-0 px-0 sm:h-10 sm:w-10',
                  soundEnabled && 'border-accent/40 bg-accent-soft text-accent-strong hover:bg-accent-soft',
                )}
              >
                {soundEnabled ? <Volume2 className="h-4 w-4 stroke-[1.75]" aria-hidden="true" /> : <VolumeX className="h-4 w-4 stroke-[1.75]" aria-hidden="true" />}
              </Button>
            </div>
          )}
        </div>
      </header>

      {canManageKitchenDisplays && activeTab === 'displays' ? (
        <section className="rounded-xl border border-line bg-paper p-5 sm:p-6">
          <KitchenDisplaysSection />
        </section>
      ) : (
        <>
          {showAllDay && (
            <AllDayPrepPanel items={allDayItems} remainingCount={allDayRemainingCount} />
          )}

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
                  checkedByOrder={checkedByOrder}
                  onToggleItem={toggleItem}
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
        </>
      )}

      <KitchenTicketDrawer
        order={selectedTicket}
        open={Boolean(selectedTicket)}
        onClose={() => setSelectedTicket(null)}
        checkedItemIds={selectedTicket ? checkedByOrder[selectedTicket.id] : []}
        onToggleItem={toggleItem}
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
  checkedByOrder,
  onToggleItem,
}: {
  column: KitchenLaneConfig;
  orders: KitchenOrder[];
  onCardClick: (order: KitchenOrder) => void;
  onAdvance: (order: KitchenOrder) => void;
  advancingId: string | null;
  checkedByOrder: Record<string, string[]>;
  onToggleItem: (orderId: string, itemId: string) => void;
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
              checkedItemIds={checkedByOrder[order.id]}
              onToggleItem={onToggleItem}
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
  checkedItemIds,
  onToggleItem,
}: {
  order: KitchenOrder;
  onClick: () => void;
  onAdvance: (order: KitchenOrder) => void;
  advancePending: boolean;
  checkedItemIds?: string[];
  onToggleItem: (orderId: string, itemId: string) => void;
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
        checkedItemIds={checkedItemIds}
        onToggleItem={onToggleItem}
        isDragging={isDragging}
        isDraggable={isDraggable}
      />
    </div>
  );
}
