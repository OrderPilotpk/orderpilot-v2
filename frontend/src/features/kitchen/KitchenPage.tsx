import { useState } from 'react';
import { useOrders } from '../../hooks/useOrders';
import { KITCHEN_LANES, groupKitchenOrders, isKitchenVisibleOrder } from './kitchenOrderPolicy';
import { KitchenOrderCard } from './KitchenOrderCard';
import { SearchInput } from '../../components/shared/SearchInput';
import { Button } from '../../components/ui/button';
import {
  ChefHat,
  RotateCw,
  AlertTriangle,
  Clock,
} from 'lucide-react';
import { cn } from '../../lib/utils';

export function KitchenPage() {
  const [searchQuery, setSearchQuery] = useState('');
  const { orders, isLoading, error, refetch } = useOrders({ pollingInterval: 10000 });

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
                Live food preparation tickets and active order queues.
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
              <p className="text-xs text-rose-700">{(error as any)?.message || 'Could not communicate with the orders service.'}</p>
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

      {/* 4-Lane Kitchen Board */}
      <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-4 items-start">
        {KITCHEN_LANES.map((lane) => {
          const laneOrders = lanes[lane.key] || [];

          return (
            <div
              key={lane.key}
              className="flex flex-col rounded-2xl bg-slate-100/70 border border-slate-200/80 p-3.5 min-h-[500px]"
            >
              {/* Column Header */}
              <div className="flex items-center justify-between pb-3 mb-3 border-b border-slate-200/60">
                <div className="flex items-center gap-2">
                  <span className={cn('w-2.5 h-2.5 rounded-full border', lane.badgeBg, lane.color)} />
                  <h3 className="font-bold text-sm text-slate-800 tracking-tight">
                    {lane.label}
                  </h3>
                </div>
                <span
                  className={cn(
                    'text-xs font-bold px-2 py-0.5 rounded-full border',
                    lane.badgeBg,
                    lane.badgeText
                  )}
                >
                  {laneOrders.length}
                </span>
              </div>

              {/* Order Cards Container */}
              <div className="space-y-3 flex-1 overflow-y-auto max-h-[calc(100vh-280px)] pr-0.5">
                {laneOrders.length === 0 ? (
                  <div className="h-40 flex flex-col items-center justify-center text-center p-4 border border-dashed border-slate-300/80 rounded-xl bg-white/40 text-slate-400">
                    <Clock className="w-6 h-6 stroke-[1.5] mb-1 text-slate-300" />
                    <p className="text-xs font-medium">No tickets in this stage</p>
                  </div>
                ) : (
                  laneOrders.map((order) => (
                    <KitchenOrderCard key={order.id} order={order} />
                  ))
                )}
              </div>
            </div>
          );
        })}
      </div>
    </div>
  );
}
