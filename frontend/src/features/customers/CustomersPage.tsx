import { useState, useEffect } from 'react';
import { useNavigate } from 'react-router-dom';
import { useCustomers } from '../../hooks/useCustomers';
import { useUIStore } from '../../store/ui.store';
import { SearchInput } from '../../components/shared/SearchInput';
import {
  Table,
  TableHeader,
  TableBody,
  TableRow,
  TableHead,
  TableCell,
} from '../../components/ui/table';
import { formatPKR } from '../../lib/utils';
import { Star, MessageSquare, Eye, ChevronLeft, ChevronRight, AlertCircle, RefreshCw } from 'lucide-react';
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

  return (
    <div className="space-y-6">
      {/* Page Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <div className="flex items-center gap-2.5">
            <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
              Customers Directory
            </h1>
            <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200/60">
              {total} Profiles Saved
            </span>
          </div>
          <p className="text-sm text-slate-500 mt-1">
            Automated customer records captured from incoming WhatsApp conversations and {config.terminology.operationsLabel.toLowerCase()}.
          </p>
        </div>
      </div>

      {/* Filter Ribbon & Search */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div className="flex items-center gap-2 overflow-x-auto pb-1">
          {(['all', 'vip', 'frequent'] as const).map((tag) => (
            <button
              key={tag}
              onClick={() => handleFilterChange(tag)}
              className={cn(
                'px-3.5 py-1.5 rounded-xl text-xs font-semibold transition-all border whitespace-nowrap',
                filterTag === tag
                  ? 'bg-slate-900 text-white border-slate-900 shadow-xs'
                  : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50'
              )}
            >
              {tag === 'all' && 'All Customers'}
              {tag === 'vip' && '⭐ VIP Buyers'}
              {tag === 'frequent' && `Repeat (2+ ${config.terminology.operationsLabel})`}
            </button>
          ))}
        </div>

        <div className="w-full sm:w-72 shrink-0">
          <SearchInput
            value={searchQuery}
            onChange={(e) => setSearchQuery(e.target.value)}
            placeholder="Search by name, phone or area..."
          />
        </div>
      </div>

      {/* Error Banner */}
      {isError && (
        <div className="rounded-2xl border border-red-200 bg-red-50/70 p-4 text-red-800 flex items-center justify-between">
          <div className="flex items-center gap-2.5">
            <AlertCircle className="w-5 h-5 text-red-600 shrink-0" />
            <div>
              <p className="text-sm font-semibold">Failed to load customers</p>
              <p className="text-xs text-red-600 mt-0.5">
                {(error as Error)?.message || 'An unexpected network error occurred while loading customer profiles.'}
              </p>
            </div>
          </div>
          <button
            onClick={() => refetch()}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-white border border-red-200 text-xs font-semibold text-red-700 hover:bg-red-50 transition-colors shadow-xs shrink-0"
          >
            <RefreshCw className="w-3.5 h-3.5" />
            Retry
          </button>
        </div>
      )}

      {/* Customers Table */}
      <div className="border border-slate-200/80 rounded-2xl bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] overflow-hidden">
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>Customer</TableHead>
              <TableHead>WhatsApp Phone</TableHead>
              <TableHead>Location Area</TableHead>
              <TableHead>{config.terminology.operationsLabel} Count</TableHead>
              <TableHead>Total Spent (LTV)</TableHead>
              <TableHead>Last Active</TableHead>
              <TableHead className="w-[100px] text-right">Actions</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {isLoading ? (
              Array.from({ length: 5 }).map((_, idx) => (
                <TableRow key={idx} className="animate-pulse">
                  <TableCell colSpan={7} className="h-16 text-center text-slate-300">
                    <div className="h-4 bg-slate-100 rounded-md w-3/4 mx-auto" />
                  </TableCell>
                </TableRow>
              ))
            ) : customers.length === 0 ? (
              <TableRow>
                <TableCell colSpan={7} className="h-32 text-center text-slate-400 text-sm">
                  {debouncedSearch
                    ? `No customers found matching "${debouncedSearch}".`
                    : 'No customer profiles found.'}
                </TableCell>
              </TableRow>
            ) : (
              customers.map((cust) => (
                <TableRow
                  key={cust.id}
                  onClick={() => openCustomerDetail(cust.id)}
                  className="cursor-pointer hover:bg-slate-50/60 transition-colors"
                >
                  <TableCell>
                    <div className="flex items-center gap-2.5">
                      <div className="w-8 h-8 rounded-full bg-slate-900 flex items-center justify-center text-white font-bold text-xs">
                        {(cust.name || 'C')
                          .split(' ')
                          .map((n) => n[0])
                          .join('')}
                      </div>
                      <div>
                        <div className="flex items-center gap-1.5">
                          <span className="font-semibold text-slate-900 text-sm">
                            {cust.name}
                          </span>
                          {cust.isVip && (
                            <Star className="w-3 h-3 fill-amber-500 text-amber-500" />
                          )}
                        </div>
                        {cust.tags && cust.tags.length > 0 && (
                          <span className="text-[10px] text-slate-400">
                            {cust.tags[0]}
                          </span>
                        )}
                      </div>
                    </div>
                  </TableCell>

                  <TableCell className="font-mono text-xs text-slate-700">
                    {cust.phone || <span className="text-slate-400 italic">No phone</span>}
                  </TableCell>

                  <TableCell className="text-xs text-slate-700">
                    {cust.area || <span className="text-slate-400 italic">Not provided</span>}
                  </TableCell>

                  <TableCell className="font-bold text-xs text-slate-900">
                    {isRestaurant ? `${cust.totalOrders} ${config.terminology.operationsLabel}` : '—'}
                  </TableCell>

                  <TableCell className="font-bold text-xs text-[#16A34A]">
                    {isRestaurant ? formatPKR(cust.totalSpent) : '—'}
                  </TableCell>

                  <TableCell className="text-xs text-slate-400">
                    {cust.lastOrderDate}
                  </TableCell>

                  <TableCell className="text-right">
                    <div className="flex items-center justify-end gap-1">
                      {cust.hasConversation ? (
                        <button
                          onClick={(e) => {
                            e.stopPropagation();
                            const url = cust.conversationId
                              ? `/inbox?customer=${cust.id}&conversation=${cust.conversationId}`
                              : `/inbox?customer=${cust.id}`;
                            navigate(url);
                          }}
                          className="p-1.5 rounded-lg text-slate-400 hover:text-[#16A34A] hover:bg-slate-100 transition-colors"
                          title="Open WhatsApp Chat in Inbox"
                        >
                          <MessageSquare className="w-4 h-4" />
                        </button>
                      ) : (
                        <button
                          disabled
                          onClick={(e) => e.stopPropagation()}
                          className="p-1.5 rounded-lg text-slate-300 cursor-not-allowed opacity-50"
                          title="No WhatsApp conversation exists"
                        >
                          <MessageSquare className="w-4 h-4" />
                        </button>
                      )}
                      <button
                        onClick={(e) => {
                          e.stopPropagation();
                          openCustomerDetail(cust.id);
                        }}
                        className="p-1.5 rounded-lg text-slate-400 hover:text-slate-900 hover:bg-slate-100 transition-colors"
                        title="View Profile Drawer"
                      >
                        <Eye className="w-4 h-4" />
                      </button>
                    </div>
                  </TableCell>
                </TableRow>
              ))
            )}
          </TableBody>
        </Table>

        {/* Server Pagination Footer */}
        {lastPage > 1 && (
          <div className="px-6 py-3.5 border-t border-slate-100 bg-slate-50/50 flex items-center justify-between text-xs text-slate-500">
            <span>
              Showing Page <strong className="text-slate-900">{currentPage}</strong> of <strong className="text-slate-900">{lastPage}</strong> ({total} total)
            </span>
            <div className="flex items-center gap-2">
              <button
                disabled={currentPage <= 1 || isLoading}
                onClick={() => setPage((p) => Math.max(1, p - 1))}
                className="inline-flex items-center gap-1 px-3 py-1.5 rounded-xl border border-slate-200 bg-white font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-40 disabled:cursor-not-allowed shadow-xs transition-colors"
              >
                <ChevronLeft className="w-3.5 h-3.5" />
                Previous
              </button>
              <button
                disabled={currentPage >= lastPage || isLoading}
                onClick={() => setPage((p) => Math.min(lastPage, p + 1))}
                className="inline-flex items-center gap-1 px-3 py-1.5 rounded-xl border border-slate-200 bg-white font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-40 disabled:cursor-not-allowed shadow-xs transition-colors"
              >
                Next
                <ChevronRight className="w-3.5 h-3.5" />
              </button>
            </div>
          </div>
        )}
      </div>
    </div>
  );
}
