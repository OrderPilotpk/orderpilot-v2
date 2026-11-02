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
  ChevronDown,
} from 'lucide-react';
import { cn } from '../../lib/utils';
import { TableRequestsPanel } from './TableRequestsPanel';
import { getQuickViewOrders, matchesOrderFilters, matchesOrderSearch, type FulfillmentFilter, type OrderSourceFilter, type QuickView } from './orderPresentation';

function CompactFilter({
  label,
  value,
  options,
  onChange,
}: {
  label: string;
  value: string;
  options: Array<{ value: string; label: string }>;
  onChange: (value: string) => void;
}) {
  const [isOpen, setIsOpen] = useState(false);
  const selectedLabel = value === 'all'
    ? `${label}: All`
    : options.find((option) => option.value === value)?.label ?? 'All';

  return (
    <div className="relative shrink-0">
      <button
        type="button"
        aria-haspopup="listbox"
        aria-expanded={isOpen}
        onClick={() => setIsOpen((open) => !open)}
        className="flex h-11 items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 text-sm font-semibold text-slate-700 shadow-xs transition-colors hover:bg-slate-50 focus:outline-none focus:ring-1 focus:ring-[#16A34A]"
      >
        <span>{selectedLabel}</span>
        <ChevronDown className="h-3.5 w-3.5 text-slate-400" />
      </button>
      {isOpen && (
        <div role="listbox" className="absolute left-0 z-30 mt-1 min-w-full whitespace-nowrap rounded-xl border border-slate-200 bg-white p-1 shadow-lg">
          {options.map((option) => (
            <button
              key={option.value}
              type="button"
              role="option"
              aria-selected={value === option.value}
              onClick={() => {
                onChange(option.value);
                setIsOpen(false);
              }}
              className={cn(
                'flex min-h-10 w-full items-center rounded-lg px-3 text-left text-sm font-medium transition-colors',
                value === option.value ? 'bg-slate-100 text-slate-900' : 'text-slate-600 hover:bg-slate-50'
              )}
            >
              {option.label}
            </button>
          ))}
        </div>
      )}
    </div>
  );
}

export function OrdersPage() {
  const [viewMode, setViewMode] = useState<'board' | 'table'>('board');
  const [searchQuery, setSearchQuery] = useState('');
  const [statusFilter, setStatusFilter] = useState('all');
  const [sourceFilter, setSourceFilter] = useState<OrderSourceFilter>('all');
  const [fulfillmentFilter, setFulfillmentFilter] = useState<FulfillmentFilter>('all');
  const [quickView, setQuickView] = useState<QuickView>('all');
  const [showExtraQuickViews, setShowExtraQuickViews] = useState(false);
  const { setQuickOrderModalOpen } = useUIStore();
  const { currentWorkspace } = useWorkspaceStore();
  const { isDateInFilter, getFilter } = useDateFilterStore();
  const ordersDateFilter = getFilter('orders');
  const { orders, isLoading, error, refetch } = useOrders({
    // Always refresh (the hook pauses it while the tab is hidden): a new order must appear without a reload.
    pollingInterval: ordersDateFilter.startDate || ordersDateFilter.endDate ? 3000 : 5000,
    startDate: ordersDateFilter.startDate ?? undefined,
    endDate: ordersDateFilter.endDate ?? undefined,
  });

  const isWhatsAppConnected = Boolean(currentWorkspace.whatsappConnected);

  const filteredByDate = orders.filter((o) => isDateInFilter(o.createdAt));
  const filteredByContext = filteredByDate.filter((o) =>
    matchesOrderFilters(o, sourceFilter, fulfillmentFilter) && matchesOrderSearch(o, searchQuery)
  );

  const activeOrdersCount = filteredByDate.filter(
    (o) => o.status !== 'completed' && o.status !== 'cancelled'
  ).length;

  const completedCount = filteredByDate.filter(
    (o) => o.status === 'completed'
  ).length;

  const quickViewCount = (view: Exclude<QuickView, 'all'>) => getQuickViewOrders(filteredByContext, view).length;
  const isHiddenQuickViewSelected = ['rejected', 'failed', 'cancelled'].includes(quickView);
  const extraQuickViewsVisible = showExtraQuickViews || isHiddenQuickViewSelected;
  const toggleQuickView = (view: Exclude<QuickView, 'all'>) => setQuickView((current) => current === view ? 'all' : view);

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

      {/* Search, filters, and board stats */}
      <div className="flex flex-wrap items-center gap-2.5">
        <div className="w-full sm:w-[420px] sm:max-w-[450px] lg:w-[390px]">
          <SearchInput
            value={searchQuery}
            onChange={(e) => setSearchQuery(e.target.value)}
            placeholder="Search orders by #ORD-, customer name, or phone..."
          />
        </div>

        <CompactFilter
          label="Source"
          value={sourceFilter}
          onChange={(value) => setSourceFilter(value as OrderSourceFilter)}
          options={[
            { value: 'all', label: 'All Sources' },
            { value: 'web', label: 'Web Store' },
            { value: 'qr_menu', label: 'QR Menu' },
            { value: 'whatsapp', label: 'WhatsApp' },
            { value: 'manual', label: 'Manual' },
          ]}
        />
        <CompactFilter
          label="Type"
          value={fulfillmentFilter}
          onChange={(value) => setFulfillmentFilter(value as FulfillmentFilter)}
          options={[
            { value: 'all', label: 'All Types' },
            { value: 'delivery', label: 'Delivery' },
            { value: 'pickup', label: 'Pickup' },
            { value: 'dine_in', label: 'Dine-In' },
          ]}
        />
        {viewMode === 'table' && (
          <CompactFilter
            label="Status"
            value={statusFilter}
            onChange={setStatusFilter}
            options={[
              { value: 'all', label: 'All' },
              { value: 'new', label: 'New' },
              { value: 'confirmed', label: 'Confirmed' },
              { value: 'preparing', label: 'Preparing' },
              { value: 'ready', label: 'Ready' },
              { value: 'completed', label: 'Completed' },
              { value: 'cancelled', label: 'Cancelled' },
            ]}
          />
        )}
        {(sourceFilter !== 'all' || fulfillmentFilter !== 'all' || quickView !== 'all' || (viewMode === 'table' && statusFilter !== 'all')) && (
          <button
            type="button"
            onClick={() => {
              setSourceFilter('all');
              setFulfillmentFilter('all');
              setStatusFilter('all');
              setQuickView('all');
              setShowExtraQuickViews(false);
            }}
            className="h-11 shrink-0 rounded-xl px-3 text-sm font-semibold text-slate-500 transition-colors hover:bg-slate-100 hover:text-slate-900"
          >
            Clear Filters
          </button>
        )}

        {viewMode === 'board' && (
          <div className="flex items-center gap-2.5 text-xs sm:ml-auto">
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

      {viewMode === 'board' && (
        <div className="flex flex-wrap items-center gap-2 rounded-xl border border-slate-200/80 bg-slate-50/70 px-3 py-2">
          <span className="text-xs font-bold uppercase tracking-wide text-slate-500">Quick Views</span>
          <button type="button" onClick={() => toggleQuickView('awaiting_receipt')} className={cn('rounded-lg border px-3 py-1.5 text-xs font-semibold', quickView === 'awaiting_receipt' ? 'border-sky-300 bg-sky-50 text-sky-700' : 'border-slate-200 bg-white text-slate-600')}>
            Awaiting Receipt <span className="ml-1">{quickViewCount('awaiting_receipt')}</span>
          </button>
          <button type="button" onClick={() => toggleQuickView('verification_pending')} className={cn('rounded-lg border px-3 py-1.5 text-xs font-semibold', quickView === 'verification_pending' ? 'border-amber-300 bg-amber-50 text-amber-700' : 'border-slate-200 bg-white text-slate-600')}>
            Verify Payment <span className="ml-1">{quickViewCount('verification_pending')}</span>
          </button>
          {extraQuickViewsVisible && <button type="button" onClick={() => toggleQuickView('rejected')} className={cn('rounded-lg border px-3 py-1.5 text-xs font-semibold', quickView === 'rejected' ? 'border-rose-300 bg-rose-50 text-rose-700' : 'border-slate-200 bg-white text-slate-600')}>
            Payment Rejected <span className="ml-1">{quickViewCount('rejected')}</span>
          </button>}
          {extraQuickViewsVisible && <button type="button" onClick={() => toggleQuickView('failed')} className={cn('rounded-lg border px-3 py-1.5 text-xs font-semibold', quickView === 'failed' ? 'border-rose-300 bg-rose-50 text-rose-700' : 'border-slate-200 bg-white text-slate-600')}>
            Payment Failed <span className="ml-1">{quickViewCount('failed')}</span>
          </button>}
          {extraQuickViewsVisible && <button type="button" onClick={() => toggleQuickView('cancelled')} className={cn('rounded-lg border px-3 py-1.5 text-xs font-semibold', quickView === 'cancelled' ? 'border-slate-400 bg-slate-100 text-slate-800' : 'border-slate-200 bg-white text-slate-600')}>
            Cancelled <span className="ml-1">{quickViewCount('cancelled')}</span>
          </button>}
          <button type="button" aria-label={extraQuickViewsVisible ? 'Hide extra quick views' : 'Show more quick views'} onClick={() => setShowExtraQuickViews((visible) => !visible)} className="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-600">
            {extraQuickViewsVisible ? '−' : '+'}
          </button>
        </div>
      )}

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
        <OrdersKanban searchQuery={searchQuery} sourceFilter={sourceFilter} fulfillmentFilter={fulfillmentFilter} quickView={quickView} ordersOverride={orders} />
      ) : (
        <OrdersTable searchQuery={searchQuery} statusFilter={statusFilter} sourceFilter={sourceFilter} fulfillmentFilter={fulfillmentFilter} ordersOverride={orders} />
      )}

      {/* Manual Quick Order Modal */}
      <QuickOrderModal />
    </div>
  );
}
