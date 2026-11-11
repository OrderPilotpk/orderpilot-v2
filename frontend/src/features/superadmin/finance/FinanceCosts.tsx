import React, { useState, useEffect, useMemo } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useSearchParams } from 'react-router-dom';
import {
  AlertCircle,
  AlertTriangle,
  ArrowUpDown,
  Building2,
  Calendar,
  CheckCircle2,
  ChevronDown,
  Clock,
  Cpu,
  DollarSign,
  Eye,
  Info,
  Key,
  Layers,
  Loader2,
  Receipt,
  RefreshCw,
  Search,
  Server,
  Sparkles,
  Zap,
} from 'lucide-react';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '../../../components/ui/card';
import { Input } from '../../../components/ui/input';
import { Skeleton } from '../../../components/ui/skeleton';
import { adminAiApi, AdminBusinessRow, ProviderCostSummary } from '../ai/api/adminAiApi';
import { displayMoney } from '../ai/api/adminAiViewModels';
import { Money } from '../../settings/api/aiUsageApi';
import { getFinancePeriodRange } from './financePeriod';
import { RestaurantCostDetailSheet } from './RestaurantCostDetailSheet';

type SortOption = 'managed_cost' | 'total_cost' | 'byok_cost' | 'unresolved_cost' | 'calls' | 'name';

export function FinanceCosts() {
  const [searchParams, setSearchParams] = useSearchParams();

  // Period from URL (preserves section=costs)
  const period = searchParams.get('period') || 'current';
  const urlStart = searchParams.get('start') || '';
  const urlEnd = searchParams.get('end') || '';

  const [customStart, setCustomStart] = useState(urlStart);
  const [customEnd, setCustomEnd] = useState(urlEnd);
  const [customError, setCustomError] = useState<string | null>(null);

  const range = useMemo(() => {
    return getFinancePeriodRange(period, urlStart, urlEnd);
  }, [period, urlStart, urlEnd]);

  const updatePeriod = (newPeriod: string, startVal?: string, endVal?: string) => {
    const next = new URLSearchParams(searchParams);
    next.set('section', 'costs');
    next.set('period', newPeriod);
    if (newPeriod === 'custom' && startVal && endVal) {
      next.set('start', startVal);
      next.set('end', endVal);
    } else {
      next.delete('start');
      next.delete('end');
    }
    setSearchParams(next, { replace: true });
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
    updatePeriod('custom', customStart, customEnd);
  };

  const handleResetPeriod = () => {
    setCustomStart('');
    setCustomEnd('');
    setCustomError(null);
    updatePeriod('current');
  };

  // Table Filters State
  const [search, setSearch] = useState('');
  const [debouncedSearch, setDebouncedSearch] = useState('');
  const [sort, setSort] = useState<SortOption>('managed_cost');
  const [direction, setDirection] = useState<'asc' | 'desc'>('desc');
  const [page, setPage] = useState(1);

  // Selected Business for Detail Sheet
  const [selectedBusiness, setSelectedBusiness] = useState<AdminBusinessRow | null>(null);
  const [sheetOpen, setSheetOpen] = useState(false);

  // Debounce search
  useEffect(() => {
    const timer = setTimeout(() => {
      setDebouncedSearch(search);
      setPage(1);
    }, 400);
    return () => clearTimeout(timer);
  }, [search]);

  // Overview Query (drives headline cards and quality indicators)
  const overviewQuery = useQuery({
    queryKey: ['finance-ai-costs-overview', range.period_start, range.period_end],
    queryFn: () =>
      adminAiApi.getOverview({
        date_from: range.period_start,
        date_to: range.period_end,
      }),
  });

  // Businesses Query (server-sorted, paginated, filtered by date period)
  const businessesQuery = useQuery({
    queryKey: [
      'finance-ai-costs-businesses',
      range.period_start,
      range.period_end,
      debouncedSearch,
      sort,
      direction,
      page,
    ],
    queryFn: () =>
      adminAiApi.getBusinesses({
        search: debouncedSearch.trim() || undefined,
        date_from: range.period_start,
        date_to: range.period_end,
        sort,
        direction,
        page,
        per_page: 15,
      }),
  });

  const overview = overviewQuery.data;
  const businesses = businessesQuery.data?.data || [];
  const meta = businessesQuery.data?.meta;

  const managedSummary = overview?.provider_costs?.managed;
  const byokSummary = overview?.provider_costs?.byok;
  const totalSummary = overview?.provider_costs?.total;
  const unclassifiedSummary = overview?.provider_costs?.unclassified;

  const managedCostPkr = managedSummary?.pkr;
  const managedCostUsd = managedSummary?.usd;
  const managedUnconverted = managedSummary?.pkr_unconverted_call_count ?? 0;

  const byokCostPkr = byokSummary?.pkr;
  const byokCostUsd = byokSummary?.usd;
  const byokUnconverted = byokSummary?.pkr_unconverted_call_count ?? 0;

  const totalCostPkr = totalSummary?.pkr ?? overview?.internal_provider_cost?.pkr;
  const totalCostUsd = totalSummary?.usd ?? overview?.internal_provider_cost?.usd;
  const totalUnconverted = totalSummary?.pkr_unconverted_call_count ?? overview?.pkr_unconverted_call_count ?? 0;

  const unclassifiedCostPkr = unclassifiedSummary?.pkr;
  const unclassifiedCostUsd = unclassifiedSummary?.usd;

  const unresolvedCalls = overview?.unresolved_cost_calls ?? 0;
  const incompleteCalls = overview?.calls?.incomplete_metering ?? 0;
  const pkrUnconvertedCalls = overview?.pkr_unconverted_call_count ?? overview?.provider_costs?.pkr_unconverted_call_count ?? 0;
  const failedCalls = overview?.calls?.failed ?? 0;
  const fallbacks = overview?.calls?.fallbacks ?? 0;
  const totalCalls = overview?.calls?.total ?? 0;
  const successfulCalls = overview?.calls?.successful ?? 0;
  const successRate = totalCalls > 0 ? Math.round((successfulCalls / totalCalls) * 1000) / 10 : 100;

  const unclassifiedMinor = unclassifiedCostPkr?.display_minor ?? 0;

  const handleOpenDetail = (biz: AdminBusinessRow) => {
    setSelectedBusiness(biz);
    setSheetOpen(true);
  };

  return (
    <div className="space-y-6">
      {/* Activity Period Controls */}
      <div className="flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs md:flex-row md:items-center md:justify-between">
        <div className="flex items-center gap-2">
          <Calendar className="h-4 w-4 text-slate-500" />
          <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">Activity Period:</span>
          <span className="text-sm font-semibold text-slate-900">{range.label}</span>
        </div>

        <div className="flex flex-wrap items-center gap-2">
          <Button
            type="button"
            size="sm"
            variant={period === 'current' ? 'default' : 'outline'}
            onClick={() => updatePeriod('current')}
            className="h-8 text-xs font-medium"
          >
            Current Month
          </Button>
          <Button
            type="button"
            size="sm"
            variant={period === 'previous' ? 'default' : 'outline'}
            onClick={() => updatePeriod('previous')}
            className="h-8 text-xs font-medium"
          >
            Previous Month
          </Button>
          <Button
            type="button"
            size="sm"
            variant={period === 'custom' ? 'default' : 'outline'}
            onClick={() => updatePeriod('custom', customStart, customEnd)}
            className="h-8 text-xs font-medium"
          >
            Custom Range
          </Button>
          {period === 'custom' && (
            <Button
              type="button"
              size="sm"
              variant="ghost"
              onClick={handleResetPeriod}
              className="h-8 text-xs text-slate-500"
            >
              Reset
            </Button>
          )}
        </div>
      </div>

      {period === 'custom' && (
        <div className="flex flex-wrap items-center gap-3 rounded-xl border border-slate-200 bg-slate-50/80 p-3 text-xs">
          <span className="text-slate-600 font-medium">Select Range:</span>
          <Input
            type="date"
            value={customStart}
            onChange={(e) => setCustomStart(e.target.value)}
            className="h-8 w-36 bg-white text-xs"
          />
          <span className="text-slate-400">to</span>
          <Input
            type="date"
            value={customEnd}
            onChange={(e) => setCustomEnd(e.target.value)}
            className="h-8 w-36 bg-white text-xs"
          />
          <Button type="button" size="sm" onClick={handleApplyCustom} className="h-8 text-xs">
            Apply Range
          </Button>
          {customError && <span className="text-rose-600 font-medium">{customError}</span>}
        </div>
      )}

      {/* Primary Headline Financial Cost Cards */}
      {overviewQuery.isLoading ? (
        <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
          {[1, 2, 3].map((i) => (
            <Skeleton key={i} className="h-36 rounded-2xl" />
          ))}
        </div>
      ) : overviewQuery.isError ? (
        <Card className="border-rose-200 bg-rose-50/60">
          <CardContent className="flex items-center justify-between p-6">
            <div className="flex items-center gap-3 text-rose-700">
              <AlertCircle className="h-5 w-5" />
              <div>
                <p className="font-semibold text-sm">Failed to load cost overview</p>
                <p className="text-xs text-rose-600">Please retry fetching provider telemetry data.</p>
              </div>
            </div>
            <Button variant="outline" size="sm" onClick={() => overviewQuery.refetch()}>
              <RefreshCw className="mr-2 h-4 w-4" /> Retry
            </Button>
          </CardContent>
        </Card>
      ) : (
        <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
          {/* Card 1: Managed AI Provider Cost */}
          <Card className="border-emerald-200/90 bg-emerald-50/20 shadow-xs relative overflow-hidden">
            <CardHeader className="pb-2">
              <div className="flex items-center justify-between">
                <Badge variant="outline" className="border-emerald-200 bg-emerald-50 text-[11px] font-semibold text-emerald-800">
                  OrderPilot Managed
                </Badge>
                <div className="flex h-8 w-8 items-center justify-center rounded-lg bg-emerald-100 text-emerald-700">
                  <Sparkles className="h-4 w-4" />
                </div>
              </div>
              <CardTitle className="text-sm font-semibold text-slate-800 mt-2">
                Managed AI Provider Cost
              </CardTitle>
            </CardHeader>
            <CardContent className="space-y-1.5">
              {managedCostPkr ? (
                <>
                  <div className="text-2xl font-bold tracking-tight text-slate-900">
                    {displayMoney(managedCostPkr)}
                  </div>
                  {managedCostUsd && (
                    <div className="text-xs text-slate-500 font-medium">
                      USD equivalent: {displayMoney(managedCostUsd)}
                    </div>
                  )}
                </>
              ) : managedUnconverted > 0 && managedCostUsd ? (
                <>
                  <div className="text-2xl font-bold tracking-tight text-slate-900 flex items-baseline gap-2">
                    {displayMoney(managedCostUsd)}
                    <span className="text-[10px] font-medium text-amber-700 bg-amber-50 border border-amber-200 rounded px-1.5 py-0.5">
                      Authoritative USD
                    </span>
                  </div>
                  <div className="text-xs text-amber-600 font-medium">
                    PKR conversion pending for {managedUnconverted} call(s).
                  </div>
                </>
              ) : (
                <div className="text-2xl font-bold tracking-tight text-slate-400">
                  {displayMoney(managedCostPkr)}
                </div>
              )}
              <p className="text-[11px] text-slate-500 pt-1 border-t border-slate-100 leading-tight">
                OrderPilot&apos;s own AI spend: metered managed-mode calls priced from the versioned Gemini catalog and, when Bedrock pricing is enabled, the configured AWS Bedrock price list. Calls that cannot be priced are counted under Cost Not Calculated, not as zero. Not reconciled against a provider invoice.
              </p>
            </CardContent>
          </Card>

          {/* Card 2: BYOK Metered Cost */}
          <Card className="border-purple-200/90 bg-purple-50/20 shadow-xs relative overflow-hidden">
            <CardHeader className="pb-2">
              <div className="flex items-center justify-between">
                <Badge variant="outline" className="border-purple-200 bg-purple-50 text-[11px] font-semibold text-purple-800">
                  Customer Owned Key
                </Badge>
                <div className="flex h-8 w-8 items-center justify-center rounded-lg bg-purple-100 text-purple-700">
                  <Key className="h-4 w-4" />
                </div>
              </div>
              <CardTitle className="text-sm font-semibold text-slate-800 mt-2">
                BYOK Metered Cost
              </CardTitle>
            </CardHeader>
            <CardContent className="space-y-1.5">
              {byokCostPkr ? (
                <>
                  <div className="text-2xl font-bold tracking-tight text-slate-900">
                    {displayMoney(byokCostPkr)}
                  </div>
                  {byokCostUsd && (
                    <div className="text-xs text-slate-500 font-medium">
                      USD equivalent: {displayMoney(byokCostUsd)}
                    </div>
                  )}
                </>
              ) : byokUnconverted > 0 && byokCostUsd ? (
                <>
                  <div className="text-2xl font-bold tracking-tight text-slate-900 flex items-baseline gap-2">
                    {displayMoney(byokCostUsd)}
                    <span className="text-[10px] font-medium text-amber-700 bg-amber-50 border border-amber-200 rounded px-1.5 py-0.5">
                      Authoritative USD
                    </span>
                  </div>
                  <div className="text-xs text-amber-600 font-medium">
                    PKR conversion pending for {byokUnconverted} call(s).
                  </div>
                </>
              ) : (
                <div className="text-2xl font-bold tracking-tight text-slate-400">
                  {displayMoney(byokCostPkr)}
                </div>
              )}
              <p className="text-[11px] text-slate-500 pt-1 border-t border-slate-100 leading-tight">
                Calculated provider value for restaurant-owned API keys. Not an OrderPilot provider expense.
              </p>
            </CardContent>
          </Card>

          {/* Card 3: Total Metered Provider Cost */}
          <Card className="border-slate-200 bg-white shadow-xs relative overflow-hidden">
            <CardHeader className="pb-2">
              <div className="flex items-center justify-between">
                <Badge variant="outline" className="border-slate-200 bg-slate-50 text-[11px] font-semibold text-slate-700">
                  Total Telemetry
                </Badge>
                <div className="flex h-8 w-8 items-center justify-center rounded-lg bg-slate-100 text-slate-700">
                  <Receipt className="h-4 w-4" />
                </div>
              </div>
              <CardTitle className="text-sm font-semibold text-slate-800 mt-2">
                Total Metered Provider Cost
              </CardTitle>
            </CardHeader>
            <CardContent className="space-y-1.5">
              {totalCostPkr ? (
                <>
                  <div className="text-2xl font-bold tracking-tight text-slate-900">
                    {displayMoney(totalCostPkr)}
                  </div>
                  {totalCostUsd && (
                    <div className="text-xs text-slate-500 font-medium">
                      USD equivalent: {displayMoney(totalCostUsd)}
                    </div>
                  )}
                </>
              ) : totalUnconverted > 0 && totalCostUsd ? (
                <>
                  <div className="text-2xl font-bold tracking-tight text-slate-900 flex items-baseline gap-2">
                    {displayMoney(totalCostUsd)}
                    <span className="text-[10px] font-medium text-amber-700 bg-amber-50 border border-amber-200 rounded px-1.5 py-0.5">
                      Authoritative USD
                    </span>
                  </div>
                  <div className="text-xs text-amber-600 font-medium">
                    PKR conversion pending for {totalUnconverted} call(s).
                  </div>
                </>
              ) : (
                <div className="text-2xl font-bold tracking-tight text-slate-400">
                  {displayMoney(totalCostPkr)}
                </div>
              )}
              <p className="text-[11px] text-slate-500 pt-1 border-t border-slate-100 leading-tight">
                Calculated metered provider cost across managed, BYOK and unclassified calls. Includes BYOK value, which is not an OrderPilot expense; use Managed AI Provider Cost for OrderPilot&apos;s own AI spend.
              </p>
            </CardContent>
          </Card>
        </div>
      )}

      {/* Cost Data Quality / Operational Attention Strip */}
      <div data-testid="data-quality-strip" className="rounded-xl border border-slate-200 bg-white p-3.5 shadow-xs">
        <div className="flex flex-wrap items-center justify-between gap-3 text-xs">
          <div className="flex items-center gap-2">
            <span className="font-semibold uppercase tracking-wider text-slate-500 text-[11px]">
              Data Quality:
            </span>
            {unresolvedCalls === 0 && incompleteCalls === 0 && unclassifiedMinor === 0 && pkrUnconvertedCalls === 0 ? (
              <Badge variant="outline" className="border-emerald-200 bg-emerald-50 text-emerald-700 font-medium">
                <CheckCircle2 className="h-3 w-3 mr-1" />
                All Recorded Calls Calculated
              </Badge>
            ) : (
              <Badge variant="outline" className="border-amber-200 bg-amber-50 text-amber-700 font-medium">
                <AlertTriangle className="h-3 w-3 mr-1" />
                Attention Required
              </Badge>
            )}
          </div>

          <div className="flex flex-wrap items-center gap-4 text-slate-600">
            <div className="flex items-center gap-1.5">
              <span className="text-slate-400">Cost Not Calculated:</span>
              <span className={unresolvedCalls > 0 ? 'font-semibold text-rose-600' : 'font-medium text-slate-700'}>
                {unresolvedCalls.toLocaleString()} calls
              </span>
            </div>

            <div className="flex items-center gap-1.5">
              <span className="text-slate-400">Incomplete Metering:</span>
              <span className={incompleteCalls > 0 ? 'font-semibold text-amber-600' : 'font-medium text-slate-700'}>
                {incompleteCalls.toLocaleString()} calls
              </span>
            </div>

            {pkrUnconvertedCalls > 0 && (
              <div className="flex items-center gap-1.5">
                <span className="text-slate-400">PKR Conversion Pending:</span>
                <span className="font-semibold text-amber-600">
                  {pkrUnconvertedCalls.toLocaleString()} calls
                </span>
              </div>
            )}

            {unclassifiedMinor > 0 && (
              <div className="flex items-center gap-1.5">
                <span className="text-slate-400">Unclassified Historical Cost:</span>
                <span className="font-semibold text-amber-600">
                  {displayMoney(unclassifiedCostPkr)}
                </span>
              </div>
            )}

            <div className="flex items-center gap-1.5 text-slate-400">
              <span>{failedCalls.toLocaleString()} failed</span>
              <span>·</span>
              <span>{fallbacks.toLocaleString()} fallbacks</span>
            </div>
          </div>
        </div>
      </div>

      {/* Informational Platform Cost Notice */}
      <div className="rounded-xl border border-sky-200/80 bg-sky-50/50 p-3.5 flex items-start gap-2.5 text-xs text-sky-900">
        <Info className="h-4 w-4 text-sky-600 mt-0.5 shrink-0" />
        <div className="space-y-0.5">
          <p className="font-semibold">Cost Coverage</p>
          <p className="text-sky-700 text-[11px] leading-relaxed" data-testid="cost-coverage-notice">
            Covers metered AI provider calls recorded by OrderPilot: Gemini, and AWS Bedrock (Nova and Claude models) when Bedrock pricing is enabled. Until then, and for any model or embedding call without a configured rate, those calls appear under Cost Not Calculated rather than as zero cost.
          </p>
          <p className="text-sky-700 text-[11px] leading-relaxed">
            Not tracked in this ledger: WhatsApp transport, hosting and infrastructure, and other operating expenses.
          </p>
        </div>
      </div>

      {/* Usage Context Row */}
      {overview && (
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
          <div className="rounded-xl border border-slate-200/80 bg-white p-3 shadow-xs">
            <span className="text-[11px] text-slate-500 font-medium block">Provider Calls</span>
            <span className="text-base font-bold text-slate-900 mt-0.5 block">
              {overview.calls.total.toLocaleString()}
            </span>
            <span className="text-[10px] text-slate-400 block">
              {overview.calls.successful.toLocaleString()} successful
            </span>
          </div>

          <div className="rounded-xl border border-slate-200/80 bg-white p-3 shadow-xs">
            <span className="text-[11px] text-slate-500 font-medium block">Input Tokens</span>
            <span className="text-base font-bold text-slate-900 mt-0.5 block">
              {overview.tokens.input.toLocaleString()}
            </span>
            <span className="text-[10px] text-slate-400 block">
              {overview.tokens.cached.toLocaleString()} cached
            </span>
          </div>

          <div className="rounded-xl border border-slate-200/80 bg-white p-3 shadow-xs">
            <span className="text-[11px] text-slate-500 font-medium block">Output Tokens</span>
            <span className="text-base font-bold text-slate-900 mt-0.5 block">
              {overview.tokens.output.toLocaleString()}
            </span>
            <span className="text-[10px] text-slate-400 block">
              {overview.tokens.thinking.toLocaleString()} thinking
            </span>
          </div>

          <div className="rounded-xl border border-slate-200/80 bg-white p-3 shadow-xs">
            <span className="text-[11px] text-slate-500 font-medium block">Success Rate</span>
            <span className="text-base font-bold text-slate-900 mt-0.5 block">
              {successRate}%
            </span>
            <span className="text-[10px] text-slate-400 block">
              {overview.calls.failed} failed calls
            </span>
          </div>

          <div className="rounded-xl border border-slate-200/80 bg-white p-3 shadow-xs">
            <span className="text-[11px] text-slate-500 font-medium block">Latency (P50 / P95)</span>
            <span className="text-base font-bold text-slate-900 mt-0.5 block">
              {overview.latency_ms.p50 === null ? '—' : `${overview.latency_ms.p50} / ${overview.latency_ms.p95 ?? '—'} ms`}
            </span>
            <span className="text-[10px] text-slate-400 block">
              Finalized attempts
            </span>
          </div>
        </div>
      )}

      {/* Cost Contributors by Restaurant Section */}
      <div className="rounded-2xl border border-slate-200/90 bg-white shadow-xs overflow-hidden">
        {/* Table Toolbar */}
        <div className="p-4 border-b border-slate-200 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between bg-slate-50/50">
          <div>
            <h3 className="text-sm font-bold text-slate-900">Cost Contributors by Restaurant</h3>
            <p className="text-xs text-slate-500">
              Provider costs attributed to each restaurant for the selected period.
            </p>
          </div>

          <div className="flex flex-wrap items-center gap-2">
            <div className="relative min-w-56">
              <Search className="absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-slate-400" />
              <Input
                type="text"
                placeholder="Search restaurant..."
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                className="h-8 pl-8 text-xs bg-white"
              />
            </div>

            <div className="flex items-center gap-1.5 text-xs text-slate-600">
              <span className="text-slate-400">Sort:</span>
              <select
                aria-label="Sort by cost metric"
                value={sort}
                onChange={(e) => {
                  setSort(e.target.value as SortOption);
                  setPage(1);
                }}
                className="h-8 rounded-lg border border-slate-200 bg-white px-2.5 text-xs text-slate-700 focus:outline-none"
              >
                <option value="managed_cost">Managed AI Cost</option>
                <option value="total_cost">Total Metered Cost</option>
                <option value="byok_cost">BYOK Metered Cost</option>
                <option value="unresolved_cost">Cost Not Calculated</option>
                <option value="calls">Call Volume</option>
                <option value="name">Restaurant Name</option>
              </select>

              <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => setDirection((d) => (d === 'asc' ? 'desc' : 'asc'))}
                className="h-8 px-2 text-xs"
                title={`Sort direction: ${direction.toUpperCase()}`}
              >
                <ArrowUpDown className="h-3.5 w-3.5 mr-1" />
                {direction.toUpperCase()}
              </Button>
            </div>
          </div>
        </div>

        {/* Table */}
        <div className="overflow-x-auto">
          <table className="w-full text-left text-xs">
            <thead className="border-b border-slate-200 bg-slate-50/75 text-[11px] font-semibold text-slate-600">
              <tr>
                <th className="py-3 px-4">Restaurant</th>
                <th className="py-3 px-3 text-right">Managed AI Cost</th>
                <th className="py-3 px-3 text-right">BYOK Metered Cost</th>
                <th className="py-3 px-3 text-right">Total Metered Cost</th>
                <th className="py-3 px-3 text-right">Calls</th>
                <th className="py-3 px-3 text-right">Tokens</th>
                <th className="py-3 px-3 text-center">Cost Not Calculated</th>
                <th className="py-3 px-3 text-right">Last Activity</th>
                <th className="py-3 px-4 text-right">Action</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100 text-slate-700">
              {businessesQuery.isLoading ? (
                Array.from({ length: 5 }).map((_, idx) => (
                  <tr key={idx}>
                    <td colSpan={9} className="py-3 px-4">
                      <Skeleton className="h-6 w-full" />
                    </td>
                  </tr>
                ))
              ) : businessesQuery.isError ? (
                <tr>
                  <td colSpan={9} className="py-8 text-center text-rose-600">
                    <AlertCircle className="mx-auto h-5 w-5 mb-1.5" />
                    Failed to load restaurant cost contributors.
                    <div className="mt-2">
                      <Button variant="outline" size="sm" onClick={() => businessesQuery.refetch()}>
                        Retry
                      </Button>
                    </div>
                  </td>
                </tr>
              ) : businesses.length === 0 ? (
                <tr>
                  <td colSpan={9} className="py-8 text-center text-slate-500">
                    No restaurant cost records found matching the criteria.
                  </td>
                </tr>
              ) : (
                businesses.map((biz) => {
                  const mSummary = biz.provider_costs?.managed;
                  const bSummary = biz.provider_costs?.byok;
                  const tSummary = biz.provider_costs?.total;
                  const unresolved = biz.unresolved_cost_calls ?? 0;

                  const formatCellMoney = (summary?: ProviderCostSummary | null, fallback?: Money | null) => {
                    if (summary?.pkr) {
                      return displayMoney(summary.pkr);
                    }
                    if ((summary?.pkr_unconverted_call_count ?? 0) > 0 && summary?.usd) {
                      return (
                        <span className="inline-flex items-center gap-1">
                          <span>{displayMoney(summary.usd)}</span>
                          <span className="text-[10px] text-amber-600 font-normal">(PKR pending)</span>
                        </span>
                      );
                    }
                    return displayMoney(summary?.pkr ?? fallback);
                  };

                  return (
                    <tr
                      key={biz.id}
                      onClick={() => handleOpenDetail(biz)}
                      className="hover:bg-slate-50/80 cursor-pointer transition-colors"
                    >
                      <td className="py-3 px-4">
                        <div className="font-semibold text-slate-900">{biz.name}</div>
                        <div className="flex items-center gap-1.5 mt-0.5">
                          <span className="text-[10px] text-slate-400 capitalize">{biz.type}</span>
                          <span className="text-slate-300">·</span>
                          <Badge
                            variant="outline"
                            className={
                              biz.provider_mode === 'business_api'
                                ? 'border-purple-200 bg-purple-50 text-[10px] text-purple-700 py-0 px-1'
                                : 'border-emerald-200 bg-emerald-50 text-[10px] text-emerald-700 py-0 px-1'
                            }
                          >
                            {biz.provider_mode === 'business_api' ? 'BYOK' : 'Managed'}
                          </Badge>
                        </div>
                      </td>

                      <td className="py-3 px-3 text-right font-medium text-emerald-700">
                        {formatCellMoney(mSummary)}
                      </td>

                      <td className="py-3 px-3 text-right font-medium text-purple-700">
                        {formatCellMoney(bSummary)}
                      </td>

                      <td className="py-3 px-3 text-right font-bold text-slate-900">
                        {formatCellMoney(tSummary, biz.provider_cost)}
                      </td>

                      <td className="py-3 px-3 text-right text-slate-600">
                        {biz.calls.toLocaleString()}
                      </td>

                      <td className="py-3 px-3 text-right text-slate-600">
                        {biz.tokens.toLocaleString()}
                      </td>

                      <td className="py-3 px-3 text-center">
                        {unresolved > 0 ? (
                          <Badge variant="outline" className="border-rose-200 bg-rose-50 text-rose-700 font-semibold text-[10px]">
                            {unresolved} calls
                          </Badge>
                        ) : (
                          <span className="text-slate-400">—</span>
                        )}
                      </td>

                      <td className="py-3 px-3 text-right text-slate-400 text-[11px]">
                        {biz.last_activity ? new Date(biz.last_activity).toLocaleDateString() : '—'}
                      </td>

                      <td className="py-3 px-4 text-right">
                        <Button
                          variant="ghost"
                          size="sm"
                          onClick={(e) => {
                            e.stopPropagation();
                            handleOpenDetail(biz);
                          }}
                          className="h-7 text-xs text-slate-600 hover:text-slate-900"
                        >
                          <Eye className="h-3.5 w-3.5 mr-1 text-slate-400" />
                          View
                        </Button>
                      </td>
                    </tr>
                  );
                })
              )}
            </tbody>
          </table>
        </div>

        {/* Pagination Toolbar */}
        {meta && meta.last_page > 1 && (
          <div className="p-3 border-t border-slate-200 flex items-center justify-between text-xs text-slate-500 bg-slate-50/50">
            <span>
              Page {meta.current_page} of {meta.last_page} ({meta.total} restaurants)
            </span>
            <div className="flex items-center gap-1.5">
              <Button
                variant="outline"
                size="sm"
                disabled={page <= 1}
                onClick={() => setPage((p) => Math.max(1, p - 1))}
                className="h-7 text-xs"
              >
                Previous
              </Button>
              <Button
                variant="outline"
                size="sm"
                disabled={page >= meta.last_page}
                onClick={() => setPage((p) => p + 1)}
                className="h-7 text-xs"
              >
                Next
              </Button>
            </div>
          </div>
        )}
      </div>

      {/* Restaurant Cost Detail Drawer */}
      <RestaurantCostDetailSheet
        business={selectedBusiness}
        open={sheetOpen}
        onOpenChange={setSheetOpen}
        periodLabel={range.label}
        dateFrom={range.period_start}
        dateTo={range.period_end}
      />
    </div>
  );
}
