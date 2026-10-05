import { useState } from 'react';
import { OrdersKanban } from './OrdersKanban';
import { OrdersTable } from './OrdersTable';
import { QuickOrderModal } from './QuickOrderModal';
import { useUIStore } from '../../store/ui.store';
import { useWorkspaceStore } from '../../store/workspace.store';
import { useOrders } from '../../hooks/useOrders';
import { useDateFilterStore } from '../../store/dateFilter.store';
import { SearchInput } from '../../components/shared/SearchInput';
import { Button } from '../../components/ui/button';
import {
  Kanban,
  Table as TableIcon,
  Plus,
  CheckCircle2,
  AlertTriangle,
  RotateCw,
} from 'lucide-react';
import { cn } from '../../lib/utils';
import { TableRequestsPanel } from './TableRequestsPanel';

export function OrdersPage() {
  const [viewMode, setViewMode] = useState<'board' | 'table'>('board');
  const [searchQuery, setSearchQuery] = useState('');
  const [statusFilter, setStatusFilter] = useState('all');
  const { setQuickOrderModalOpen } = useUIStore();
  const { currentWorkspace } = useWorkspaceStore();
  const { orders, isLoading, error, refetch } = useOrders({ pollingInterval: 15000 });
  const { isDateInFilter } = useDateFilterStore();

  const isWhatsAppConnected = Boolean(currentWorkspace.whatsappConnected);

  const filteredByDate = orders.filter((o) => isDateInFilter(o.createdAt));

  const activeOrdersCount = filteredByDate.filter(
    (o) => o.status !== 'completed' && o.status !== 'cancelled'
  ).length;

  const completedCount = filteredByDate.filter(
    (o) => o.status === 'completed'
  ).length;

  return (
    <div className="space-y-6">
      {/* Top Header & Operational Live Indicator */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <div className="flex items-center gap-2.5">
            <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
              Orders Management
            </h1>
            {isWhatsAppConnected ? (
              <span className="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200/60 text-xs font-semibold">
                <span className="w-1.5 h-1.5 rounded-full bg-[#16A34A] animate-ping" />
                Auto-syncing WhatsApp
              </span>
            ) : (
              <span className="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-slate-100 text-slate-600 border border-slate-200 text-xs font-medium">
                <span className="w-1.5 h-1.5 rounded-full bg-slate-400" />
                WhatsApp Offline
              </span>
            )}
          </div>
          <p className="text-sm text-slate-500 mt-1">
            Drag orders across kitchen stages or click any card for details.
          </p>
        </div>

        {/* View Switcher & New Order CTA */}
        <div className="flex items-center gap-2.5 shrink-0 flex-wrap">
          {/* Board / Table Pill */}
          <div className="flex items-center p-1 rounded-xl bg-slate-100/90 border border-slate-200/60">
            <button
              onClick={() => setViewMode('board')}
              className={cn(
                'flex items-center gap-1.5 px-3.5 py-1.5 rounded-lg text-xs sm:text-sm font-semibold transition-all',
                viewMode === 'board'
                  ? 'bg-white text-slate-900 shadow-xs'
                  : 'text-slate-500 hover:text-slate-900'
              )}
            >
              <Kanban className="w-3.5 h-3.5 text-[#16A34A]" />
              <span>Board</span>
            </button>
            <button
              onClick={() => setViewMode('table')}
              className={cn(
                'flex items-center gap-1.5 px-3.5 py-1.5 rounded-lg text-xs sm:text-sm font-semibold transition-all',
                viewMode === 'table'
                  ? 'bg-white text-slate-900 shadow-xs'
                  : 'text-slate-500 hover:text-slate-900'
              )}
            >
              <TableIcon className="w-3.5 h-3.5" />
              <span>Table</span>
            </button>
          </div>

          <Button
            onClick={() => setQuickOrderModalOpen(true)}
            className="font-semibold gap-1.5 bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl shadow-xs"
          >
            <Plus className="w-4 h-4" />
            <span>New Order</span>
          </Button>
        </div>
      </div>

      <TableRequestsPanel />

      {/* Search & Operational Quick Stats Ribbon */}
      <div className="grid grid-cols-1 lg:grid-cols-12 gap-3 items-center">
        <div className="lg:col-span-7">
          <SearchInput
            value={searchQuery}
            onChange={(e) => setSearchQuery(e.target.value)}
            placeholder="Search orders by #ORD-, customer name, or phone..."
          />
        </div>

        {/* Status Filter for Table Mode */}
        {viewMode === 'table' && (
          <div className="lg:col-span-5 flex items-center gap-1.5 overflow-x-auto pb-1">
            {['all', 'new', 'confirmed', 'preparing', 'ready', 'completed', 'cancelled'].map(
              (st) => (
                <button
                  key={st}
                  onClick={() => setStatusFilter(st)}
                  className={cn(
                    'px-3 py-1.5 rounded-xl text-xs font-semibold capitalize whitespace-nowrap transition-all border',
                    statusFilter === st
                      ? 'bg-slate-900 text-white border-slate-900 shadow-xs'
                      : 'bg-white text-slate-600 border-slate-200/80 hover:bg-slate-50'
                  )}
                >
                  {st}
                </button>
              )
            )}
          </div>
        )}

        {viewMode === 'board' && (
          <div className="lg:col-span-5 flex items-center justify-start lg:justify-end gap-2.5 text-xs">
            <div className="flex items-center gap-2 px-3 py-1.5 rounded-xl bg-slate-50/80 border border-slate-200/80 shadow-2xs">
              <span className="w-2 h-2 rounded-full bg-[#16A34A]" />
              <span className="text-slate-500 font-medium">Active Orders:</span>
              <span className="font-bold text-slate-900">{activeOrdersCount}</span>
            </div>
            <div className="flex items-center gap-2 px-3 py-1.5 rounded-xl bg-slate-50/80 border border-slate-200/80 shadow-2xs">
              <CheckCircle2 className="w-3.5 h-3.5 text-teal-600" />
              <span className="text-slate-500 font-medium">Completed:</span>
              <span className="font-bold text-slate-900">{completedCount}</span>
            </div>
          </div>
        )}
      </div>

      {/* Error state if backend retrieval failed */}
      {error && (
        <div className="p-4 rounded-2xl bg-rose-50 border border-rose-200 text-rose-800 text-sm flex items-center justify-between gap-4">
          <div className="flex items-center gap-2.5">
            <AlertTriangle className="w-5 h-5 text-rose-600 shrink-0" />
            <div>
              <p className="font-semibold text-rose-900">Failed to load orders</p>
              <p className="text-xs text-rose-700">{(error as any)?.message || 'An unexpected error occurred while communicating with the server.'}</p>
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

      {/* Active View: Kanban vs Table */}
      {viewMode === 'board' ? (
        <OrdersKanban searchQuery={searchQuery} />
      ) : (
        <OrdersTable searchQuery={searchQuery} statusFilter={statusFilter} />
      )}

      {/* Manual Quick Order Modal */}
      <QuickOrderModal />
    </div>
  );
}
