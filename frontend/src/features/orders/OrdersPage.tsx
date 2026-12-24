import { useWhatsAppInPlan } from '../../hooks/useFeatureLock';
import { useState } from 'react';
import { OrdersKanban } from './OrdersKanban';
import { OrdersTable } from './OrdersTable';
import { QuickOrderModal } from './QuickOrderModal';
import { useUIStore } from '../../store/ui.store';
import { useInAppShell } from '../../components/layout/appShellContext';
import { useWorkspaceStore } from '../../store/workspace.store';
import { useOrders } from '../../hooks/useOrders';
import { useDateFilterStore } from '../../store/dateFilter.store';
import { SearchInput } from '../../components/shared/SearchInput';
import { Button } from '../../components/ui/button';
import { SlidersHorizontal } from 'lucide-react';
import { cn } from '../../lib/utils';
import { useQueries } from '@tanstack/react-query';
import { TableRequestsPanel, orderChangeRequestsQuery, tableRequestsQuery } from './TableRequestsPanel';
import { OpenTablesPanel, openTablesQuery } from './OpenTablesPanel';
import { getQuickViewOrders, matchesOrderFilters, matchesOrderSearch, type FulfillmentFilter, type OrderSourceFilter, type QuickView } from './orderPresentation';

const SOURCE_OPTIONS = [
  { value: 'all', label: 'All sources' },
  { value: 'web', label: 'Web store' },
  { value: 'qr_menu', label: 'QR menu' },
  { value: 'whatsapp', label: 'WhatsApp' },
  { value: 'manual', label: 'Manual' },
];

const TYPE_OPTIONS = [
  { value: 'all', label: 'All types' },
  { value: 'delivery', label: 'Delivery' },
  { value: 'pickup', label: 'Pickup' },
  { value: 'dine_in', label: 'Dine-in' },
];

const STATUS_OPTIONS = [
  { value: 'all', label: 'All stages' },
  { value: 'new', label: 'New' },
  { value: 'confirmed', label: 'Confirmed' },
  { value: 'preparing', label: 'In the kitchen' },
  { value: 'ready', label: 'Ready' },
  { value: 'completed', label: 'Completed' },
  { value: 'cancelled', label: 'Cancelled' },
];

function FilterSelect({ id, label, value, options, onChange }: { id: string; label: string; value: string; options: Array<{ value: string; label: string }>; onChange: (value: string) => void }) {
  return (
    <div>
      <label htmlFor={id} className="text-sm font-medium text-ink">{label}</label>
      <select id={id} value={value} onChange={(event) => onChange(event.target.value)} className="control mt-1">
        {options.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
      </select>
    </div>
  );
}

const optionLabel = (options: Array<{ value: string; label: string }>, value: string) => options.find((option) => option.value === value)?.label ?? value;

export function OrdersPage() {
  const inAppShell = useInAppShell();
  const [viewMode, setViewMode] = useState<'board' | 'table'>('board');
  const [searchQuery, setSearchQuery] = useState('');
  const [statusFilter, setStatusFilter] = useState('all');
  const [sourceFilter, setSourceFilter] = useState<OrderSourceFilter>('all');
  const [fulfillmentFilter, setFulfillmentFilter] = useState<FulfillmentFilter>('all');
  const [quickView, setQuickView] = useState<QuickView>('all');
  const [filtersOpen, setFiltersOpen] = useState(false);
  const { setQuickOrderModalOpen, isQuickOrderModalOpen } = useUIStore();
  const { currentWorkspace } = useWorkspaceStore();
  const { isDateInFilter, getFilter } = useDateFilterStore();
  const ordersDateFilter = getFilter('orders');
  const hasDateFilter = Boolean(ordersDateFilter.startDate || ordersDateFilter.endDate);
  const { orders, error, refetch } = useOrders({
    // Always refresh (the hook pauses it while the tab is hidden): a new order must appear without a reload. Without a date filter
    // this is the shared list the alert center already polls every 3 s in the app shell, so the page adds no second interval there.
    pollingInterval: hasDateFilter ? 3000 : inAppShell ? false : 5000,
    startDate: ordersDateFilter.startDate ?? undefined,
    endDate: ordersDateFilter.endDate ?? undefined,
  });

  // The table panels above the board grow when their first answer arrives; the board is drawn after that (or after a first failure),
  // so they never push it down the page (layout shift). Same queries as the panels: no extra request.
  const panelLists = useQueries({ queries: [tableRequestsQuery(currentWorkspace.id), orderChangeRequestsQuery(currentWorkspace.id), openTablesQuery(currentWorkspace.id)] });
  const panelsAnswered = panelLists.every((q) => !q.isPending || q.failureCount > 0);

  const isWhatsAppConnected = Boolean(currentWorkspace.whatsappConnected);
  const whatsAppInPlan = useWhatsAppInPlan();

  const filteredByDate = orders.filter((o) => isDateInFilter(o.createdAt));
  const filteredByContext = filteredByDate.filter((o) =>
    matchesOrderFilters(o, sourceFilter, fulfillmentFilter) && matchesOrderSearch(o, searchQuery)
  );

  const activeOrdersCount = filteredByDate.filter((o) => o.status !== 'completed' && o.status !== 'cancelled').length;
  const completedCount = filteredByDate.filter((o) => o.status === 'completed').length;

  const quickViewCount = (view: Exclude<QuickView, 'all'>) => getQuickViewOrders(filteredByContext, view).length;
  const viewOptions = [
    { value: 'all', label: 'Active board' },
    { value: 'cancelled', label: `Cancelled (${quickViewCount('cancelled')})` },
    { value: 'rejected', label: `Payment rejected (${quickViewCount('rejected')})` },
    { value: 'failed', label: `Payment failed (${quickViewCount('failed')})` },
  ];

  // What is narrowing the list, said in words, so a filter is never forgotten behind a closed panel.
  const activeFilters: string[] = [];
  if (sourceFilter !== 'all') activeFilters.push(optionLabel(SOURCE_OPTIONS, sourceFilter));
  if (fulfillmentFilter !== 'all') activeFilters.push(optionLabel(TYPE_OPTIONS, fulfillmentFilter));
  if (viewMode === 'board' && quickView !== 'all') activeFilters.push(optionLabel(viewOptions, quickView).replace(/ \(\d+\)$/, ''));
  if (viewMode === 'table' && statusFilter !== 'all') activeFilters.push(optionLabel(STATUS_OPTIONS, statusFilter));

  const clearFilters = () => {
    setSourceFilter('all');
    setFulfillmentFilter('all');
    setStatusFilter('all');
    setQuickView('all');
  };

  const segment = (active: boolean) =>
    cn('inline-flex min-h-11 items-center justify-center rounded-lg px-4 text-sm font-semibold transition-colors sm:min-h-9', active ? 'bg-ink text-paper' : 'text-ink-muted hover:bg-counter hover:text-ink');

  return (
    <div className={inAppShell ? 'space-y-3' : 'space-y-4'}>
      {!inAppShell && (
        <header className="flex flex-wrap items-start justify-between gap-3">
          <div className="min-w-0">
            <h1 className="text-2xl font-bold text-ink sm:text-3xl">Orders</h1>
            {whatsAppInPlan && <p className="mt-1 flex items-center gap-1.5 text-sm text-ink-muted" data-testid="orders-connection">
              <span className={cn('h-2 w-2 rounded-full', isWhatsAppConnected ? 'bg-success' : 'bg-danger')} aria-hidden="true" />
              {isWhatsAppConnected ? 'WhatsApp orders arrive here automatically.' : 'WhatsApp is offline: WhatsApp orders will not arrive until it is reconnected.'}
            </p>}
          </div>

          <div className="flex w-full items-center gap-2 sm:w-auto">
            <div role="group" aria-label="Orders view" className="flex rounded-xl border border-line bg-paper p-1">
              <button type="button" aria-pressed={viewMode === 'board'} onClick={() => setViewMode('board')} className={segment(viewMode === 'board')}>Board</button>
              <button type="button" aria-pressed={viewMode === 'table'} onClick={() => setViewMode('table')} className={segment(viewMode === 'table')}>List</button>
            </div>
            <Button onClick={() => setQuickOrderModalOpen(true)} className="ml-auto sm:ml-0">New order</Button>
          </div>
        </header>
      )}

      {/* Search is always in reach; filters and primary view/order controls sit cleanly on one compact bar inside AppShell. */}
      <div className="flex flex-wrap items-center gap-2">
        {inAppShell ? (
          <div className="-mt-1.5 flex w-full items-center justify-between gap-2 order-1 sm:mt-0 sm:contents">
            {viewMode === 'board' ? (
              <p className="text-xs text-ink-muted sm:order-3 sm:hidden md:block sm:text-sm" data-testid="orders-counts">
                <span className="font-semibold tabular-nums text-ink">{activeOrdersCount}</span> active · <span className="font-semibold tabular-nums text-ink">{completedCount}</span> completed
              </p>
            ) : (
              <span className="sm:hidden" />
            )}
            <div role="group" aria-label="Orders view" className="flex rounded-xl border border-line bg-paper p-1 sm:order-4 sm:ml-auto">
              <button type="button" aria-pressed={viewMode === 'board'} onClick={() => setViewMode('board')} className={segment(viewMode === 'board')}>Board</button>
              <button type="button" aria-pressed={viewMode === 'table'} onClick={() => setViewMode('table')} className={segment(viewMode === 'table')}>List</button>
            </div>
          </div>
        ) : (
          viewMode === 'board' && (
            <p className="hidden text-sm text-ink-muted md:block" data-testid="orders-counts">
              <span className="font-semibold tabular-nums text-ink">{activeOrdersCount}</span> active · <span className="font-semibold tabular-nums text-ink">{completedCount}</span> completed
            </p>
          )
        )}

        <div className="min-w-0 flex-1 order-2 sm:order-1 sm:max-w-sm">
          <SearchInput value={searchQuery} onChange={(e) => setSearchQuery(e.target.value)} placeholder="Search orders" />
        </div>
        <Button
          variant="outline"
          aria-expanded={filtersOpen}
          aria-controls="orders-filters"
          onClick={() => setFiltersOpen((open) => !open)}
          className="shrink-0 gap-1.5 px-2.5 sm:px-3 order-3 sm:order-2"
        >
          <SlidersHorizontal className="h-4 w-4" aria-hidden="true" />
          <span>Filters{activeFilters.length > 0 ? ` (${activeFilters.length})` : ''}</span>
        </Button>
        {inAppShell && (
          <Button onClick={() => setQuickOrderModalOpen(true)} aria-label="New order" className="order-4 shrink-0 px-3 sm:order-5 sm:px-4">
            <span className="sm:hidden">+ Order</span>
            <span className="hidden sm:inline">New order</span>
          </Button>
        )}
      </div>

      <TableRequestsPanel />
      <OpenTablesPanel />

      {filtersOpen && (
        <div id="orders-filters" role="group" aria-label="Order filters" className="grid gap-3 rounded-xl border border-line bg-paper p-3 sm:grid-cols-3">
          <FilterSelect id="orders-filter-source" label="Source" value={sourceFilter} options={SOURCE_OPTIONS} onChange={(value) => setSourceFilter(value as OrderSourceFilter)} />
          <FilterSelect id="orders-filter-type" label="Type" value={fulfillmentFilter} options={TYPE_OPTIONS} onChange={(value) => setFulfillmentFilter(value as FulfillmentFilter)} />
          {viewMode === 'board'
            ? <FilterSelect id="orders-filter-view" label="Show" value={quickView} options={viewOptions} onChange={(value) => setQuickView(value as QuickView)} />
            : <FilterSelect id="orders-filter-status" label="Stage" value={statusFilter} options={STATUS_OPTIONS} onChange={setStatusFilter} />}
        </div>
      )}

      {activeFilters.length > 0 && (
        <p className="flex flex-wrap items-center gap-x-3 text-sm text-ink-muted" data-testid="orders-active-filters">
          <span>Showing: <span className="font-medium text-ink">{activeFilters.join(' · ')}</span></span>
          <button type="button" onClick={clearFilters} className="inline-flex min-h-11 items-center font-semibold text-accent-strong underline-offset-4 hover:underline sm:min-h-9">Clear filters</button>
        </p>
      )}

      {/* Error state if backend retrieval failed */}
      {error && (
        <div className="flex items-center justify-between gap-4 rounded-xl border border-danger/30 bg-danger-soft p-4 text-sm" role="alert">
          <div>
            <p className="font-semibold text-danger">Orders could not be loaded</p>
            <p className="text-ink-muted">{(error as any)?.message || 'The server did not answer. Check your connection and try again.'}</p>
          </div>
          <Button variant="outline" onClick={() => refetch()} className="shrink-0">Try again</Button>
        </div>
      )}

      {!panelsAnswered ? null : viewMode === 'board' ? (
        <OrdersKanban searchQuery={searchQuery} sourceFilter={sourceFilter} fulfillmentFilter={fulfillmentFilter} quickView={quickView} ordersOverride={orders} />
      ) : (
        <OrdersTable searchQuery={searchQuery} statusFilter={statusFilter} sourceFilter={sourceFilter} fulfillmentFilter={fulfillmentFilter} ordersOverride={orders} />
      )}

      {/* Mounted only while open: its menu, categories and delivery-quote requests are not made for a closed dialog. */}
      {isQuickOrderModalOpen && <QuickOrderModal />}
    </div>
  );
}
