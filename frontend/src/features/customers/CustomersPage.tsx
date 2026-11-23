import { useState, useEffect } from 'react';
import { useNavigate } from 'react-router-dom';
import { useCustomers } from '../../hooks/useCustomers';
import { useUIStore } from '../../store/ui.store';
import { SearchInput } from '../../components/shared/SearchInput';
import { Button } from '../../components/ui/button';
import { formatPKR } from '../../lib/utils';
import { MessageSquare, ChevronLeft, ChevronRight, AlertCircle, RefreshCw } from 'lucide-react';
import { cn } from '../../lib/utils';
import { useWorkspaceStore } from '../../store/workspace.store';
import { getVerticalConfig } from '../../verticals/registry';

export function CustomersPage() {
  const navigate = useNavigate();
  const [searchQuery, setSearchQuery] = useState('');
  const [debouncedSearch, setDebouncedSearch] = useState('');
  const [filterTag, setFilterTag] = useState<'all' | 'vip' | 'frequent'>('all');
  const [page, setPage] = useState(1);
  const perPage = 20;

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
  });

  const { openCustomerDetail } = useUIStore();
  const { currentWorkspace } = useWorkspaceStore();
  const config = getVerticalConfig(currentWorkspace.vertical);
  const isRestaurant = currentWorkspace.vertical === 'restaurant';

  const handleFilterChange = (tag: 'all' | 'vip' | 'frequent') => {
    setFilterTag(tag);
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

  return (
    <div className="space-y-5">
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

      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div role="group" aria-label="Show customers" className="flex flex-wrap gap-2">
          {(['all', 'vip', 'frequent'] as const).map((tag) => (
            <button
              key={tag}
              type="button"
              aria-pressed={filterTag === tag}
              onClick={() => handleFilterChange(tag)}
              className={cn(
                'inline-flex h-11 items-center rounded-lg border px-3.5 text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent sm:h-10',
                filterTag === tag ? 'border-ink bg-ink text-paper' : 'border-line-strong bg-paper text-ink hover:bg-counter',
              )}
            >
              {filterLabel[tag]}
            </button>
          ))}
        </div>
        <div className="w-full shrink-0 sm:w-72">
          <SearchInput
            value={searchQuery}
            onChange={(e) => setSearchQuery(e.target.value)}
            placeholder="Name, phone or area"
            aria-label="Search customers"
          />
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
          <div className="grid flex-1 grid-cols-[minmax(0,2fr)_minmax(0,1.2fr)_5rem_9rem_8rem] gap-x-4 px-4 py-2.5">
            <span>Customer</span>
            <span>Area</span>
            <span className="text-right">{config.terminology.operationsLabel}</span>
            <span className="text-right">Total spent</span>
            <span className="pl-2">Last order</span>
          </div>
          <span className="w-12 shrink-0" />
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
              {debouncedSearch ? `No customer matches "${debouncedSearch}".` : filterTag !== 'all' ? 'No customers in this group yet.' : 'No customers yet.'}
            </p>
            <p className="mt-1 text-sm text-ink-muted">
              {debouncedSearch
                ? 'Check the spelling, or search by phone number instead.'
                : 'A customer is saved the first time they message you on WhatsApp or place an order.'}
            </p>
          </div>
        ) : (
          <ul className="divide-y divide-line" data-testid="customers-list">
            {customers.map((cust) => (
              <li key={cust.id} className="flex items-stretch gap-2 px-2 md:px-0">
                <button
                  type="button"
                  onClick={() => openCustomerDetail(cust.id)}
                  aria-label={`Open ${cust.name}`}
                  className="grid min-h-[56px] min-w-0 flex-1 grid-cols-1 gap-x-4 gap-y-0.5 rounded-lg px-2 py-3 text-left hover:bg-counter focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-accent md:grid-cols-[minmax(0,2fr)_minmax(0,1.2fr)_5rem_9rem_8rem] md:items-center md:rounded-none md:px-4"
                >
                  <span className="min-w-0">
                    <span className="flex items-center gap-2">
                      <span className="truncate text-base font-medium text-ink">{cust.name}</span>
                      {cust.isVip && <span className="rounded-full bg-warning-soft px-2 py-0.5 text-xs font-medium text-warning">VIP</span>}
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
                    <span className="block md:hidden">Last {isRestaurant ? 'order' : 'visit'}: {cust.lastOrderDate}</span>
                  </span>
                  <span className="hidden text-right text-base tabular-nums text-ink md:block">{isRestaurant ? cust.totalOrders : '—'}</span>
                  <span className="hidden text-right text-base font-medium tabular-nums text-ink md:block">{isRestaurant ? formatPKR(cust.totalSpent) : '—'}</span>
                  <span className="hidden pl-2 text-sm text-ink-muted md:block">{cust.lastOrderDate}</span>
                </button>
                <div className="flex shrink-0 items-center md:w-12 md:justify-center">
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
                </div>
              </li>
            ))}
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
    </div>
  );
}
