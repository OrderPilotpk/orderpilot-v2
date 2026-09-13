import { useState } from 'react';
import { OrdersKanban } from './OrdersKanban';
import { OrdersTable } from './OrdersTable';
import { QuickOrderModal } from './QuickOrderModal';
import { useUIStore } from '../../store/ui.store';
import { useOrders } from '../../hooks/useOrders';
import { useDateFilterStore } from '../../store/dateFilter.store';
import { SearchInput } from '../../components/shared/SearchInput';
import { Button } from '../../components/ui/button';
import {
  Kanban,
  Table as TableIcon,
  Plus,
  Filter,
  CheckCircle2,
} from 'lucide-react';
import { cn } from '../../lib/utils';

export function OrdersPage() {
  const [viewMode, setViewMode] = useState<'board' | 'table'>('board');
  const [searchQuery, setSearchQuery] = useState('');
  const [statusFilter, setStatusFilter] = useState('all');
  const { setQuickOrderModalOpen } = useUIStore();
  const { orders } = useOrders();
  const { isDateInFilter } = useDateFilterStore();

  const filteredByDate = orders.filter((o) => isDateInFilter(o.createdAt));

  const activeOrdersCount = filteredByDate.filter(
    (o) => o.status !== 'completed' && o.status !== 'cancelled'
  ).length;

  const completedCount = filteredByDate.filter(
    (o) => o.status === 'completed'
  ).length;

  return (
    <div className="space-y-5">
      {/* Top Header & Operational Live Indicator */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <div className="flex items-center gap-2.5">
            <h1 className="text-2xl font-bold tracking-tight text-brand-navy">
              Orders Management
            </h1>
            <span className="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-status-success-bg text-status-success-text text-xs font-semibold">
              <span className="w-1.5 h-1.5 rounded-full bg-status-success animate-ping" />
              Auto-syncing WhatsApp
            </span>
          </div>
          <p className="text-xs sm:text-sm text-brand-muted mt-1">
            Drag orders across kitchen stages or click any card for details.
          </p>
        </div>

        {/* View Switcher & New Order CTA */}
        <div className="flex items-center gap-2.5 shrink-0 flex-wrap">
          {/* Board / Table Pill */}
          <div className="flex items-center p-1 rounded-xl bg-slate-100 border border-brand-border/60">
            <button
              onClick={() => setViewMode('board')}
              className={cn(
                'flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold transition-all',
                viewMode === 'board'
                  ? 'bg-white text-brand-navy shadow-sm'
                  : 'text-brand-muted hover:text-brand-navy'
              )}
            >
              <Kanban className="w-3.5 h-3.5 text-brand-primary" />
              <span>Board</span>
            </button>
            <button
              onClick={() => setViewMode('table')}
              className={cn(
                'flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold transition-all',
                viewMode === 'table'
                  ? 'bg-white text-brand-navy shadow-sm'
                  : 'text-brand-muted hover:text-brand-navy'
              )}
            >
              <TableIcon className="w-3.5 h-3.5" />
              <span>Table</span>
            </button>
          </div>

          <Button
            onClick={() => setQuickOrderModalOpen(true)}
            className="font-bold gap-1.5"
          >
            <Plus className="w-4 h-4" />
            <span>New Order</span>
          </Button>
        </div>
      </div>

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
          <div className="lg:col-span-5 flex items-center gap-2 overflow-x-auto pb-1">
            {['all', 'new', 'confirmed', 'preparing', 'ready', 'completed', 'cancelled'].map(
              (st) => (
                <button
                  key={st}
                  onClick={() => setStatusFilter(st)}
                  className={cn(
                    'px-2.5 py-1 rounded-lg text-xs font-semibold capitalize whitespace-nowrap transition-colors border',
                    statusFilter === st
                      ? 'bg-brand-navy text-white border-brand-navy'
                      : 'bg-white text-brand-muted border-brand-border hover:bg-brand-bg'
                  )}
                >
                  {st}
                </button>
              )
            )}
          </div>
        )}

        {viewMode === 'board' && (
          <div className="lg:col-span-5 flex items-center justify-end gap-3 text-xs text-brand-muted">
            <span className="font-semibold text-brand-navy">
              Active Orders: <span className="text-brand-primary">{activeOrdersCount}</span>
            </span>
            <span>•</span>
            <span>Completed: <span className="font-semibold text-brand-navy">{completedCount}</span></span>
          </div>
        )}
      </div>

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
