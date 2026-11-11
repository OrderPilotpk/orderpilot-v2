import React, { useState, useEffect, useMemo } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useSearchParams } from 'react-router-dom';
import {
  AlertCircle,
  ArrowUpDown,
  Building2,
  Calendar,
  Eye,
  FileText,
  Loader2,
  RefreshCw,
  Search,
} from 'lucide-react';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Input } from '../../../components/ui/input';
import {
  Sheet,
  SheetContent,
  SheetDescription,
  SheetHeader,
  SheetTitle,
} from '../../../components/ui/sheet';
import { Skeleton } from '../../../components/ui/skeleton';
import {
  commercialBillingAdminApi,
  type CommercialBusiness,
  type Statement,
} from '../api/commercialBillingAdminApi';
import { getFinancePeriodRange } from './financePeriod';
import { RestaurantBillingDetailSheet } from './RestaurantBillingDetailSheet';
import { WeeklyBillDetailDialog } from './WeeklyBillDetailDialog';

export function FinanceRestaurantBilling() {
  const [searchParams, setSearchParams] = useSearchParams();

  // Period from URL
  const period = searchParams.get('period') || 'current';
  const urlStart = searchParams.get('start') || '';
  const urlEnd = searchParams.get('end') || '';

  const range = useMemo(() => {
    return getFinancePeriodRange(period, urlStart, urlEnd);
  }, [period, urlStart, urlEnd]);

  // Period selection writes period/start/end into the URL and keeps every other param (business_id, detail_tab, filters),
  // so an open restaurant stays open and its Wallet tab totals follow the same period. Each change is a history entry.
  const [customStart, setCustomStart] = useState(urlStart);
  const [customEnd, setCustomEnd] = useState(urlEnd);
  const [customError, setCustomError] = useState<string | null>(null);
  useEffect(() => {
    // Browser back/forward: the inputs follow the URL.
    setCustomStart(urlStart);
    setCustomEnd(urlEnd);
  }, [urlStart, urlEnd]);

  const updatePeriod = (newPeriod: string, startVal?: string, endVal?: string) => {
    const next = new URLSearchParams(searchParams);
    next.set('period', newPeriod);
    if (newPeriod === 'custom' && startVal && endVal) {
      next.set('start', startVal);
      next.set('end', endVal);
    } else {
      next.delete('start');
      next.delete('end');
    }
    setCustomError(null);
    setSearchParams(next);
  };

  const handleApplyCustom = () => {
    if (!customStart || !customEnd) {
      setCustomError('Both start and end dates are required.');
      return;
    }
    if (new Date(customStart) >= new Date(customEnd)) {
      setCustomError('End date must be after start date.');
      return;
    }
    updatePeriod('custom', customStart, customEnd);
  };

  const handleResetPeriod = () => {
    setCustomStart('');
    setCustomEnd('');
    updatePeriod('current');
  };

  // Restaurant Filters state
  const [search, setSearch] = useState(searchParams.get('search') || '');
  const [debouncedSearch, setDebouncedSearch] = useState(search);
  const [billingStatus, setBillingStatus] = useState(searchParams.get('billing_status') || '');
  const [pricing, setPricing] = useState(searchParams.get('pricing') || '');
  const [balanceFilter, setBalanceFilter] = useState<'all' | 'amount_due' | 'overdue'>(
    (searchParams.get('balance') as 'all' | 'amount_due' | 'overdue') || 'all'
  );
  const [sort, setSort] = useState(searchParams.get('sort') || 'name');
  const [direction, setDirection] = useState<'asc' | 'desc'>((searchParams.get('dir') as 'asc' | 'desc') || 'asc');
  const [page, setPage] = useState(1);

  // Selected Business for Detail Sheet (synced with URL business_id)
  const selectedBusinessId = searchParams.get('business_id');

  // Global Browse Weekly Bills Sheet state
  const [isBrowseBillsOpen, setIsBrowseBillsOpen] = useState(false);
  const [statementSearch, setStatementSearch] = useState('');
  const [debouncedStatementSearch, setDebouncedStatementSearch] = useState('');
  const [statementStatus, setStatementStatus] = useState('');
  const [collectionStatus, setCollectionStatus] = useState('');
  const [statementPage, setStatementPage] = useState(1);
  const [selectedBillTarget, setSelectedBillTarget] = useState<{ businessId: string; statementId: string } | null>(null);

  // A new period starts both lists from their first page.
  useEffect(() => {
    setPage(1);
    setStatementPage(1);
  }, [range.period_start, range.period_end]);

  // Debounce restaurant search
  useEffect(() => {
    const timer = setTimeout(() => {
      setDebouncedSearch(search);
      setPage(1);
    }, 400);
    return () => clearTimeout(timer);
  }, [search]);

  // Debounce statement search
  useEffect(() => {
    const timer = setTimeout(() => {
      setDebouncedStatementSearch(statementSearch);
      setStatementPage(1);
    }, 400);
    return () => clearTimeout(timer);
  }, [statementSearch]);

  // When balance filter changes from parent (e.g. from Needs Attention button in Overview)
  useEffect(() => {
    const urlBalance = searchParams.get('balance');
    if (urlBalance && ['all', 'amount_due', 'overdue'].includes(urlBalance)) {
      setBalanceFilter(urlBalance as 'all' | 'amount_due' | 'overdue');
    }
  }, [searchParams]);

  // Construct query filters for restaurants
  const queryFilters = useMemo(() => {
    return {
      page,
      per_page: 15,
      search: debouncedSearch.trim() || undefined,
      billing_status: billingStatus || undefined,
      pricing: pricing || undefined,
      amount_due_only: balanceFilter === 'amount_due' ? true : undefined,
      overdue_only: balanceFilter === 'overdue' ? true : undefined,
      sort,
      direction,
      period_start: range.period_start,
      period_end: range.period_end,
    };
  }, [page, debouncedSearch, billingStatus, pricing, balanceFilter, sort, direction, range]);

  const businessesQuery = useQuery({
    queryKey: ['admin-commercial-businesses', queryFilters],
    queryFn: () => commercialBillingAdminApi.businesses(queryFilters),
  });

  const businesses = businessesQuery.data?.data || [];
  const meta = businessesQuery.data?.meta;

  // Global Weekly Bills query
  const allStatementsQuery = useQuery({
    queryKey: [
      'admin-commercial-all-weekly-bills',
      statementPage,
      debouncedStatementSearch,
      statementStatus,
      collectionStatus,
      range,
    ],
    queryFn: () =>
      commercialBillingAdminApi.allStatements({
        page: statementPage,
        per_page: 15,
        search: debouncedStatementSearch.trim() || undefined,
        status: statementStatus || undefined,
        collection_status: collectionStatus || undefined,
        period_start: range.period_start,
        period_end: range.period_end,
      }),
    enabled: isBrowseBillsOpen,
  });

  // Authoritative detail query for selected bill in global browser
  const detailBillQuery = useQuery({
    queryKey: ['admin-commercial-statement-detail', selectedBillTarget?.businessId, selectedBillTarget?.statementId],
    queryFn: () =>
      commercialBillingAdminApi.statement(selectedBillTarget!.businessId, selectedBillTarget!.statementId),
    enabled: !!selectedBillTarget?.businessId && !!selectedBillTarget?.statementId,
  });

  const handleSelectBusiness = (businessId: string) => {
    const next = new URLSearchParams(searchParams);
    next.set('business_id', businessId);
    if (!next.has('detail_tab')) {
      next.set('detail_tab', 'overview');
    }
    setSearchParams(next);
  };

  const handleCloseDetail = () => {
    const next = new URLSearchParams(searchParams);
    next.delete('business_id');
    next.delete('detail_tab');
    setSearchParams(next);
  };

  const handleSortChange = (newSort: string) => {
    if (sort === newSort) {
      setDirection(direction === 'asc' ? 'desc' : 'asc');
    } else {
      setSort(newSort);
      setDirection(newSort === 'name' ? 'asc' : 'desc');
    }
    setPage(1);
  };

  const handleNavigateToRestaurantBills = (businessId: string) => {
    setIsBrowseBillsOpen(false);
    const next = new URLSearchParams(searchParams);
    next.set('section', 'restaurants');
    next.set('business_id', businessId);
    next.set('detail_tab', 'bills');
    setSearchParams(next);
  };

  return (
    <div className="space-y-5">
      {/* Activity Period & Global Actions Indicator */}
      <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3 shadow-sm">
        <div className="flex flex-wrap items-center gap-2 text-xs">
          <Calendar className="h-4 w-4 text-slate-500" />
          <span className="font-semibold text-slate-700">Activity Period:</span>
          <span className="text-slate-900 font-medium" data-testid="restaurant-billing-period-label">{range.label}</span>
          <span className="text-slate-400">·</span>
          <span className="text-slate-500">Activity columns and wallet period totals reflect this period</span>
          <div className="flex flex-wrap items-center gap-1.5" role="group" aria-label="Activity period">
            <Button type="button" size="sm" variant={period === 'current' ? 'default' : 'outline'} onClick={() => updatePeriod('current')} className="h-7 text-xs font-medium">
              Current Month
            </Button>
            <Button type="button" size="sm" variant={period === 'previous' ? 'default' : 'outline'} onClick={() => updatePeriod('previous')} className="h-7 text-xs font-medium">
              Previous Month
            </Button>
            <Button type="button" size="sm" variant={period === 'custom' ? 'default' : 'outline'} onClick={() => updatePeriod('custom', customStart, customEnd)} className="h-7 text-xs font-medium">
              Custom Range
            </Button>
          </div>
        </div>

        {/* Secondary Action: Browse Weekly Bills */}
        <Button
          type="button"
          size="sm"
          variant="outline"
          onClick={() => {
            setIsBrowseBillsOpen(true);
            setStatementPage(1);
          }}
          className="h-8 text-xs font-semibold text-slate-700 hover:bg-slate-50 border-slate-200"
          data-testid="browse-weekly-bills-button"
        >
          <FileText className="mr-1.5 h-3.5 w-3.5 text-slate-500" />
          Browse Weekly Bills
        </Button>
      </div>

      {period === 'custom' && (
        <div className="flex flex-wrap items-center gap-3 rounded-lg border border-slate-200 bg-slate-50/80 p-3 text-xs" data-testid="restaurant-billing-custom-range">
          <span className="text-slate-600 font-medium">Select Range:</span>
          <Input type="date" aria-label="Period start date" value={customStart} onChange={(e) => setCustomStart(e.target.value)} className="h-8 w-36 bg-white text-xs" />
          <span className="text-slate-400">to</span>
          <Input type="date" aria-label="Period end date" value={customEnd} onChange={(e) => setCustomEnd(e.target.value)} className="h-8 w-36 bg-white text-xs" />
          <Button type="button" size="sm" onClick={handleApplyCustom} className="h-8 text-xs">Apply Range</Button>
          <Button type="button" size="sm" variant="ghost" onClick={handleResetPeriod} className="h-8 text-xs text-slate-500">Reset</Button>
          {customError && <span className="text-rose-600" role="alert">{customError}</span>}
        </div>
      )}

      {/* Filter Bar */}
      <div className="flex flex-wrap items-center gap-2.5 rounded-xl border border-slate-200 bg-white p-3.5 shadow-sm">
        {/* Search */}
        <div className="relative min-w-56 flex-1">
          <Search className="absolute left-3 top-2.5 h-4 w-4 text-slate-400" />
          <Input
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search restaurant name, slug..."
            className="pl-9 h-9 text-xs"
          />
        </div>

        {/* Billing Status */}
        <select
          aria-label="Billing Status"
          value={billingStatus}
          onChange={(e) => { setBillingStatus(e.target.value); setPage(1); }}
          className="h-9 rounded-lg border border-slate-200 bg-white px-3 text-xs text-slate-700"
        >
          <option value="">All billing statuses</option>
          <option value="active">Active</option>
          <option value="paused">Paused</option>
        </select>

        {/* Pricing Configured */}
        <select
          aria-label="Pricing Status"
          value={pricing}
          onChange={(e) => { setPricing(e.target.value); setPage(1); }}
          className="h-9 rounded-lg border border-slate-200 bg-white px-3 text-xs text-slate-700"
        >
          <option value="">All pricing configs</option>
          <option value="configured">Pricing configured</option>
          <option value="missing">Pricing missing</option>
        </select>

        {/* Balance Filter */}
        <select
          aria-label="Balance Filter"
          value={balanceFilter}
          onChange={(e) => {
            const val = e.target.value as 'all' | 'amount_due' | 'overdue';
            setBalanceFilter(val);
            setPage(1);
            const next = new URLSearchParams(searchParams);
            if (val !== 'all') {
              next.set('balance', val);
            } else {
              next.delete('balance');
            }
            setSearchParams(next, { replace: true });
          }}
          className="h-9 rounded-lg border border-slate-200 bg-white px-3 text-xs text-slate-700"
        >
          <option value="all">All balances</option>
          <option value="amount_due">Has amount due</option>
          <option value="overdue">Overdue only</option>
        </select>

        {/* Sort Select */}
        <select
          aria-label="Sort By"
          value={sort}
          onChange={(e) => handleSortChange(e.target.value)}
          className="h-9 rounded-lg border border-slate-200 bg-white px-3 text-xs text-slate-700"
        >
          <option value="name">Sort by Name</option>
          <option value="accrued_fee">Sort by Fees</option>
          <option value="amount_due">Sort by Amount Due</option>
          <option value="outstanding">Sort by Outstanding</option>
          <option value="overdue">Sort by Overdue</option>
          <option value="billable_orders">Sort by Orders</option>
          <option value="eligible_value">Sort by Sales</option>
        </select>

        <Button
          type="button"
          size="sm"
          variant="outline"
          onClick={() => setDirection(direction === 'asc' ? 'desc' : 'asc')}
          className="h-9 px-2.5 text-xs text-slate-700"
          title="Toggle sort direction"
        >
          <ArrowUpDown className="h-3.5 w-3.5 mr-1" />
          {direction.toUpperCase()}
        </Button>
      </div>

      {/* Operational Table */}
      <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
        <table className="w-full text-left text-xs" data-testid="restaurant-billing-table">
          <thead className="border-b border-slate-200 bg-slate-50 font-semibold text-slate-500">
            <tr>
              <th className="p-3.5">Restaurant</th>
              <th className="p-3.5">Billing Status</th>
              <th className="p-3.5">Fee Rate</th>
              <th className="p-3.5 text-right">Billable Orders</th>
              <th className="p-3.5 text-right">Billable Sales</th>
              <th className="p-3.5 text-right">OrderPilot Fees</th>
              <th className="p-3.5 text-right">Amount Due</th>
              <th className="p-3.5 text-right">Overdue</th>
              <th className="p-3.5 text-right">Action</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {businessesQuery.isLoading ? (
              <tr>
                <td colSpan={9} className="p-12 text-center text-slate-500">
                  <Loader2 className="mx-auto h-6 w-6 animate-spin text-slate-400" />
                  <p className="mt-2 text-xs">Loading restaurant billing records...</p>
                </td>
              </tr>
            ) : businessesQuery.isError ? (
              <tr>
                <td colSpan={9} className="p-10 text-center text-rose-600">
                  <AlertCircle className="mx-auto h-6 w-6 mb-2" />
                  <p className="font-semibold">Unable to load restaurants.</p>
                  <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    onClick={() => businessesQuery.refetch()}
                    className="mt-3 text-xs"
                  >
                    <RefreshCw className="mr-1.5 h-3.5 w-3.5" /> Retry
                  </Button>
                </td>
              </tr>
            ) : businesses.length === 0 ? (
              <tr>
                <td colSpan={9} className="p-12 text-center text-slate-500">
                  <Building2 className="mx-auto h-8 w-8 text-slate-300 mb-2" />
                  <p className="font-medium text-slate-700">No restaurants match current filters.</p>
                  <p className="mt-1 text-xs text-slate-400">Try adjusting your search or balance filter.</p>
                </td>
              </tr>
            ) : (
              businesses.map((biz) => {
                const amountDue = biz.receivables?.amount_due?.formatted || 'Rs. 0.00';
                const overdue = biz.receivables?.overdue?.formatted || 'Rs. 0.00';
                const overdueMinor = biz.receivables?.overdue?.minor ?? 0;
                const accruedFee = biz.accrued_gross_fee?.formatted || 'Rs. 0.00';

                return (
                  <tr
                    key={biz.id}
                    onClick={() => handleSelectBusiness(biz.id)}
                    className="cursor-pointer transition hover:bg-slate-50/80"
                    data-testid={`restaurant-row-${biz.id}`}
                  >
                    <td className="p-3.5">
                      <div className="font-semibold text-slate-900">{biz.name}</div>
                      <div className="text-[10px] text-slate-400 font-mono">{biz.slug}</div>
                    </td>
                    <td className="p-3.5">
                      <Badge
                        variant="outline"
                        className={
                          biz.billing_status === 'active'
                            ? 'border-emerald-300 bg-emerald-50 text-emerald-700 text-[10px]'
                            : 'border-slate-200 bg-slate-100 text-slate-600 text-[10px]'
                        }
                      >
                        {biz.billing_status === 'active' ? 'Active' : 'Paused'}
                      </Badge>
                    </td>
                    <td className="p-3.5 font-medium text-slate-700">
                      {biz.current_rate?.percent || (
                        <span className="text-amber-600 font-normal">Missing</span>
                      )}
                    </td>
                    <td className="p-3.5 text-right font-medium text-slate-900">
                      {biz.billable_orders}
                    </td>
                    <td className="p-3.5 text-right font-medium text-slate-900">
                      {biz.eligible_order_value.formatted}
                    </td>
                    <td className="p-3.5 text-right font-semibold text-emerald-700">
                      {accruedFee}
                    </td>
                    <td className="p-3.5 text-right font-bold text-slate-900">
                      {amountDue}
                    </td>
                    <td className="p-3.5 text-right">
                      {overdueMinor > 0 ? (
                        <span className="font-bold text-rose-600">{overdue}</span>
                      ) : (
                        <span className="text-slate-400">Rs. 0.00</span>
                      )}
                    </td>
                    <td className="p-3.5 text-right" onClick={(e) => e.stopPropagation()}>
                      <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={() => handleSelectBusiness(biz.id)}
                        className="h-7 px-2.5 text-xs font-medium"
                      >
                        <Eye className="h-3 w-3 mr-1" /> View
                      </Button>
                    </td>
                  </tr>
                );
              })
            )}
          </tbody>
        </table>
      </div>

      {/* Pagination */}
      {meta && meta.last_page > 1 && (
        <div className="flex items-center justify-between text-xs text-slate-500 pt-1">
          <span>
            Showing page {meta.current_page} of {meta.last_page} ({meta.total} restaurants)
          </span>
          <div className="flex gap-1.5">
            <Button
              type="button"
              size="sm"
              variant="outline"
              disabled={page <= 1}
              onClick={() => setPage(page - 1)}
              className="h-8 text-xs"
            >
              Previous
            </Button>
            <Button
              type="button"
              size="sm"
              variant="outline"
              disabled={page >= meta.last_page}
              onClick={() => setPage(page + 1)}
              className="h-8 text-xs"
            >
              Next
            </Button>
          </div>
        </div>
      )}

      {/* Global Browse Weekly Bills Sheet */}
      <Sheet open={isBrowseBillsOpen} onOpenChange={setIsBrowseBillsOpen}>
        <SheetContent side="right" className="w-full sm:max-w-3xl lg:max-w-4xl overflow-y-auto p-6">
          <SheetHeader className="border-b border-slate-100 pb-4">
            <div className="flex items-center justify-between">
              <div>
                <SheetTitle className="text-lg font-bold text-slate-900">Browse Weekly Bills</SheetTitle>
                <SheetDescription className="text-xs text-slate-500">
                  Cross-restaurant weekly billing ledger for selected period ({range.label}).
                </SheetDescription>
              </div>
              {allStatementsQuery.data?.meta && (
                <Badge variant="secondary" className="font-semibold text-xs">
                  {allStatementsQuery.data.meta.total} Total Bills
                </Badge>
              )}
            </div>
          </SheetHeader>

          <div className="mt-4 space-y-4">
            {/* Toolbar */}
            <div className="flex flex-wrap items-center gap-2">
              <div className="relative flex-1 min-w-44">
                <Search className="absolute left-3 top-2.5 h-3.5 w-3.5 text-slate-400" />
                <Input
                  value={statementSearch}
                  onChange={(e) => setStatementSearch(e.target.value)}
                  placeholder="Search weekly bill number..."
                  className="pl-8 h-8 text-xs"
                  data-testid="global-bills-search"
                />
              </div>
              <select
                aria-label="Filter by bill status"
                value={statementStatus}
                onChange={(e) => {
                  setStatementStatus(e.target.value);
                  setStatementPage(1);
                }}
                className="h-8 rounded-lg border border-slate-200 bg-white px-2.5 text-xs text-slate-700"
                data-testid="global-bills-status-filter"
              >
                <option value="">All bill statuses</option>
                <option value="open">Open</option>
                <option value="finalized">Finalized</option>
              </select>
              <select
                aria-label="Filter by payment status"
                value={collectionStatus}
                onChange={(e) => {
                  setCollectionStatus(e.target.value);
                  setStatementPage(1);
                }}
                className="h-8 rounded-lg border border-slate-200 bg-white px-2.5 text-xs text-slate-700"
                data-testid="global-bills-payment-filter"
              >
                <option value="">All payment statuses</option>
                <option value="unpaid">Unpaid</option>
                <option value="partial">Partial</option>
                <option value="paid">Paid</option>
              </select>
            </div>

            {/* Table */}
            <div className="rounded-xl border border-slate-200 bg-white overflow-hidden">
              <div className="overflow-x-auto">
                <table className="w-full text-left text-xs" data-testid="global-weekly-bills-table">
                  <thead className="border-b border-slate-200 bg-slate-50 font-semibold text-slate-500">
                    <tr>
                      <th className="p-3">Weekly Bill #</th>
                      <th className="p-3">Restaurant</th>
                      <th className="p-3">Period</th>
                      <th className="p-3">Bill Status</th>
                      <th className="p-3">Payment Status</th>
                      <th className="p-3 text-right">Amount Due</th>
                      <th className="p-3 text-right">Remaining</th>
                      <th className="p-3 text-right">Action</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {allStatementsQuery.isLoading ? (
                      <tr>
                        <td colSpan={8} className="p-8 text-center text-slate-500">
                          <Loader2 className="mx-auto h-5 w-5 animate-spin text-slate-400" />
                          <p className="mt-2 text-xs">Loading weekly bills...</p>
                        </td>
                      </tr>
                    ) : allStatementsQuery.isError ? (
                      <tr>
                        <td colSpan={8} className="p-8 text-center text-rose-600">
                          <AlertCircle className="mx-auto h-5 w-5 mb-2" />
                          <p className="font-semibold">Unable to load weekly bills.</p>
                          <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() => allStatementsQuery.refetch()}
                            className="mt-2 text-xs"
                          >
                            <RefreshCw className="mr-1.5 h-3.5 w-3.5" /> Retry
                          </Button>
                        </td>
                      </tr>
                    ) : (allStatementsQuery.data?.data || []).length === 0 ? (
                      <tr>
                        <td colSpan={8} className="p-8 text-center text-slate-500">
                          No weekly bills match the current period and filters.
                        </td>
                      </tr>
                    ) : (
                      (allStatementsQuery.data?.data || []).map((bill) => (
                        <tr key={bill.id} className="hover:bg-slate-50/80">
                          <td className="p-3 font-semibold text-slate-900">{bill.statement_number}</td>
                          <td className="p-3">
                            {bill.business?.id ? (
                              <button
                                type="button"
                                onClick={() => handleNavigateToRestaurantBills(bill.business!.id)}
                                className="font-medium text-slate-900 hover:text-emerald-600 hover:underline text-left"
                                title={`Open billing for ${bill.business.name}`}
                              >
                                {bill.business.name}
                              </button>
                            ) : (
                              <span className="text-slate-400">Unavailable</span>
                            )}
                          </td>
                          <td className="p-3 text-slate-600">
                            {bill.period?.start ? new Date(bill.period.start).toLocaleDateString() : '—'} –{' '}
                            {bill.period?.end ? new Date(bill.period.end).toLocaleDateString() : '—'}
                          </td>
                          <td className="p-3">
                            <Badge
                              variant="outline"
                              className={
                                bill.statement_status === 'finalized'
                                  ? 'border-emerald-300 bg-emerald-50 text-emerald-700 text-[10px]'
                                  : 'border-blue-300 bg-blue-50 text-blue-700 text-[10px]'
                              }
                            >
                              {bill.statement_status === 'finalized' ? 'Finalized' : 'Open'}
                            </Badge>
                          </td>
                          <td className="p-3">
                            <Badge
                              variant="outline"
                              className={
                                bill.collection_status === 'paid'
                                  ? 'border-emerald-300 bg-emerald-50 text-emerald-700 text-[10px]'
                                  : bill.collection_status === 'partial'
                                  ? 'border-amber-300 bg-amber-50 text-amber-700 text-[10px]'
                                  : 'border-rose-300 bg-rose-50 text-rose-700 text-[10px]'
                              }
                            >
                              {bill.collection_status === 'paid'
                                ? 'Paid'
                                : bill.collection_status === 'partial'
                                ? 'Partial'
                                : 'Unpaid'}
                            </Badge>
                          </td>
                          <td className="p-3 text-right font-medium text-slate-900">
                            {bill.final_payable?.formatted || 'Rs. 0.00'}
                          </td>
                          <td className="p-3 text-right font-semibold text-slate-900">
                            {bill.outstanding?.minor > 0 ? (
                              <span className="text-amber-700">{bill.outstanding.formatted}</span>
                            ) : (
                              bill.outstanding?.formatted || 'Rs. 0.00'
                            )}
                          </td>
                          <td className="p-3 text-right">
                            <Button
                              type="button"
                              size="sm"
                              variant="outline"
                              onClick={() => {
                                if (bill.business?.id) {
                                  setSelectedBillTarget({
                                    businessId: bill.business.id,
                                    statementId: bill.id,
                                  });
                                }
                              }}
                              className="h-7 px-2 text-xs"
                            >
                              <Eye className="h-3.5 w-3.5 mr-1 text-slate-500" /> View
                            </Button>
                          </td>
                        </tr>
                      ))
                    )}
                  </tbody>
                </table>
              </div>
            </div>

            {/* Global Table Pagination */}
            {allStatementsQuery.data?.meta && allStatementsQuery.data.meta.last_page > 1 && (
              <div className="flex items-center justify-between text-xs text-slate-500 pt-2">
                <span>
                  Showing page {allStatementsQuery.data.meta.current_page} of {allStatementsQuery.data.meta.last_page} ({allStatementsQuery.data.meta.total} bills)
                </span>
                <div className="flex gap-1.5">
                  <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    disabled={statementPage <= 1}
                    onClick={() => setStatementPage(statementPage - 1)}
                    className="h-7 text-xs"
                  >
                    Previous
                  </Button>
                  <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    disabled={statementPage >= allStatementsQuery.data.meta.last_page}
                    onClick={() => setStatementPage(statementPage + 1)}
                    className="h-7 text-xs"
                  >
                    Next
                  </Button>
                </div>
              </div>
            )}
          </div>
        </SheetContent>
      </Sheet>

      {/* Reusable Detail Dialog for Authoritative Bill Inspection */}
      {selectedBillTarget && detailBillQuery.data && (
        <WeeklyBillDetailDialog
          statement={detailBillQuery.data}
          onClose={() => setSelectedBillTarget(null)}
        />
      )}

      {/* Finance-native Restaurant Detail Sheet */}
      <RestaurantBillingDetailSheet
        businessId={selectedBusinessId}
        onClose={handleCloseDetail}
      />
    </div>
  );
}
