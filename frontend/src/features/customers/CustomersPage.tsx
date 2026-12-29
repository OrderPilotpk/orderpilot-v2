import { useState, useEffect } from 'react';
import { useNavigate } from 'react-router-dom';
import { useCustomers } from '../../hooks/useCustomers';
import { useUIStore } from '../../store/ui.store';
import { useDateFilterStore } from '../../store/dateFilter.store';
import { SearchInput } from '../../components/shared/SearchInput';
import { Button } from '../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '../../components/ui/dialog';
import { formatPKR, cn } from '../../lib/utils';
import { MessageSquare, ChevronLeft, ChevronRight, AlertCircle, RefreshCw, HelpCircle, Download, Phone, SlidersHorizontal } from 'lucide-react';
import { useWorkspaceStore } from '../../store/workspace.store';
import { getVerticalConfig } from '../../verticals/registry';
import { useInAppShell } from '../../components/layout/appShellContext';
import type {
  CustomerChannelFilter,
  CustomerFilterValue,
  CustomerOrderTypeFilter,
  CustomerSortValue,
} from '../../api/customers.api';
import type { Customer, CustomerSegment } from '../../types';

const SEGMENT_META: Record<CustomerSegment, { label: string; badgeClass: string }> = {
  vip: { label: 'VIP', badgeClass: 'bg-warning-soft text-warning' },
  regular: { label: 'Regular', badgeClass: 'bg-accent-soft text-accent-strong' },
  new: { label: 'New', badgeClass: 'bg-counter text-ink' },
  at_risk: { label: 'At-risk', badgeClass: 'bg-danger-soft text-danger' },
  enquired: { label: 'Enquired', badgeClass: 'bg-accent-soft text-accent-strong' },
  added: { label: 'Added', badgeClass: 'bg-counter text-ink-muted' },
};

const BADGE_EXPLANATIONS: Array<{ segment: CustomerSegment; title: string; rule: string }> = [
  { segment: 'vip', title: 'VIP', rule: '5+ completed orders OR PKR 5,000+ lifetime spend.' },
  { segment: 'regular', title: 'Regular', rule: '2 to 4 completed orders.' },
  { segment: 'new', title: 'New', rule: 'First completed order placed.' },
  { segment: 'at_risk', title: 'At-risk', rule: 'Previously ordered, with no activity for 30+ days.' },
  { segment: 'enquired', title: 'Enquired', rule: 'Messaged you on WhatsApp, no completed order yet.' },
  { segment: 'added', title: 'Added', rule: 'Saved contact with no order or chat yet.' },
];

function resolveSegment(customer: Customer): CustomerSegment {
  if (customer.segment) return customer.segment;
  if (customer.isVip) return 'vip';
  if (customer.totalOrders >= 2) return 'regular';
  if (customer.totalOrders === 1) return 'new';
  return customer.hasConversation ? 'enquired' : 'added';
}

function escapeCsvCell(value: string | number | null | undefined): string {
  const raw = String(value ?? '');
  const safe = /^[=+\-@]/.test(raw) ? `'${raw}` : raw;
  return `"${safe.replace(/"/g, '""')}"`;
}

export function CustomersPage() {
  const inAppShell = useInAppShell();
  const navigate = useNavigate();
  const [searchQuery, setSearchQuery] = useState('');
  const [debouncedSearch, setDebouncedSearch] = useState('');
  const [filterTag, setFilterTag] = useState<CustomerFilterValue>('all');
  const [channelFilter, setChannelFilter] = useState<CustomerChannelFilter>('all');
  const [orderTypeFilter, setOrderTypeFilter] = useState<CustomerOrderTypeFilter>('all');
  const [sortBy, setSortBy] = useState<CustomerSortValue>('last_active');
  const [badgeGuideOpen, setBadgeGuideOpen] = useState(false);
  const [mobileFiltersOpen, setMobileFiltersOpen] = useState(false);
  const [page, setPage] = useState(1);
  const perPage = 20;
  const customersFilter = useDateFilterStore((s) => s.customersFilter);

  useEffect(() => {
    setPage((prev) => (prev === 1 ? prev : 1));
  }, [customersFilter.startDate, customersFilter.endDate]);

  useEffect(() => {
    const timer = setTimeout(() => {
      setDebouncedSearch(searchQuery);
      setPage(1);
    }, 300);
    return () => clearTimeout(timer);
  }, [searchQuery]);

  const {
    customers,
    total,
    segmentCounts,
    currentPage,
    lastPage,
    isLoading,
    isError,
    error,
    refetch,
  } = useCustomers({
    page,
    perPage,
    search: debouncedSearch,
    filter: filterTag,
    channel: channelFilter,
    orderType: orderTypeFilter,
    startDate: customersFilter.startDate,
    endDate: customersFilter.endDate,
    sort: sortBy,
  });

  const { openCustomerDetail } = useUIStore();
  const { currentWorkspace } = useWorkspaceStore();
  const config = getVerticalConfig(currentWorkspace.vertical);
  const isRestaurant = currentWorkspace.vertical === 'restaurant';

  const handleFilterChange = (tag: CustomerFilterValue) => {
    setFilterTag(tag);
    setPage(1);
  };

  const toggleCardFilter = (tag: CustomerFilterValue) => {
    setFilterTag((prev) => (prev === tag ? 'all' : tag));
    setPage(1);
  };

  const hasSecondaryFilters =
    channelFilter !== 'all' ||
    orderTypeFilter !== 'all' ||
    sortBy !== 'last_active' ||
    !['all', 'vip', 'frequent'].includes(filterTag);

  const activeSecondaryCount =
    (channelFilter !== 'all' ? 1 : 0) +
    (orderTypeFilter !== 'all' ? 1 : 0) +
    (sortBy !== 'last_active' ? 1 : 0) +
    (!['all', 'vip', 'frequent'].includes(filterTag) ? 1 : 0);

  const resetAllFilters = () => {
    setFilterTag('all');
    setChannelFilter('all');
    setOrderTypeFilter('all');
    setSortBy('last_active');
    setPage(1);
  };

  const opsLabel = config.terminology.operationsLabel.toLowerCase();
  const filterLabel: Record<'all' | 'vip' | 'frequent', string> = {
    all: 'All',
    vip: 'VIP',
    frequent: `Repeat (2+ ${opsLabel})`,
  };
  const openChat = (cust: (typeof customers)[number]) => {
    const url = cust.conversationId
      ? `/inbox?customer=${cust.id}&conversation=${cust.conversationId}`
      : `/inbox?customer=${cust.id}`;
    navigate(url);
  };

  const handleExportCsv = () => {
    if (customers.length === 0) return;
    const headers = ['Name', 'Phone', 'Area', 'Segment', config.terminology.operationsLabel, 'Total spent (PKR)', 'Last activity'];
    const rows = customers.map((cust) => {
      const seg = SEGMENT_META[resolveSegment(cust)].label;
      return [
        escapeCsvCell(cust.name),
        escapeCsvCell(cust.phone || ''),
        escapeCsvCell(cust.area || 'Not given'),
        escapeCsvCell(seg),
        escapeCsvCell(cust.totalOrders),
        escapeCsvCell(cust.totalSpent),
        escapeCsvCell(cust.lastOrderDate),
      ].join(',');
    });
    const csv = [headers.map(escapeCsvCell).join(','), ...rows].join('\n');
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = `customers-page-${currentPage}.csv`;
    link.click();
    URL.revokeObjectURL(url);
  };

  const atRiskCount = segmentCounts?.at_risk ?? customers.filter((c) => resolveSegment(c) === 'at_risk').length;
  const summaryCards: Array<{ key: CustomerFilterValue; title: string; subtitle: string; count: number; toneClass: string }> = [
    {
      key: 'vip',
      title: 'VIP',
      subtitle: '5+ orders or PKR 5k+',
      count: segmentCounts?.vip ?? customers.filter((c) => resolveSegment(c) === 'vip').length,
      toneClass: 'text-warning',
    },
    {
      key: 'regulars',
      title: 'Regulars',
      subtitle: '2 to 4 orders',
      count: segmentCounts?.regulars ?? customers.filter((c) => resolveSegment(c) === 'regular').length,
      toneClass: 'text-accent-strong',
    },
    {
      key: 'enquired',
      title: 'Enquired',
      subtitle: 'Chat, 0 orders',
      count: segmentCounts?.enquired ?? customers.filter((c) => resolveSegment(c) === 'enquired').length,
      toneClass: 'text-ink',
    },
    {
      key: 'at_risk',
      title: 'At-risk',
      subtitle: '30+ days quiet',
      count: atRiskCount,
      toneClass: atRiskCount > 0 ? 'text-danger' : 'text-ink',
    },
  ];

  const selectClass =
    'h-10 min-w-0 flex-1 sm:flex-none rounded-lg border border-line bg-paper px-2.5 text-sm text-ink focus:border-accent focus:outline-none focus:ring-2 focus:ring-accent/25';

  return (
    <div className={inAppShell ? 'space-y-3' : 'space-y-5'}>
      {!inAppShell && (
        <header>
          <h1 className="text-2xl font-semibold text-ink">Customers</h1>
          <p className="mt-1 text-base text-ink-muted" data-testid="customers-summary">
            {isLoading
              ? 'Loading customers…'
              : debouncedSearch || filterTag !== 'all'
                ? `${total} customer${total === 1 ? '' : 's'} shown.`
                : `${total} customer${total === 1 ? '' : 's'}, saved from WhatsApp chats and ${opsLabel}.`}
          </p>
        </header>
      )}

      {/* Segment Summary Cards (click to filter) */}
      <div className="grid grid-cols-2 gap-2 lg:grid-cols-4 lg:gap-2.5">
        {summaryCards.map((card) => {
          const active = filterTag === card.key;
          return (
            <button
              key={card.key}
              type="button"
              onClick={() => toggleCardFilter(card.key)}
              aria-pressed={active}
              className={cn(
                'flex items-center justify-between gap-2 rounded-xl border bg-paper px-3 py-2 text-left transition-colors hover:border-line-strong focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent sm:flex-col sm:items-stretch sm:justify-between sm:p-3.5',
                active ? 'border-accent ring-1 ring-accent bg-accent-soft/40' : 'border-line',
              )}
            >
              <div className="min-w-0">
                <span className="block text-xs font-semibold text-ink sm:font-medium sm:text-ink-muted truncate">
                  {card.title}
                </span>
                <span className="hidden sm:block text-xs text-ink-muted truncate">
                  {card.subtitle}
                </span>
              </div>
              <span className={cn('text-lg font-bold tabular-nums sm:mt-1 sm:text-xl', card.toneClass)}>
                {card.count}
              </span>
            </button>
          );
        })}
      </div>

      {/* Primary Quick Tabs, Badge Guide, Search & Export */}
      <div className="flex flex-col gap-2">
        <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
          <div className="flex items-center gap-1.5 overflow-x-auto scrollbar-none sm:flex-wrap sm:gap-2">
            <div role="group" aria-label="Show customers" className="flex shrink-0 gap-1.5 sm:flex-wrap sm:gap-2">
              {(['all', 'vip', 'frequent'] as const).map((tag) => (
                <button
                  key={tag}
                  type="button"
                  aria-pressed={filterTag === tag}
                  onClick={() => handleFilterChange(tag)}
                  className={cn(
                    'inline-flex h-10 shrink-0 items-center rounded-lg border px-3 text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent sm:px-3.5',
                    filterTag === tag ? 'border-ink bg-ink text-paper' : 'border-line-strong bg-paper text-ink hover:bg-counter',
                  )}
                >
                  {filterLabel[tag]}
                </button>
              ))}
            </div>
            <button
              type="button"
              onClick={() => setBadgeGuideOpen(true)}
              aria-label="How customer badges work"
              title="How customer badges work"
              className="inline-flex h-10 shrink-0 items-center gap-1.5 rounded-lg border border-line bg-paper px-2.5 text-sm font-medium text-ink-muted transition-colors hover:bg-counter hover:text-ink sm:px-3"
            >
              <HelpCircle className="h-4 w-4 stroke-[1.75]" aria-hidden="true" />
              <span className="hidden sm:inline">Badges</span>
            </button>
          </div>

          <div className="flex items-center gap-2">
            <div className="min-w-0 flex-1 sm:w-64 sm:flex-none">
              <SearchInput
                value={searchQuery}
                onChange={(e) => setSearchQuery(e.target.value)}
                placeholder="Name, phone or area"
                aria-label="Search customers"
              />
            </div>
            <Button
              type="button"
              variant="outline"
              onClick={() => setMobileFiltersOpen((v) => !v)}
              aria-expanded={mobileFiltersOpen}
              aria-controls="customers-filter-strip"
              className="h-11 shrink-0 gap-1.5 px-3 sm:hidden"
            >
              <SlidersHorizontal className="h-4 w-4 stroke-[1.75]" aria-hidden="true" />
              <span>Filters{activeSecondaryCount > 0 ? ` (${activeSecondaryCount})` : ''}</span>
            </Button>
            <Button
              type="button"
              variant="outline"
              onClick={handleExportCsv}
              disabled={customers.length === 0}
              aria-label="Export CSV"
              title="Export CSV"
              className="h-11 shrink-0 gap-1.5 px-3 sm:h-10"
            >
              <Download className="h-4 w-4 stroke-[1.75]" aria-hidden="true" />
              <span className="hidden sm:inline">Export CSV</span>
            </Button>
          </div>
        </div>

        {/* Filter & Sort Strip (always visible on sm+; toggled on mobile so customer list shows right away) */}
        <div
          id="customers-filter-strip"
          className={cn(
            'grid grid-cols-1 gap-2 rounded-xl border border-line bg-paper p-2.5 sm:flex sm:flex-wrap sm:items-center sm:px-3 sm:py-2',
            !mobileFiltersOpen && 'hidden sm:flex',
          )}
        >
          <div className="flex items-center gap-1.5">
            <label htmlFor="customers-segment-filter" className="text-xs font-medium text-ink-muted">
              Segment
            </label>
            <select
              id="customers-segment-filter"
              value={filterTag}
              onChange={(e) => handleFilterChange(e.target.value as CustomerFilterValue)}
              className={selectClass}
            >
              <option value="all">All segments</option>
              <option value="vip">VIP</option>
              <option value="regulars">Regulars (2-4)</option>
              <option value="frequent">Repeat (2+ orders)</option>
              <option value="new">New (1 order)</option>
              <option value="enquired">Enquired (0 orders)</option>
              <option value="at_risk">At-risk (30d+ quiet)</option>
            </select>
          </div>

          {isRestaurant && (
            <div className="flex items-center gap-1.5">
              <label htmlFor="customers-order-type-filter" className="text-xs font-medium text-ink-muted">
                Order type
              </label>
              <select
                id="customers-order-type-filter"
                value={orderTypeFilter}
                onChange={(e) => {
                  setOrderTypeFilter(e.target.value as CustomerOrderTypeFilter);
                  setPage(1);
                }}
                className={selectClass}
              >
                <option value="all">Any</option>
                <option value="delivery">Delivery</option>
                <option value="pickup">Pick-up</option>
                <option value="dine_in">Dine-in</option>
              </select>
            </div>
          )}

          <div className="flex items-center gap-1.5">
            <label htmlFor="customers-channel-filter" className="text-xs font-medium text-ink-muted">
              Channel
            </label>
            <select
              id="customers-channel-filter"
              value={channelFilter}
              onChange={(e) => {
                setChannelFilter(e.target.value as CustomerChannelFilter);
                setPage(1);
              }}
              className={selectClass}
            >
              <option value="all">Any</option>
              <option value="whatsapp">WhatsApp</option>
              <option value="web">Web menu</option>
              <option value="qr_menu">QR menu</option>
              <option value="manual">Manual</option>
            </select>
          </div>

          <div className="flex items-center gap-1.5 sm:ml-auto">
            <label htmlFor="customers-sort" className="text-xs font-medium text-ink-muted">
              Sort
            </label>
            <select
              id="customers-sort"
              value={sortBy}
              onChange={(e) => {
                setSortBy(e.target.value as CustomerSortValue);
                setPage(1);
              }}
              className={selectClass}
            >
              <option value="last_active">Last active</option>
              <option value="top_spent">Highest spend</option>
              <option value="most_orders">Most orders</option>
            </select>
            {hasSecondaryFilters && (
              <button
                type="button"
                onClick={resetAllFilters}
                className="ml-1 rounded-lg px-2.5 py-1.5 text-xs font-semibold text-accent-strong hover:bg-accent-soft transition-colors"
              >
                Reset
              </button>
            )}
          </div>
        </div>
      </div>

      {isError && (
        <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-danger/30 bg-danger-soft p-4">
          <div className="flex items-start gap-2.5">
            <AlertCircle className="mt-0.5 h-5 w-5 shrink-0 text-danger" aria-hidden="true" />
            <div>
              <p className="font-semibold text-ink">The customer list could not be loaded</p>
              <p className="text-sm text-ink-muted">{(error as Error)?.message || 'Check the connection and try again.'}</p>
            </div>
          </div>
          <Button variant="outline" onClick={() => refetch()} className="h-11 shrink-0 gap-2 sm:h-10">
            <RefreshCw className="h-4 w-4" aria-hidden="true" />
            Try again
          </Button>
        </div>
      )}

      <section className="overflow-hidden rounded-xl border border-line bg-paper" aria-label="Customer list">
        <div className="hidden gap-2 border-b border-line bg-counter text-sm font-medium text-ink-muted md:flex" aria-hidden="true">
          <div className="grid flex-1 grid-cols-[minmax(0,2fr)_minmax(0,1.2fr)_5rem_9rem_9rem] gap-x-4 px-4 py-2.5">
            <span>Customer</span>
            <span>Area</span>
            <span className="text-right">{config.terminology.operationsLabel}</span>
            <span className="text-right">Total spent</span>
            <span className="pl-2">Last active</span>
          </div>
          <span className="w-24 shrink-0" />
        </div>

        {isLoading ? (
          <ul aria-busy="true" className="divide-y divide-line">
            {Array.from({ length: 5 }).map((_, idx) => (
              <li key={idx} className="px-4 py-4"><div className="h-4 w-2/3 rounded bg-counter" /></li>
            ))}
          </ul>
        ) : customers.length === 0 ? (
          <div className="px-6 py-12 text-center" data-testid="customers-empty">
            <p className="text-base font-medium text-ink">
              {debouncedSearch ? `No customer matches "${debouncedSearch}".` : filterTag !== 'all' || hasSecondaryFilters ? 'No customers in this group yet.' : 'No customers yet.'}
            </p>
            <p className="mt-1 text-sm text-ink-muted">
              {debouncedSearch
                ? 'Check the spelling, or search by phone number instead.'
                : 'A customer is saved the first time they message you on WhatsApp or place an order.'}
            </p>
          </div>
        ) : (
          <ul className="divide-y divide-line" data-testid="customers-list">
            {customers.map((cust) => {
              const segment = resolveSegment(cust);
              const badge = SEGMENT_META[segment];
              return (
                <li key={cust.id} className="flex items-stretch gap-2 px-2 md:px-0">
                  <button
                    type="button"
                    onClick={() => openCustomerDetail(cust.id)}
                    aria-label={`Open ${cust.name}`}
                    className="grid min-h-[56px] min-w-0 flex-1 grid-cols-1 gap-x-4 gap-y-0.5 rounded-lg px-2 py-3 text-left hover:bg-counter focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-accent md:grid-cols-[minmax(0,2fr)_minmax(0,1.2fr)_5rem_9rem_9rem] md:items-center md:rounded-none md:px-4"
                  >
                    <span className="min-w-0">
                      <span className="flex items-center gap-2">
                        <span className="truncate text-base font-medium text-ink">{cust.name}</span>
                        <span className={cn('shrink-0 rounded-full px-2 py-0.5 text-xs font-medium', badge.badgeClass)}>
                          {badge.label}
                        </span>
                      </span>
                      <span className="block text-sm tabular-nums text-ink-muted">{cust.phone || 'No phone'}</span>
                    </span>
                    <span className="text-sm text-ink-muted md:text-base md:text-ink">
                      <span className="md:hidden">{cust.area ? `${cust.area} · ` : ''}</span>
                      <span className="hidden md:inline">{cust.area || <span className="text-ink-subtle">Not given</span>}</span>
                      {isRestaurant && (
                        <span className="tabular-nums md:hidden">
                          {cust.totalOrders} {cust.totalOrders === 1 ? config.terminology.operationsSingular.toLowerCase() : opsLabel} · {formatPKR(cust.totalSpent)}
                        </span>
                      )}
                      <span className="block md:hidden">Last {isRestaurant ? 'active' : 'visit'}: {cust.lastOrderDate}</span>
                    </span>
                    <span className="hidden text-right text-base tabular-nums text-ink md:block">{isRestaurant ? cust.totalOrders : '—'}</span>
                    <span className="hidden text-right text-base font-medium tabular-nums text-ink md:block">{isRestaurant ? formatPKR(cust.totalSpent) : '—'}</span>
                    <span className="hidden pl-2 text-sm text-ink-muted md:block">
                      <span className="block">{cust.lastOrderDate}</span>
                      {isRestaurant && cust.totalOrders === 0 && (
                        <span className="block text-xs text-ink-subtle">No orders yet</span>
                      )}
                    </span>
                  </button>
                  <div className="flex shrink-0 items-center gap-1 md:w-24 md:justify-center">
                    {cust.hasConversation ? (
                      <button
                        type="button"
                        onClick={() => openChat(cust)}
                        className="inline-flex h-11 w-11 items-center justify-center rounded-lg text-ink-muted hover:bg-counter hover:text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                        aria-label={`Open WhatsApp chat with ${cust.name}`}
                        title="Open WhatsApp chat"
                      >
                        <MessageSquare className="h-5 w-5" aria-hidden="true" />
                      </button>
                    ) : (
                      <span className="inline-flex h-11 w-11 items-center justify-center text-ink-subtle" title="No WhatsApp chat yet" aria-label={`No WhatsApp chat with ${cust.name} yet`} role="img">
                        <MessageSquare className="h-5 w-5 opacity-40" aria-hidden="true" />
                      </span>
                    )}
                    {cust.phone && (
                      <a
                        href={`tel:${cust.phone}`}
                        onClick={(e) => e.stopPropagation()}
                        className="hidden sm:inline-flex h-11 w-11 items-center justify-center rounded-lg text-ink-muted hover:bg-counter hover:text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                        aria-label={`Call ${cust.name}`}
                        title={`Call ${cust.phone}`}
                      >
                        <Phone className="h-4 w-4 stroke-[1.75]" aria-hidden="true" />
                      </a>
                    )}
                  </div>
                </li>
              );
            })}
          </ul>
        )}

        {lastPage > 1 && (
          <nav aria-label="Customer pages" className="flex flex-wrap items-center justify-between gap-3 border-t border-line px-4 py-3 text-sm text-ink-muted">
            <span>Page {currentPage} of {lastPage} · {total} customers</span>
            <div className="flex items-center gap-2">
              <Button
                variant="outline"
                disabled={currentPage <= 1 || isLoading}
                onClick={() => setPage((p) => Math.max(1, p - 1))}
                className="h-11 gap-1 sm:h-10"
              >
                <ChevronLeft className="h-4 w-4" aria-hidden="true" />
                Previous
              </Button>
              <Button
                variant="outline"
                disabled={currentPage >= lastPage || isLoading}
                onClick={() => setPage((p) => Math.min(lastPage, p + 1))}
                className="h-11 gap-1 sm:h-10"
              >
                Next
                <ChevronRight className="h-4 w-4" aria-hidden="true" />
              </Button>
            </div>
          </nav>
        )}
      </section>

      <Dialog open={badgeGuideOpen} onOpenChange={setBadgeGuideOpen}>
        <DialogContent className="max-w-lg p-6">
          <DialogHeader className="text-left">
            <DialogTitle>Customer badges</DialogTitle>
            <DialogDescription>
              How OrderPilot groups customers from completed orders and WhatsApp chats.
            </DialogDescription>
          </DialogHeader>
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
            {BADGE_EXPLANATIONS.map((item) => {
              const meta = SEGMENT_META[item.segment];
              return (
                <div key={item.segment} className="rounded-xl border border-line bg-counter/40 p-3.5 space-y-1.5">
                  <span className={cn('inline-block rounded-full px-2.5 py-0.5 text-xs font-medium', meta.badgeClass)}>
                    {item.title}
                  </span>
                  <p className="text-sm text-ink-muted leading-snug">{item.rule}</p>
                </div>
              );
            })}
          </div>
        </DialogContent>
      </Dialog>
    </div>
  );
}
