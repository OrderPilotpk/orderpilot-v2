import React, { useState, useMemo, useEffect } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useNavigate, useSearchParams } from 'react-router-dom';
import {
  ArrowUpRight,
  Building2,
  CalendarDays,
  CircleDollarSign,
  FileText,
  Landmark,
  Receipt,
  WalletCards,
  Search,
  X,
  RefreshCw,
  AlertCircle,
  Eye,
  SlidersHorizontal,
} from 'lucide-react';
import {
  commercialBillingAdminApi,
  type CommercialBusiness,
  type CommercialKpis,
  type Statement,
  type Page,
} from '../api/commercialBillingAdminApi';
import { AiStatusBadge } from '../ai/AiUsageUi';
import {
  Sheet,
  SheetContent,
  SheetHeader,
  SheetTitle,
  SheetDescription,
} from '../../../components/ui/sheet';
import { Skeleton } from '../../../components/ui/skeleton';
import { Button } from '../../../components/ui/button';
import { Badge } from '../../../components/ui/badge';
import { cn } from '../../../lib/utils';

export function CommercialBillingPage() {
  const navigate = useNavigate();
  const [searchParams, setSearchParams] = useSearchParams();

  // Period state
  const initialPeriod = searchParams.get('period') || 'current';
  const [period, setPeriod] = useState<string>(initialPeriod);
  const [customStart, setCustomStart] = useState<string>(searchParams.get('start') || '');
  const [customEnd, setCustomEnd] = useState<string>(searchParams.get('end') || '');
  const [appliedCustomStart, setAppliedCustomStart] = useState<string>(searchParams.get('start') || '');
  const [appliedCustomEnd, setAppliedCustomEnd] = useState<string>(searchParams.get('end') || '');
  const [customError, setCustomError] = useState<string | null>(null);

  // Business section state
  const [businessSearch, setBusinessSearch] = useState<string>('');
  const [debouncedBusinessSearch, setDebouncedBusinessSearch] = useState<string>('');
  const [billingStatus, setBillingStatus] = useState<string>('');
  const [pricing, setPricing] = useState<string>('');
  const [sort, setSort] = useState<string>('name');
  const [businessPage, setBusinessPage] = useState<number>(1);
  const [showAllBusinesses, setShowAllBusinesses] = useState<boolean>(false);

  // Statements section state
  const [statementSearch, setStatementSearch] = useState<string>('');
  const [debouncedStatementSearch, setDebouncedStatementSearch] = useState<string>('');
  const [statementStatus, setStatementStatus] = useState<string>('');
  const [collectionStatus, setCollectionStatus] = useState<string>('');
  const [statementPage, setStatementPage] = useState<number>(1);
  const [showAllStatements, setShowAllStatements] = useState<boolean>(false);
  const [selectedStatement, setSelectedStatement] = useState<Statement | null>(null);

  // Debounce business search
  useEffect(() => {
    const timer = setTimeout(() => {
      setDebouncedBusinessSearch(businessSearch);
      setBusinessPage(1);
    }, 400);
    return () => clearTimeout(timer);
  }, [businessSearch]);

  // Debounce statement search
  useEffect(() => {
    const timer = setTimeout(() => {
      setDebouncedStatementSearch(statementSearch);
      setStatementPage(1);
    }, 400);
    return () => clearTimeout(timer);
  }, [statementSearch]);

  // Synchronize period with URL
  const updatePeriodParam = (newPeriod: string, startVal?: string, endVal?: string) => {
    const params = new URLSearchParams(searchParams);
    params.set('period', newPeriod);
    if (newPeriod === 'custom' && startVal && endVal) {
      params.set('start', startVal);
      params.set('end', endVal);
    } else {
      params.delete('start');
      params.delete('end');
    }
    setSearchParams(params, { replace: true });
  };

  const handlePeriodChange = (val: string) => {
    setPeriod(val);
    setCustomError(null);
    if (val !== 'custom') {
      updatePeriodParam(val);
      setBusinessPage(1);
      setStatementPage(1);
    }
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
    setCustomError(null);
    setAppliedCustomStart(customStart);
    setAppliedCustomEnd(customEnd);
    updatePeriodParam('custom', customStart, customEnd);
    setBusinessPage(1);
    setStatementPage(1);
  };

  const handleResetCustom = () => {
    setCustomStart('');
    setCustomEnd('');
    setAppliedCustomStart('');
    setAppliedCustomEnd('');
    setCustomError(null);
    setPeriod('current');
    updatePeriodParam('current');
    setBusinessPage(1);
    setStatementPage(1);
  };

  const range = useMemo(() => {
    return periodRange(period, appliedCustomStart, appliedCustomEnd);
  }, [period, appliedCustomStart, appliedCustomEnd]);

  // Queries
  const overviewQuery = useQuery({
    queryKey: ['admin-commercial-overview', range],
    queryFn: () => commercialBillingAdminApi.overview(range),
  });

  const businessesPreviewQuery = useQuery({
    queryKey: [
      'admin-commercial-businesses-preview',
      debouncedBusinessSearch,
      billingStatus,
      pricing,
      sort,
      range,
    ],
    queryFn: () =>
      commercialBillingAdminApi.businesses({
        page: 1,
        per_page: 5,
        search: debouncedBusinessSearch || undefined,
        billing_status: billingStatus || undefined,
        pricing: pricing || undefined,
        sort,
        direction: sort === 'name' ? 'asc' : 'desc',
        ...range,
      }),
  });

  const allBusinessesQuery = useQuery({
    queryKey: [
      'admin-commercial-businesses-all',
      businessPage,
      debouncedBusinessSearch,
      billingStatus,
      pricing,
      sort,
      range,
    ],
    queryFn: () =>
      commercialBillingAdminApi.businesses({
        page: businessPage,
        per_page: 15,
        search: debouncedBusinessSearch || undefined,
        billing_status: billingStatus || undefined,
        pricing: pricing || undefined,
        sort,
        direction: sort === 'name' ? 'asc' : 'desc',
        ...range,
      }),
    enabled: showAllBusinesses,
  });

  const statementsPreviewQuery = useQuery({
    queryKey: [
      'admin-commercial-statements-preview',
      debouncedStatementSearch,
      statementStatus,
      collectionStatus,
      range,
    ],
    queryFn: () =>
      commercialBillingAdminApi.allStatements({
        page: 1,
        per_page: 5,
        search: debouncedStatementSearch || undefined,
        status: statementStatus || undefined,
        collection_status: collectionStatus || undefined,
        ...range,
      }),
  });

  const allStatementsQuery = useQuery({
    queryKey: [
      'admin-commercial-statements-all',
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
        search: debouncedStatementSearch || undefined,
        status: statementStatus || undefined,
        collection_status: collectionStatus || undefined,
        ...range,
      }),
    enabled: showAllStatements,
  });

  const kpis = overviewQuery.data;

  return (
    <div className="space-y-6">
      {/* Header */}
      <header className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
          <p className="text-xs font-bold uppercase tracking-[0.18em] text-[#16A34A]">Platform Finance</p>
          <h1 className="mt-1 text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
            Commercial Billing
          </h1>
          <p className="mt-1 max-w-3xl text-sm text-slate-500">
            Customer billing from eligible orders. Internal AI and platform costs are tracked separately.
          </p>
        </div>

        <div className="flex flex-wrap items-center gap-3">
          {/* Period selector */}
          <div className="flex items-center gap-2 rounded-xl border border-slate-200/80 bg-white px-3.5 py-2.5 text-xs text-slate-600 shadow-xs">
            <CalendarDays className="h-4 w-4 text-slate-700" />
            <span className="font-medium text-slate-700">Period:</span>
            <select
              aria-label="Select Billing Period"
              value={period}
              onChange={(e) => handlePeriodChange(e.target.value)}
              className="bg-transparent font-semibold text-slate-900 outline-none focus:ring-1 focus:ring-[#16A34A] rounded"
            >
              <option value="current">Current month</option>
              <option value="previous">Previous month</option>
              <option value="custom">Custom range</option>
            </select>
          </div>

          {/* Source of truth indicator */}
          <div className="rounded-xl border border-slate-200/80 bg-white px-3.5 py-2.5 text-xs shadow-xs">
            <div className="font-semibold text-slate-900">Source of truth</div>
            <div className="text-[11px] text-slate-500">Commercial order ledger</div>
          </div>
        </div>
      </header>

      {/* Custom Period Input Controls (when 'custom' selected) */}
      {period === 'custom' && (
        <div className="rounded-2xl border border-emerald-200/80 bg-emerald-50/40 p-4 shadow-xs">
          <div className="flex flex-wrap items-center gap-3">
            <div className="flex items-center gap-2">
              <label htmlFor="custom-start-input" className="text-xs font-semibold text-slate-700">
                Start:
              </label>
              <input
                id="custom-start-input"
                type="date"
                value={customStart}
                onChange={(e) => setCustomStart(e.target.value)}
                className="h-9 rounded-lg border border-slate-300 bg-white px-2.5 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none focus:ring-1 focus:ring-[#16A34A]"
              />
            </div>
            <div className="flex items-center gap-2">
              <label htmlFor="custom-end-input" className="text-xs font-semibold text-slate-700">
                End:
              </label>
              <input
                id="custom-end-input"
                type="date"
                value={customEnd}
                onChange={(e) => setCustomEnd(e.target.value)}
                className="h-9 rounded-lg border border-slate-300 bg-white px-2.5 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none focus:ring-1 focus:ring-[#16A34A]"
              />
            </div>
            <Button
              type="button"
              size="sm"
              onClick={handleApplyCustom}
              className="bg-[#16A34A] hover:bg-[#15803D] text-white text-xs h-9 px-4 rounded-xl"
            >
              Apply Range
            </Button>
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={handleResetCustom}
              className="text-xs h-9 rounded-xl border-slate-300 text-slate-700 hover:bg-slate-100"
            >
              Reset
            </Button>
          </div>
          {customError && (
            <p className="mt-2 text-xs font-semibold text-rose-600 flex items-center gap-1.5">
              <AlertCircle className="h-3.5 w-3.5" />
              {customError}
            </p>
          )}
        </div>
      )}

      {/* Selected Period Badge */}
      <div className="flex items-center justify-between text-xs text-slate-500">
        <div>
          Selected period:{' '}
          <span className="font-semibold text-slate-900">
            {kpis
              ? `${formatLocalDate(kpis.period.start)} – ${formatLocalDate(kpis.period.end)}`
              : `${formatLocalDate(range.period_start)} – ${formatLocalDate(range.period_end)}`}
          </span>
        </div>
        {overviewQuery.isFetching && !overviewQuery.isLoading && (
          <span className="flex items-center gap-1 text-[11px] text-slate-400">
            <RefreshCw className="h-3 w-3 animate-spin text-[#16A34A]" /> Updating…
          </span>
        )}
      </div>

      {/* Accrual & Settlement KPI Groups */}
      <KpiSection query={overviewQuery} kpis={kpis} />

      {/* Main Grid: Billed Businesses + Billing Statements */}
      <div className="grid gap-6 xl:grid-cols-[1.3fr_1fr]">
        {/* Billed Businesses */}
        <section className="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-xs">
          <div className="flex items-center justify-between border-b border-slate-100 p-5">
            <div className="flex items-center gap-3">
              <div className="flex h-9 w-9 items-center justify-center rounded-xl bg-emerald-50 text-[#16A34A]">
                <Building2 className="h-4.5 w-4.5" />
              </div>
              <div>
                <h2 className="text-sm font-bold text-slate-900">Billed Businesses</h2>
                <p className="text-xs text-slate-500">Active commercial billing rates and current order volume.</p>
              </div>
            </div>
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => {
                setShowAllBusinesses(true);
                setBusinessPage(1);
              }}
              className="rounded-xl border-slate-200 text-xs font-semibold text-slate-700 hover:bg-slate-50"
            >
              View all <ArrowUpRight className="ml-1 h-3.5 w-3.5" />
            </Button>
          </div>

          {/* Quick Filters */}
          <div className="flex flex-wrap items-center gap-2 border-b border-slate-100 p-3 bg-slate-50/50">
            <div className="relative min-w-48 flex-1">
              <Search className="absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-slate-400" />
              <input
                type="text"
                value={businessSearch}
                onChange={(e) => setBusinessSearch(e.target.value)}
                placeholder="Search name, slug or phone"
                className="h-8.5 w-full rounded-lg border border-slate-200 bg-white pl-8 pr-3 text-xs text-slate-900 placeholder:text-slate-400 focus:border-[#16A34A] focus:outline-none focus:ring-1 focus:ring-[#16A34A]"
              />
            </div>
            <select
              aria-label="Filter by billing status"
              value={billingStatus}
              onChange={(e) => setBillingStatus(e.target.value)}
              className="h-8.5 rounded-lg border border-slate-200 bg-white px-2.5 text-xs text-slate-700 focus:border-[#16A34A] focus:outline-none"
            >
              <option value="">All statuses</option>
              <option value="active">Active</option>
              <option value="paused">Paused</option>
            </select>
            <select
              aria-label="Filter by pricing configuration"
              value={pricing}
              onChange={(e) => setPricing(e.target.value)}
              className="h-8.5 rounded-lg border border-slate-200 bg-white px-2.5 text-xs text-slate-700 focus:border-[#16A34A] focus:outline-none"
            >
              <option value="">Any pricing</option>
              <option value="configured">Configured</option>
              <option value="missing">Not configured</option>
            </select>
            <select
              aria-label="Sort businesses"
              value={sort}
              onChange={(e) => setSort(e.target.value)}
              className="h-8.5 rounded-lg border border-slate-200 bg-white px-2.5 text-xs text-slate-700 focus:border-[#16A34A] focus:outline-none"
            >
              <option value="name">Sort by name</option>
              <option value="outstanding">Highest outstanding</option>
              <option value="eligible_value">Highest eligible value</option>
              <option value="billable_orders">Most orders</option>
            </select>
          </div>

          {/* Table content */}
          <BusinessTable
            query={businessesPreviewQuery}
            navigate={navigate}
            onRetry={() => businessesPreviewQuery.refetch()}
          />
        </section>

        {/* Billing Statements */}
        <section className="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-xs">
          <div className="flex items-center justify-between border-b border-slate-100 p-5">
            <div className="flex items-center gap-3">
              <div className="flex h-9 w-9 items-center justify-center rounded-xl bg-emerald-50 text-[#16A34A]">
                <FileText className="h-4.5 w-4.5" />
              </div>
              <div>
                <h2 className="text-sm font-bold text-slate-900">Billing Statements</h2>
                <p className="text-xs text-slate-500">Track monthly statement finalization and collections.</p>
              </div>
            </div>
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => {
                setShowAllStatements(true);
                setStatementPage(1);
              }}
              className="rounded-xl border-slate-200 text-xs font-semibold text-slate-700 hover:bg-slate-50"
            >
              View all <ArrowUpRight className="ml-1 h-3.5 w-3.5" />
            </Button>
          </div>

          {/* Statements Toolbar */}
          <div className="flex flex-wrap items-center gap-2 border-b border-slate-100 p-3 bg-slate-50/50">
            <div className="relative min-w-40 flex-1">
              <Search className="absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-slate-400" />
              <input
                type="text"
                value={statementSearch}
                onChange={(e) => setStatementSearch(e.target.value)}
                placeholder="Search statement #"
                className="h-8.5 w-full rounded-lg border border-slate-200 bg-white pl-8 pr-3 text-xs text-slate-900 placeholder:text-slate-400 focus:border-[#16A34A] focus:outline-none focus:ring-1 focus:ring-[#16A34A]"
              />
            </div>
            <select
              aria-label="Filter by statement status"
              value={statementStatus}
              onChange={(e) => setStatementStatus(e.target.value)}
              className="h-8.5 rounded-lg border border-slate-200 bg-white px-2.5 text-xs text-slate-700 focus:border-[#16A34A] focus:outline-none"
            >
              <option value="">All statuses</option>
              <option value="open">Open</option>
              <option value="finalized">Finalized</option>
            </select>
            <select
              aria-label="Filter by collection status"
              value={collectionStatus}
              onChange={(e) => setCollectionStatus(e.target.value)}
              className="h-8.5 rounded-lg border border-slate-200 bg-white px-2.5 text-xs text-slate-700 focus:border-[#16A34A] focus:outline-none"
            >
              <option value="">All collections</option>
              <option value="unpaid">Unpaid</option>
              <option value="partial">Partial</option>
              <option value="paid">Paid</option>
            </select>
          </div>

          {/* Statements Table */}
          <StatementTable
            query={statementsPreviewQuery}
            onSelectStatement={setSelectedStatement}
            navigate={navigate}
            onRetry={() => statementsPreviewQuery.refetch()}
          />
        </section>
      </div>

      {/* Sheet 1: View All Businesses Modal */}
      <Sheet open={showAllBusinesses} onOpenChange={setShowAllBusinesses}>
        <SheetContent side="right" className="w-full sm:max-w-2xl lg:max-w-3xl overflow-y-auto p-6">
          <SheetHeader className="border-b border-slate-100 pb-4">
            <div className="flex items-center justify-between">
              <div>
                <SheetTitle className="text-lg font-bold text-slate-900">All Billed Businesses</SheetTitle>
                <SheetDescription className="text-xs text-slate-500">
                  Full paginated directory of businesses and their commercial billing ledger states.
                </SheetDescription>
              </div>
              {allBusinessesQuery.data?.meta && (
                <Badge variant="secondary" className="font-semibold text-xs">
                  {allBusinessesQuery.data.meta.total} Total
                </Badge>
              )}
            </div>
          </SheetHeader>

          <div className="mt-4 space-y-4">
            {/* Filter toolbar inside sheet */}
            <div className="flex flex-wrap gap-2">
              <div className="relative flex-1 min-w-48">
                <Search className="absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-slate-400" />
                <input
                  type="text"
                  value={businessSearch}
                  onChange={(e) => setBusinessSearch(e.target.value)}
                  placeholder="Search name, slug, phone"
                  className="h-9 w-full rounded-xl border border-slate-200 bg-white pl-8 pr-3 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none focus:ring-1 focus:ring-[#16A34A]"
                />
              </div>
              <select
                aria-label="Filter by billing status in sheet"
                value={billingStatus}
                onChange={(e) => {
                  setBillingStatus(e.target.value);
                  setBusinessPage(1);
                }}
                className="h-9 rounded-xl border border-slate-200 bg-white px-3 text-xs text-slate-700"
              >
                <option value="">All statuses</option>
                <option value="active">Active</option>
                <option value="paused">Paused</option>
              </select>
              <select
                aria-label="Filter by pricing in sheet"
                value={pricing}
                onChange={(e) => {
                  setPricing(e.target.value);
                  setBusinessPage(1);
                }}
                className="h-9 rounded-xl border border-slate-200 bg-white px-3 text-xs text-slate-700"
              >
                <option value="">Any pricing</option>
                <option value="configured">Configured</option>
                <option value="missing">Not configured</option>
              </select>
              <select
                aria-label="Sort businesses in sheet"
                value={sort}
                onChange={(e) => {
                  setSort(e.target.value);
                  setBusinessPage(1);
                }}
                className="h-9 rounded-xl border border-slate-200 bg-white px-3 text-xs text-slate-700"
              >
                <option value="name">Sort by name</option>
                <option value="outstanding">Highest outstanding</option>
                <option value="eligible_value">Highest eligible value</option>
                <option value="billable_orders">Most orders</option>
              </select>
            </div>

            {/* Table */}
            <div className="rounded-xl border border-slate-200/80 overflow-hidden">
              <BusinessTable
                query={allBusinessesQuery}
                navigate={navigate}
                onRetry={() => allBusinessesQuery.refetch()}
              />
            </div>

            {/* Pagination Controls */}
            {allBusinessesQuery.data?.meta && (
              <PaginationBar
                meta={allBusinessesQuery.data.meta}
                page={businessPage}
                setPage={setBusinessPage}
              />
            )}
          </div>
        </SheetContent>
      </Sheet>

      {/* Sheet 2: View All Statements Modal */}
      <Sheet open={showAllStatements} onOpenChange={setShowAllStatements}>
        <SheetContent side="right" className="w-full sm:max-w-2xl lg:max-w-3xl overflow-y-auto p-6">
          <SheetHeader className="border-b border-slate-100 pb-4">
            <div className="flex items-center justify-between">
              <div>
                <SheetTitle className="text-lg font-bold text-slate-900">All Billing Statements</SheetTitle>
                <SheetDescription className="text-xs text-slate-500">
                  Full paginated list of billing statements and collections across all businesses.
                </SheetDescription>
              </div>
              {allStatementsQuery.data?.meta && (
                <Badge variant="secondary" className="font-semibold text-xs">
                  {allStatementsQuery.data.meta.total} Total
                </Badge>
              )}
            </div>
          </SheetHeader>

          <div className="mt-4 space-y-4">
            <div className="flex flex-wrap gap-2">
              <div className="relative flex-1 min-w-48">
                <Search className="absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-slate-400" />
                <input
                  type="text"
                  value={statementSearch}
                  onChange={(e) => setStatementSearch(e.target.value)}
                  placeholder="Search statement number"
                  className="h-9 w-full rounded-xl border border-slate-200 bg-white pl-8 pr-3 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none focus:ring-1 focus:ring-[#16A34A]"
                />
              </div>
              <select
                aria-label="Filter by statement status in sheet"
                value={statementStatus}
                onChange={(e) => {
                  setStatementStatus(e.target.value);
                  setStatementPage(1);
                }}
                className="h-9 rounded-xl border border-slate-200 bg-white px-3 text-xs text-slate-700"
              >
                <option value="">All statuses</option>
                <option value="open">Open</option>
                <option value="finalized">Finalized</option>
              </select>
              <select
                aria-label="Filter by collection status in sheet"
                value={collectionStatus}
                onChange={(e) => {
                  setCollectionStatus(e.target.value);
                  setStatementPage(1);
                }}
                className="h-9 rounded-xl border border-slate-200 bg-white px-3 text-xs text-slate-700"
              >
                <option value="">All collections</option>
                <option value="unpaid">Unpaid</option>
                <option value="partial">Partial</option>
                <option value="paid">Paid</option>
              </select>
            </div>

            <div className="rounded-xl border border-slate-200/80 overflow-hidden">
              <StatementTable
                query={allStatementsQuery}
                onSelectStatement={setSelectedStatement}
                navigate={navigate}
                onRetry={() => allStatementsQuery.refetch()}
              />
            </div>

            {allStatementsQuery.data?.meta && (
              <PaginationBar
                meta={allStatementsQuery.data.meta}
                page={statementPage}
                setPage={setStatementPage}
              />
            )}
          </div>
        </SheetContent>
      </Sheet>

      {/* Sheet 3: Statement Detail Drawer */}
      {selectedStatement && (
        <StatementDetailSheet
          statement={selectedStatement}
          onClose={() => setSelectedStatement(null)}
          navigate={navigate}
        />
      )}
    </div>
  );
}

// ----------------------------------------------------------------------
// KPI Section Component
// ----------------------------------------------------------------------

function KpiSection({
  query,
  kpis,
}: {
  query: { isLoading: boolean; isError: boolean; refetch: () => void };
  kpis?: CommercialKpis;
}) {
  if (query.isLoading) {
    return (
      <div className="space-y-4">
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
          {[1, 2, 3, 4].map((i) => (
            <Skeleton key={i} className="h-28 rounded-2xl" />
          ))}
        </div>
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
          {[5, 6, 7, 8].map((i) => (
            <Skeleton key={i} className="h-28 rounded-2xl" />
          ))}
        </div>
      </div>
    );
  }

  if (query.isError || !kpis) {
    return (
      <div className="rounded-2xl border border-rose-200 bg-rose-50/50 p-6 text-center">
        <AlertCircle className="mx-auto h-6 w-6 text-rose-600" />
        <p className="mt-2 text-sm font-semibold text-rose-700">Commercial billing data could not be loaded.</p>
        <p className="mt-1 text-xs text-rose-500">No fallback values are displayed to avoid misleading calculations.</p>
        <Button
          type="button"
          variant="outline"
          size="sm"
          onClick={() => query.refetch()}
          className="mt-3 rounded-xl border-rose-300 text-rose-700 hover:bg-rose-100 text-xs"
        >
          <RefreshCw className="mr-1.5 h-3.5 w-3.5" /> Retry
        </Button>
      </div>
    );
  }

  const accrualCards = [
    {
      label: 'Active Billed Businesses',
      value: kpis.active_billed_businesses.toLocaleString(),
      helper: 'Active pricing contracts',
      icon: Building2,
    },
    {
      label: 'Billable Orders',
      value: kpis.billable_orders.toLocaleString(),
      helper: 'Commercially evaluated',
      icon: Receipt,
    },
    {
      label: 'Eligible Order Value',
      value: kpis.eligible_order_value.formatted,
      helper: 'Gross charging base',
      icon: CircleDollarSign,
    },
    {
      label: 'Accrued Gross Fee',
      value: kpis.accrued_gross_fee ? kpis.accrued_gross_fee.formatted : kpis.gross_revenue.formatted,
      helper: 'Order ledger accrual (unfinalized + finalized)',
      icon: WalletCards,
      highlight: true,
    },
  ];

  const settlementCards = [
    {
      label: 'Statemented / Finalized Payable',
      value: kpis.finalized_payable?.formatted ?? kpis.statemented_payable?.formatted ?? kpis.net_revenue.formatted,
      helper: 'Closed statement payable',
      icon: FileText,
    },
    {
      label: 'Adjustments',
      value: kpis.adjustments.formatted,
      helper: 'Manual waivers & credits',
      icon: Landmark,
    },
    {
      label: 'Collected',
      value: kpis.collected.formatted,
      helper: 'Recorded statement receipts',
      icon: CircleDollarSign,
    },
    {
      label: 'Outstanding',
      value: kpis.outstanding.formatted,
      helper: 'Unpaid finalized balance',
      icon: WalletCards,
      alert: kpis.outstanding.minor > 0,
    },
  ];

  return (
    <div className="space-y-4">
      {/* Group A: Order-Ledger Accrual */}
      <div>
        <div className="mb-2 flex items-center justify-between">
          <span className="text-xs font-bold uppercase tracking-wider text-slate-500">
            Order Ledger Accrual (Real-Time)
          </span>
          <span className="text-[11px] text-slate-400">Evaluated completed orders</span>
        </div>
        <div className="grid grid-cols-2 gap-3 xl:grid-cols-4">
          {accrualCards.map((c) => (
            <div
              key={c.label}
              className={cn(
                'rounded-2xl border bg-white p-4 shadow-xs transition-shadow',
                c.highlight ? 'border-emerald-300 ring-1 ring-emerald-500/20' : 'border-slate-200/80'
              )}
            >
              <div className="flex items-center justify-between">
                <c.icon className="h-4.5 w-4.5 text-[#16A34A]" />
                {c.highlight && (
                  <span className="rounded-full bg-emerald-50 px-2 py-0.5 text-[9px] font-bold uppercase text-[#16A34A]">
                    Ledger
                  </span>
                )}
              </div>
              <div className="mt-3 text-xs font-semibold text-slate-500">{c.label}</div>
              <div className="mt-1 text-xl sm:text-2xl font-bold tracking-tight text-slate-900">{c.value}</div>
              <div className="mt-1 text-[11px] text-slate-400">{c.helper}</div>
            </div>
          ))}
        </div>
      </div>

      {/* Group B: Statement / Settlement Accounting */}
      <div>
        <div className="mb-2 flex items-center justify-between">
          <span className="text-xs font-bold uppercase tracking-wider text-slate-500">
            Statement &amp; Settlement Accounting
          </span>
          <span className="text-[11px] text-slate-400">Monthly finalized ledgers</span>
        </div>
        <div className="grid grid-cols-2 gap-3 xl:grid-cols-4">
          {settlementCards.map((c) => (
            <div
              key={c.label}
              className={cn(
                'rounded-2xl border bg-white p-4 shadow-xs',
                c.alert ? 'border-amber-300 ring-1 ring-amber-400/20' : 'border-slate-200/80'
              )}
            >
              <div className="flex items-center justify-between">
                <c.icon className="h-4.5 w-4.5 text-slate-700" />
                {c.alert && (
                  <span className="rounded-full bg-amber-50 px-2 py-0.5 text-[9px] font-bold uppercase text-amber-700">
                    Receivable
                  </span>
                )}
              </div>
              <div className="mt-3 text-xs font-semibold text-slate-500">{c.label}</div>
              <div className="mt-1 text-xl sm:text-2xl font-bold tracking-tight text-slate-900">{c.value}</div>
              <div className="mt-1 text-[11px] text-slate-400">{c.helper}</div>
            </div>
          ))}
        </div>
      </div>
    </div>
  );
}

// ----------------------------------------------------------------------
// Business Table Component
// ----------------------------------------------------------------------

function BusinessTable({
  query,
  navigate,
  onRetry,
}: {
  query: { isLoading: boolean; isError: boolean; data?: { data: CommercialBusiness[]; meta?: Page<CommercialBusiness>['meta'] } };
  navigate: (path: string) => void;
  onRetry: () => void;
}) {
  if (query.isLoading) {
    return (
      <div className="p-4 space-y-2">
        {[1, 2, 3, 4, 5].map((i) => (
          <Skeleton key={i} className="h-12 w-full rounded-xl" />
        ))}
      </div>
    );
  }

  if (query.isError || !query.data) {
    return (
      <div className="p-8 text-center text-xs text-rose-700">
        <AlertCircle className="mx-auto mb-2 h-5 w-5 text-rose-600" />
        <p>Businesses could not be loaded.</p>
        <Button
          type="button"
          variant="outline"
          size="sm"
          onClick={onRetry}
          className="mt-3 rounded-xl border-rose-300 text-xs"
        >
          Retry
        </Button>
      </div>
    );
  }

  const rows = query.data.data;

  if (rows.length === 0) {
    return (
      <div className="p-8 text-center text-xs text-slate-500">
        No billed businesses match these filters. Try clearing search terms or changing status.
      </div>
    );
  }

  return (
    <div className="overflow-x-auto">
      <table className="w-full min-w-[760px] text-left text-xs">
        <thead className="border-b border-slate-100 bg-slate-50/75 text-[10px] uppercase font-bold text-slate-500 tracking-wider">
          <tr>
            <th className="px-3.5 py-3">Business</th>
            <th className="px-3.5 py-3">Status</th>
            <th className="px-3.5 py-3">Current Rate</th>
            <th className="px-3.5 py-3 text-right">Orders</th>
            <th className="px-3.5 py-3 text-right">Eligible Value</th>
            <th className="px-3.5 py-3 text-right">Collected</th>
            <th className="px-3.5 py-3 text-right">Outstanding</th>
            <th className="px-3.5 py-3 text-center">Action</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">
          {rows.map((b) => (
            <tr key={b.id} className="hover:bg-slate-50/80 transition-colors">
              <td className="px-3.5 py-3 font-medium text-slate-900">
                <div className="font-semibold text-slate-900">{b.name}</div>
                <div className="text-[11px] text-slate-400">{b.slug}</div>
              </td>
              <td className="px-3.5 py-3">
                <AiStatusBadge status={b.billing_status} />
              </td>
              <td className="px-3.5 py-3 text-slate-700">
                {b.current_rate?.percent ?? <span className="text-slate-400">Not configured</span>}
              </td>
              <td className="px-3.5 py-3 text-right font-medium text-slate-900">{b.billable_orders}</td>
              <td className="px-3.5 py-3 text-right text-slate-700">{b.eligible_order_value.formatted}</td>
              <td className="px-3.5 py-3 text-right text-slate-700">{b.collected.formatted}</td>
              <td className="px-3.5 py-3 text-right font-bold text-slate-900">
                {b.outstanding.minor > 0 ? (
                  <span className="text-amber-700">{b.outstanding.formatted}</span>
                ) : (
                  b.outstanding.formatted
                )}
              </td>
              <td className="px-3.5 py-3 text-center">
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  onClick={() => navigate(`/admin/businesses/${b.id}?tab=commercial_billing`)}
                  className="rounded-xl border-slate-200 text-[11px] h-7 px-2.5 font-semibold text-slate-700 hover:bg-emerald-50 hover:text-[#16A34A] hover:border-emerald-300"
                >
                  Open billing <ArrowUpRight className="ml-1 h-3 w-3" />
                </Button>
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

// ----------------------------------------------------------------------
// Statements Table Component
// ----------------------------------------------------------------------

function StatementTable({
  query,
  onSelectStatement,
  navigate,
  onRetry,
}: {
  query: { isLoading: boolean; isError: boolean; data?: { data: Statement[]; meta?: Page<Statement>['meta'] } };
  onSelectStatement: (statement: Statement) => void;
  navigate: (path: string) => void;
  onRetry: () => void;
}) {
  if (query.isLoading) {
    return (
      <div className="p-4 space-y-2">
        {[1, 2, 3, 4, 5].map((i) => (
          <Skeleton key={i} className="h-12 w-full rounded-xl" />
        ))}
      </div>
    );
  }

  if (query.isError || !query.data) {
    return (
      <div className="p-8 text-center text-xs text-rose-700">
        <AlertCircle className="mx-auto mb-2 h-5 w-5 text-rose-600" />
        <p>Statements could not be loaded.</p>
        <Button
          type="button"
          variant="outline"
          size="sm"
          onClick={onRetry}
          className="mt-3 rounded-xl border-rose-300 text-xs"
        >
          Retry
        </Button>
      </div>
    );
  }

  const rows = query.data.data;

  if (rows.length === 0) {
    return (
      <div className="p-8 text-center text-xs text-slate-500">
        No statements found for this period or filters.
      </div>
    );
  }

  return (
    <div className="overflow-x-auto">
      <table className="w-full min-w-[700px] text-left text-xs">
        <thead className="border-b border-slate-100 bg-slate-50/75 text-[10px] uppercase font-bold text-slate-500 tracking-wider">
          <tr>
            <th className="px-3 py-3">Statement</th>
            <th className="px-3 py-3">Business</th>
            <th className="px-3 py-3">Period</th>
            <th className="px-3 py-3">Status</th>
            <th className="px-3 py-3">Collection</th>
            <th className="px-3 py-3 text-right">Final Payable</th>
            <th className="px-3 py-3 text-right">Outstanding</th>
            <th className="px-3 py-3 text-center">Action</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">
          {rows.map((s) => (
            <tr key={s.id} className="hover:bg-slate-50/80 transition-colors">
              <td className="px-3 py-3 font-semibold text-slate-900">{s.statement_number}</td>
              <td className="px-3 py-3 text-slate-700">
                {s.business?.name ? (
                  <button
                    type="button"
                    onClick={() => navigate(`/admin/businesses/${s.business!.id}?tab=commercial_billing`)}
                    className="font-medium text-slate-900 hover:text-[#16A34A] hover:underline"
                  >
                    {s.business.name}
                  </button>
                ) : (
                  <span className="text-slate-400">Unavailable</span>
                )}
              </td>
              <td className="px-3 py-3 text-[11px] text-slate-500">
                {formatLocalDate(s.period.start)} – {formatLocalDate(s.period.end)}
              </td>
              <td className="px-3 py-3">
                <AiStatusBadge status={s.statement_status} />
              </td>
              <td className="px-3 py-3">
                <AiStatusBadge status={s.collection_status} />
              </td>
              <td className="px-3 py-3 text-right font-medium text-slate-900">{s.final_payable.formatted}</td>
              <td className="px-3 py-3 text-right font-bold text-slate-900">
                {s.outstanding.minor > 0 ? (
                  <span className="text-amber-700">{s.outstanding.formatted}</span>
                ) : (
                  s.outstanding.formatted
                )}
              </td>
              <td className="px-3 py-3 text-center">
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  onClick={() => onSelectStatement(s)}
                  className="rounded-xl border-slate-200 text-[11px] h-7 px-2.5 font-semibold text-slate-700 hover:bg-slate-100"
                >
                  <Eye className="mr-1 h-3 w-3 text-slate-500" /> View
                </Button>
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

// ----------------------------------------------------------------------
// Statement Detail Sheet
// ----------------------------------------------------------------------

function StatementDetailSheet({
  statement: summary,
  onClose,
  navigate,
}: {
  statement: Statement;
  onClose: () => void;
  navigate: (path: string) => void;
}) {
  const businessId = summary.business?.id ?? '';
  const statementId = summary.id;

  const detailQuery = useQuery({
    queryKey: ['admin-commercial-statement-detail', businessId, statementId],
    queryFn: () => commercialBillingAdminApi.statement(businessId, statementId),
    enabled: Boolean(businessId && statementId),
  });

  const statement = detailQuery.data ?? summary;

  return (
    <Sheet open={true} onOpenChange={(open) => !open && onClose()}>
      <SheetContent side="right" className="w-full sm:max-w-xl overflow-y-auto p-6">
        <SheetHeader className="border-b border-slate-100 pb-4">
          <div className="flex items-start justify-between">
            <div>
              <p className="text-xs font-bold uppercase tracking-wider text-[#16A34A]">Statement Detail</p>
              <SheetTitle className="text-xl font-bold text-slate-900">{statement.statement_number}</SheetTitle>
              <SheetDescription className="text-xs text-slate-500">
                {statement.business?.name ?? 'Business'} · {formatLocalDate(statement.period.start)} –{' '}
                {formatLocalDate(statement.period.end)}
              </SheetDescription>
            </div>
          </div>
        </SheetHeader>

        {detailQuery.isLoading ? (
          <div className="mt-5 space-y-4">
            <Skeleton className="h-14 w-full rounded-xl" />
            <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
              {[1, 2, 3, 4, 5, 6, 7].map((i) => (
                <Skeleton key={i} className="h-20 rounded-xl" />
              ))}
            </div>
            <Skeleton className="h-36 w-full rounded-2xl" />
          </div>
        ) : detailQuery.isError ? (
          <div className="mt-5 rounded-2xl border border-rose-200 bg-rose-50/60 p-6 text-center text-xs text-rose-700">
            <AlertCircle className="mx-auto mb-2 h-6 w-6 text-rose-600" />
            <p className="font-semibold">Unable to fetch complete statement details.</p>
            <p className="mt-1 text-slate-500">Showing cached summary values.</p>
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => detailQuery.refetch()}
              className="mt-3 rounded-xl border-rose-300 text-xs text-rose-700 hover:bg-rose-100"
            >
              <RefreshCw className="mr-1.5 h-3.5 w-3.5" /> Retry
            </Button>
          </div>
        ) : (
          <div className="mt-5 space-y-5">
            {/* Status Bar */}
            <div className="flex items-center gap-3">
              <div>
                <span className="text-[10px] font-semibold text-slate-400 block uppercase">Statement Status</span>
                <AiStatusBadge status={statement.statement_status} />
              </div>
              <div>
                <span className="text-[10px] font-semibold text-slate-400 block uppercase">Collection Status</span>
                <AiStatusBadge status={statement.collection_status} />
              </div>
              {statement.finalized_at && (
                <div className="text-xs text-slate-500 ml-auto">
                  Finalized {new Date(statement.finalized_at).toLocaleDateString()}
                </div>
              )}
            </div>

            {/* Financial Breakdown Grid */}
            <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
              <StatCard label="Billable Orders" value={String(statement.billable_orders)} />
              <StatCard label="Eligible Value" value={statement.eligible_order_value.formatted} />
              <StatCard label="Gross Fee" value={statement.gross_fee.formatted} />
              <StatCard label="Adjustments" value={statement.adjustments.formatted} />
              <StatCard label="Final Payable" value={statement.final_payable.formatted} />
              <StatCard label="Collected" value={statement.settled.formatted} />
              <StatCard label="Outstanding" value={statement.outstanding.formatted} alert={statement.outstanding.minor > 0} />
            </div>

            {/* Action button */}
            {businessId && (
              <div className="rounded-2xl border border-slate-200/80 bg-slate-50/50 p-4">
                <p className="text-xs text-slate-600 mb-3">
                  Financial actions (finalization, collections, and waivers) are managed from the Business 360 accounting ledger.
                </p>
                <Button
                  type="button"
                  onClick={() => {
                    onClose();
                    navigate(`/admin/businesses/${businessId}?tab=commercial_billing`);
                  }}
                  className="w-full bg-[#16A34A] hover:bg-[#15803D] text-white text-xs font-semibold rounded-xl h-9"
                >
                  Open Business Billing <ArrowUpRight className="ml-1.5 h-3.5 w-3.5" />
                </Button>
              </div>
            )}

            {/* Included Orders */}
            {statement.included_orders && statement.included_orders.length > 0 && (
              <div className="rounded-2xl border border-slate-200/80 p-4">
                <h4 className="text-xs font-bold text-slate-900 mb-2">
                  Included Orders ({statement.included_orders.length})
                </h4>
                <div className="max-h-48 overflow-y-auto divide-y divide-slate-100 text-xs">
                  {statement.included_orders.map((o) => (
                    <div key={o.id} className="py-2 flex items-center justify-between">
                      <div>
                        <span className="font-semibold text-slate-900">{o.order_number}</span>
                        <span className="text-[11px] text-slate-400 ml-2">{o.source_label}</span>
                      </div>
                      <span className="font-semibold text-slate-700">{o.fee.formatted}</span>
                    </div>
                  ))}
                </div>
              </div>
            )}

            {/* Adjustment History */}
            {statement.adjustment_history && statement.adjustment_history.length > 0 && (
              <div className="rounded-2xl border border-slate-200/80 p-4">
                <h4 className="text-xs font-bold text-slate-900 mb-2">
                  Adjustment History ({statement.adjustment_history.length})
                </h4>
                <div className="max-h-40 overflow-y-auto divide-y divide-slate-100 text-xs">
                  {statement.adjustment_history.map((adj) => (
                    <div key={adj.id} className="py-2 flex items-center justify-between">
                      <div>
                        <span className="font-semibold text-slate-900 capitalize">{adj.type}</span>
                        <span className="text-[11px] text-slate-400 ml-2">{adj.reason}</span>
                      </div>
                      <span className="font-semibold text-slate-700">{adj.amount.formatted}</span>
                    </div>
                  ))}
                </div>
              </div>
            )}

            {/* Collections / Payments */}
            {statement.collections && statement.collections.length > 0 && (
              <div className="rounded-2xl border border-slate-200/80 p-4">
                <h4 className="text-xs font-bold text-slate-900 mb-2">
                  Recorded Payments ({statement.collections.length})
                </h4>
                <div className="max-h-40 overflow-y-auto divide-y divide-slate-100 text-xs">
                  {statement.collections.map((coll) => (
                    <div key={coll.id} className="py-2 flex items-center justify-between">
                      <div>
                        <span className="font-semibold text-slate-900">{new Date(coll.collected_at).toLocaleDateString()}</span>
                        {coll.reference && <span className="text-[11px] text-slate-400 ml-2">Ref: {coll.reference}</span>}
                      </div>
                      <span className="font-semibold text-emerald-700">{coll.amount.formatted}</span>
                    </div>
                  ))}
                </div>
              </div>
            )}
          </div>
        )}
      </SheetContent>
    </Sheet>
  );
}

// ----------------------------------------------------------------------
// Shared Helper Components & Functions
// ----------------------------------------------------------------------

function StatCard({ label, value, alert = false }: { label: string; value: string; alert?: boolean }) {
  return (
    <div
      className={cn(
        'rounded-xl border bg-white p-3 shadow-2xs',
        alert ? 'border-amber-300 bg-amber-50/30' : 'border-slate-200/80'
      )}
    >
      <div className="text-[10px] font-semibold text-slate-400 uppercase tracking-wide">{label}</div>
      <div className="mt-1 text-sm font-bold text-slate-900">{value}</div>
    </div>
  );
}

function PaginationBar({
  meta,
  page,
  setPage,
}: {
  meta: { current_page: number; last_page: number; per_page: number; total: number };
  page: number;
  setPage: (page: number) => void;
}) {
  const from = Math.min((meta.current_page - 1) * meta.per_page + 1, meta.total);
  const to = Math.min(meta.current_page * meta.per_page, meta.total);

  return (
    <div className="flex items-center justify-between pt-2 text-xs text-slate-500">
      <span>
        Showing {meta.total === 0 ? 0 : from}–{to} of {meta.total} records
      </span>
      <div className="flex items-center gap-2">
        <Button
          type="button"
          variant="outline"
          size="sm"
          disabled={page <= 1}
          onClick={() => setPage(page - 1)}
          className="rounded-xl border-slate-200 text-xs h-8 px-3"
        >
          Previous
        </Button>
        <span className="text-slate-700 font-semibold text-xs">
          {meta.current_page} / {meta.last_page || 1}
        </span>
        <Button
          type="button"
          variant="outline"
          size="sm"
          disabled={page >= meta.last_page}
          onClick={() => setPage(page + 1)}
          className="rounded-xl border-slate-200 text-xs h-8 px-3"
        >
          Next
        </Button>
      </div>
    </div>
  );
}

function formatLocalDate(value?: string | null): string {
  if (!value) return 'Not available';
  return new Date(value).toLocaleDateString();
}

function periodRange(
  period: string,
  customStart = '',
  customEnd = ''
): { period_start: string; period_end: string } {
  if (period === 'custom' && customStart && customEnd) {
    const start = new Date(`${customStart}T00:00:00Z`);
    const endDate = new Date(`${customEnd}T00:00:00Z`);
    endDate.setUTCDate(endDate.getUTCDate() + 1);
    return {
      period_start: start.toISOString(),
      period_end: endDate.toISOString(),
    };
  }
  const now = new Date();
  const start = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() + (period === 'previous' ? -1 : 0), 1));
  const end = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() + (period === 'previous' ? 0 : 1), 1));
  return { period_start: start.toISOString(), period_end: end.toISOString() };
}
