import { useEffect, useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Link, useSearchParams } from 'react-router-dom';
import { AlertCircle, AlertTriangle, ArrowUpDown, Calendar, CheckCircle2, Eye, Info, Key, RefreshCw, Search, Sparkles } from 'lucide-react';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card, CardContent } from '../../../components/ui/card';
import { Input } from '../../../components/ui/input';
import { Skeleton } from '../../../components/ui/skeleton';
import { adminAiApi, type AdminBusinessRow, type ProviderCostSummary } from '../ai/api/adminAiApi';
import { displayMoney } from '../ai/api/adminAiViewModels';
import { FinanceSectionHeader } from './FinanceSectionHeader';
import { getFinancePeriodRange } from './financePeriod';
import { RestaurantCostDetailSheet } from './RestaurantCostDetailSheet';

type SortOption = 'managed_cost' | 'total_cost' | 'byok_cost' | 'unresolved_cost' | 'calls' | 'name';

/** A restaurant "has activity" when it made provider calls in the period (a call without a calculated cost counts too). */
export const hasAiActivity = (row: Pick<AdminBusinessRow, 'calls' | 'unresolved_cost_calls'>): boolean => (row.calls ?? 0) > 0 || (row.unresolved_cost_calls ?? 0) > 0;

/** One cost segment as the server reported it: PKR when converted, authoritative USD with a pending note otherwise, never a made-up zero. */
function CostFigure({ summary, unconverted, testId }: { summary?: ProviderCostSummary | null; unconverted: number; testId?: string }) {
  if (summary?.pkr) {
    return (
      <>
        <div className="text-2xl font-bold tracking-tight text-ink" data-testid={testId}>{displayMoney(summary.pkr)}</div>
        {summary.usd && <div className="text-xs font-medium text-ink-muted">USD equivalent: {displayMoney(summary.usd)}</div>}
      </>
    );
  }
  if (unconverted > 0 && summary?.usd) {
    return (
      <>
        <div className="flex items-baseline gap-2 text-2xl font-bold tracking-tight text-ink" data-testid={testId}>
          {displayMoney(summary.usd)}
          <span className="rounded border border-warning/30 bg-warning-soft px-1.5 py-0.5 text-xs font-medium text-warning">Authoritative USD</span>
        </div>
        <div className="text-xs font-medium text-warning">PKR conversion pending for {unconverted} call(s).</div>
      </>
    );
  }
  return <div className="text-2xl font-bold tracking-tight text-ink-subtle" data-testid={testId}>{displayMoney(summary?.pkr)}</div>;
}

export function FinanceCosts() {
  const [searchParams, setSearchParams] = useSearchParams();

  // Period from the URL (period / start / end)
  const period = searchParams.get('period') || 'current';
  const urlStart = searchParams.get('start') || '';
  const urlEnd = searchParams.get('end') || '';

  const [customStart, setCustomStart] = useState(urlStart);
  const [customEnd, setCustomEnd] = useState(urlEnd);
  const [customError, setCustomError] = useState<string | null>(null);

  const range = useMemo(() => getFinancePeriodRange(period, urlStart, urlEnd), [period, urlStart, urlEnd]);

  const updatePeriod = (newPeriod: string, startVal?: string, endVal?: string) => {
    const next = new URLSearchParams(searchParams);
    next.set('section', 'ai-costs');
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

  // Table filters. Busiest restaurants first: the activity filter below then hides only the tail of idle restaurants.
  const [search, setSearch] = useState('');
  const [debouncedSearch, setDebouncedSearch] = useState('');
  const [sort, setSort] = useState<SortOption>('calls');
  const [direction, setDirection] = useState<'asc' | 'desc'>('desc');
  const [page, setPage] = useState(1);
  const [showIdle, setShowIdle] = useState(false);

  const [selectedBusiness, setSelectedBusiness] = useState<AdminBusinessRow | null>(null);
  const [sheetOpen, setSheetOpen] = useState(false);

  useEffect(() => {
    const timer = setTimeout(() => {
      setDebouncedSearch(search);
      setPage(1);
    }, 400);
    return () => clearTimeout(timer);
  }, [search]);

  const overviewQuery = useQuery({
    queryKey: ['finance-ai-costs-overview', range.period_start, range.period_end],
    queryFn: () => adminAiApi.getOverview({ date_from: range.period_start, date_to: range.period_end }),
  });

  // Server-sorted, paginated and searched. The server has no "has activity" filter, so idle rows are hidden below, per page.
  const businessesQuery = useQuery({
    queryKey: ['finance-ai-costs-businesses', range.period_start, range.period_end, debouncedSearch, sort, direction, page],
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
  const rows = businessesQuery.data?.data || [];
  const meta = businessesQuery.data?.meta;
  const visibleRows = showIdle ? rows : rows.filter(hasAiActivity);
  const hiddenCount = rows.length - visibleRows.length;

  const managedSummary = overview?.provider_costs?.managed;
  const byokSummary = overview?.provider_costs?.byok;
  const totalSummary = overview?.provider_costs?.total;
  const unclassifiedCostPkr = overview?.provider_costs?.unclassified?.pkr;
  const totalCostPkr = totalSummary?.pkr ?? overview?.internal_provider_cost?.pkr;
  const totalCostUsd = totalSummary?.usd ?? overview?.internal_provider_cost?.usd;
  const totalUnconverted = totalSummary?.pkr_unconverted_call_count ?? overview?.pkr_unconverted_call_count ?? 0;

  const unresolvedCalls = overview?.unresolved_cost_calls ?? 0;
  const incompleteCalls = overview?.calls?.incomplete_metering ?? 0;
  const pkrUnconvertedCalls = overview?.pkr_unconverted_call_count ?? overview?.provider_costs?.pkr_unconverted_call_count ?? 0;
  const failedCalls = overview?.calls?.failed ?? 0;
  const fallbacks = overview?.calls?.fallbacks ?? 0;
  const totalCalls = overview?.calls?.total ?? 0;
  const successfulCalls = overview?.calls?.successful ?? 0;
  const unclassifiedMinor = unclassifiedCostPkr?.display_minor ?? 0;
  const dataIsClean = unresolvedCalls === 0 && incompleteCalls === 0 && unclassifiedMinor === 0 && pkrUnconvertedCalls === 0;

  const openDetail = (biz: AdminBusinessRow) => {
    setSelectedBusiness(biz);
    setSheetOpen(true);
  };

  const cellMoney = (summary?: ProviderCostSummary | null, fallback?: Parameters<typeof displayMoney>[0]) => {
    if (summary?.pkr) return displayMoney(summary.pkr);
    if ((summary?.pkr_unconverted_call_count ?? 0) > 0 && summary?.usd) {
      return (
        <span className="inline-flex flex-col items-end">
          <span>{displayMoney(summary.usd)}</span>
          <span className="text-xs font-normal text-warning">(PKR pending)</span>
        </span>
      );
    }
    return displayMoney(summary?.pkr ?? fallback);
  };

  const COLS = 7;

  return (
    <div className="space-y-5">
      <FinanceSectionHeader
        title="AI Costs"
        purpose="What OrderPilot pays AI providers, kept apart from AI usage on customers' own API keys. This is provider expense accounting; runtime health and diagnostics live in AI Monitoring."
        actions={<Link to="/admin/ai-monitoring" className="text-sm font-medium text-accent-strong hover:underline" data-testid="ai-monitoring-link">Open AI Monitoring →</Link>}
      />

      {/* Activity period */}
      <div className="flex flex-col gap-3 rounded-xl border border-line bg-paper p-3 md:flex-row md:items-center md:justify-between">
        <div className="flex items-center gap-2">
          <Calendar className="h-4 w-4 text-ink-muted" />
          <span className="text-xs font-semibold uppercase tracking-wider text-ink-muted">Activity Period:</span>
          <span className="text-sm font-semibold text-ink">{range.label}</span>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <Button type="button" size="sm" variant={period === 'current' ? 'default' : 'outline'} onClick={() => updatePeriod('current')} className="min-h-11 sm:min-h-0 sm:h-8 text-xs font-medium">Current Month</Button>
          <Button type="button" size="sm" variant={period === 'previous' ? 'default' : 'outline'} onClick={() => updatePeriod('previous')} className="min-h-11 sm:min-h-0 sm:h-8 text-xs font-medium">Previous Month</Button>
          <Button type="button" size="sm" variant={period === 'custom' ? 'default' : 'outline'} onClick={() => updatePeriod('custom', customStart, customEnd)} className="min-h-11 sm:min-h-0 sm:h-8 text-xs font-medium">Custom Range</Button>
          {period === 'custom' && <Button type="button" size="sm" variant="ghost" onClick={handleResetPeriod} className="min-h-11 sm:min-h-0 sm:h-8 text-xs text-ink-muted">Reset</Button>}
        </div>
      </div>

      {period === 'custom' && (
        <div className="flex flex-wrap items-center gap-3 rounded-xl border border-line bg-counter p-3 text-xs">
          <span className="font-medium text-ink-muted">Select Range:</span>
          <Input type="date" aria-label="Range start" value={customStart} onChange={(e) => setCustomStart(e.target.value)} className="min-h-11 sm:min-h-0 sm:h-8 w-36 bg-paper text-xs" />
          <span className="text-ink-subtle">to</span>
          <Input type="date" aria-label="Range end" value={customEnd} onChange={(e) => setCustomEnd(e.target.value)} className="min-h-11 sm:min-h-0 sm:h-8 w-36 bg-paper text-xs" />
          <Button type="button" size="sm" onClick={handleApplyCustom} className="min-h-11 sm:min-h-0 sm:h-8 text-xs">Apply Range</Button>
          {customError && <span className="font-medium text-danger">{customError}</span>}
        </div>
      )}

      {/* The two figures that matter, then the total as context */}
      {overviewQuery.isLoading ? (
        <div className="grid grid-cols-1 gap-4 md:grid-cols-2">{[1, 2].map((i) => <Skeleton key={i} className="h-32 rounded-2xl" />)}</div>
      ) : overviewQuery.isError ? (
        <Card className="border-danger/30 bg-danger-soft/60">
          <CardContent className="flex items-center justify-between p-5">
            <div className="flex items-center gap-3 text-danger">
              <AlertCircle className="h-5 w-5" />
              <div>
                <p className="text-sm font-semibold">Failed to load cost overview</p>
                <p className="text-xs text-danger">Please retry fetching provider telemetry data.</p>
              </div>
            </div>
            <Button variant="outline" size="sm" onClick={() => overviewQuery.refetch()}><RefreshCw className="mr-2 h-4 w-4" /> Retry</Button>
          </CardContent>
        </Card>
      ) : (
        <div className="space-y-3">
          <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
            <Card className="border-accent/30 bg-accent-soft/20 shadow-subtle" data-testid="card-managed">
              <CardContent className="space-y-1.5 p-5">
                <div className="flex items-center justify-between">
                  <Badge variant="outline" className="border-accent/30 bg-accent-soft text-xs font-semibold text-accent-strong">OrderPilot expense</Badge>
                  <Sparkles className="h-4 w-4 text-accent-strong" />
                </div>
                <h3 className="pt-1 text-sm font-semibold text-ink">Managed AI cost</h3>
                <CostFigure summary={managedSummary} unconverted={managedSummary?.pkr_unconverted_call_count ?? 0} />
                <p className="border-t border-line pt-1.5 text-xs leading-tight text-ink-muted">
                  Calls OrderPilot paid for with its own provider account. Calls that cannot be priced are counted under Cost Not Calculated, not as zero.
                </p>
              </CardContent>
            </Card>

            <Card className="border-purple-200/90 bg-purple-50/20 shadow-subtle" data-testid="card-byok">
              <CardContent className="space-y-1.5 p-5">
                <div className="flex items-center justify-between">
                  <Badge variant="outline" className="border-purple-200 bg-purple-50 text-xs font-semibold text-purple-800">Not an OrderPilot expense</Badge>
                  <Key className="h-4 w-4 text-purple-600" />
                </div>
                <h3 className="pt-1 text-sm font-semibold text-ink">Customer-key (BYOK) usage</h3>
                <CostFigure summary={byokSummary} unconverted={byokSummary?.pkr_unconverted_call_count ?? 0} />
                <p className="border-t border-line pt-1.5 text-xs leading-tight text-ink-muted">
                  Estimated provider value of calls made with restaurants' own API keys. The restaurant pays its provider directly.
                </p>
              </CardContent>
            </Card>
          </div>

          <p className="flex flex-wrap items-center gap-x-2 text-xs text-ink-muted" data-testid="total-metered">
            <span className="font-medium text-ink">Total metered usage:</span>
            <span className="font-semibold text-ink">{totalCostPkr ? displayMoney(totalCostPkr) : totalUnconverted > 0 && totalCostUsd ? `${displayMoney(totalCostUsd)} (PKR pending)` : displayMoney(totalCostPkr)}</span>
            <span className="text-ink-subtle">across managed, customer-key and unclassified calls. It includes customer-key value, so it is not OrderPilot's spend.</span>
          </p>
        </div>
      )}

      {/* Data quality: one line, loud only when something needs attention */}
      <div data-testid="data-quality-strip" className="rounded-xl border border-line bg-paper p-3">
        <div className="flex flex-wrap items-center justify-between gap-3 text-xs">
          <div className="flex flex-wrap items-center gap-2">
            <span className="text-xs font-semibold uppercase tracking-wider text-ink-muted">Data Quality:</span>
            {dataIsClean ? (
              <Badge variant="outline" className="border-accent/30 bg-accent-soft font-medium text-accent-strong">
                <CheckCircle2 className="mr-1 h-3 w-3" />
                {totalCalls === 0 ? 'No calls to calculate' : 'All Recorded Calls Calculated'}
              </Badge>
            ) : (
              <Badge variant="outline" className="border-warning/30 bg-warning-soft font-medium text-warning">
                <AlertTriangle className="mr-1 h-3 w-3" />
                Attention Required
              </Badge>
            )}
          </div>
          <div className="flex flex-wrap items-center gap-4 text-ink-muted">
            <div className="flex items-center gap-1.5">
              <span className="text-ink-subtle">Cost Not Calculated:</span>
              <span className={unresolvedCalls > 0 ? 'font-semibold text-danger' : 'font-medium text-ink'}>{unresolvedCalls.toLocaleString()} calls</span>
            </div>
            <div className="flex items-center gap-1.5">
              <span className="text-ink-subtle">Incomplete Metering:</span>
              <span className={incompleteCalls > 0 ? 'font-semibold text-warning' : 'font-medium text-ink'}>{incompleteCalls.toLocaleString()} calls</span>
            </div>
            {pkrUnconvertedCalls > 0 && (
              <div className="flex items-center gap-1.5">
                <span className="text-ink-subtle">PKR Conversion Pending:</span>
                <span className="font-semibold text-warning">{pkrUnconvertedCalls.toLocaleString()} calls</span>
              </div>
            )}
            {unclassifiedMinor > 0 && (
              <div className="flex items-center gap-1.5">
                <span className="text-ink-subtle">Unclassified Historical Cost:</span>
                <span className="font-semibold text-warning">{displayMoney(unclassifiedCostPkr)}</span>
              </div>
            )}
          </div>
        </div>
      </div>

      {/* Usage in one line. Rates are only shown when there were calls. */}
      {overview && (
        <p className="text-xs text-ink-muted" data-testid="usage-line">
          {totalCalls === 0 ? (
            <span className="text-ink-muted">No AI calls in this period.</span>
          ) : (
            <>
              <span className="font-medium text-ink">{totalCalls.toLocaleString()} calls</span>
              <span> · {successfulCalls.toLocaleString()} successful · {failedCalls.toLocaleString()} failed · {fallbacks.toLocaleString()} fallbacks</span>
              <span> · {overview.tokens.input.toLocaleString()} input / {overview.tokens.output.toLocaleString()} output tokens ({overview.tokens.cached.toLocaleString()} cached)</span>
              <span> · success {Math.round((successfulCalls / totalCalls) * 1000) / 10}%</span>
              {overview.latency_ms?.p50 != null && <span> · latency p50 / p95 {overview.latency_ms.p50} / {overview.latency_ms.p95 ?? '—'} ms</span>}
            </>
          )}
        </p>
      )}

      {/* What this covers / excludes: one note */}
      <div className="flex items-start gap-2.5 rounded-xl border border-sky-200/80 bg-sky-50/50 p-3 text-xs text-sky-900">
        <Info className="mt-0.5 h-4 w-4 shrink-0 text-sky-600" />
        <p className="leading-relaxed text-sky-800" data-testid="cost-coverage-notice">
          <span className="font-semibold">Cost Coverage.</span> Covers metered AI provider calls recorded by OrderPilot: Gemini, and AWS Bedrock (Nova and Claude models) when Bedrock pricing is enabled. Calls without a configured rate appear under Cost Not Calculated rather than as zero cost. Not reconciled against a provider invoice.
          {' '}Not tracked in this ledger: WhatsApp transport, hosting and infrastructure, and other operating expenses.
        </p>
      </div>

      {/* Restaurants */}
      <div className="overflow-hidden rounded-2xl border border-line bg-paper shadow-subtle">
        <div className="flex flex-col gap-3 border-b border-line bg-counter p-4 sm:flex-row sm:items-center sm:justify-between">
          <div>
            <h3 className="text-sm font-bold text-ink">Cost Contributors by Restaurant</h3>
            <p className="text-xs text-ink-muted">Provider cost attributed to each restaurant for the selected period.</p>
          </div>
          <div className="flex flex-wrap items-center gap-2">
            <div className="relative min-w-52 flex-1 sm:flex-none">
              <Search className="absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-ink-subtle" />
              <Input type="text" placeholder="Search restaurant..." aria-label="Search restaurants" value={search} onChange={(e) => setSearch(e.target.value)} className="min-h-11 sm:min-h-0 sm:h-8 bg-paper pl-8 text-xs" />
            </div>
            <div className="flex items-center gap-1.5 text-xs text-ink-muted">
              <span className="text-ink-subtle">Sort:</span>
              <select
                aria-label="Sort by cost metric"
                value={sort}
                onChange={(e) => { setSort(e.target.value as SortOption); setPage(1); }}
                className="min-h-11 sm:min-h-0 sm:h-8 rounded-lg border border-line bg-paper px-2.5 text-xs text-ink focus:outline-none"
              >
                <option value="calls">Call Volume</option>
                <option value="managed_cost">Managed AI Cost</option>
                <option value="byok_cost">Customer-key Usage</option>
                <option value="total_cost">Total Metered Usage</option>
                <option value="unresolved_cost">Cost Not Calculated</option>
                <option value="name">Restaurant Name</option>
              </select>
              <Button type="button" variant="outline" size="sm" onClick={() => { setDirection((d) => (d === 'asc' ? 'desc' : 'asc')); setPage(1); }} className="min-h-11 sm:min-h-0 sm:h-8 px-2 text-xs" title={`Sort direction: ${direction.toUpperCase()}`}>
                <ArrowUpDown className="mr-1 h-3.5 w-3.5" />
                {direction.toUpperCase()}
              </Button>
            </div>
            <label className="flex items-center gap-1.5 text-xs text-ink-muted">
              <input type="checkbox" checked={showIdle} onChange={(e) => setShowIdle(e.target.checked)} data-testid="show-idle" />
              Show restaurants with no activity
            </label>
          </div>
        </div>

        {/* Desktop table */}
        <div className="hidden overflow-x-auto md:block">
          <table className="w-full text-left text-xs">
            <thead className="border-b border-line bg-counter text-xs font-semibold text-ink-muted">
              <tr>
                <th className="px-4 py-3">Restaurant</th>
                <th className="px-3 py-3 text-right">OrderPilot expense (managed)</th>
                <th className="px-3 py-3 text-right">Customer-key usage</th>
                <th className="px-3 py-3 text-right">Calls</th>
                <th className="px-3 py-3 text-center">Cost Not Calculated</th>
                <th className="px-3 py-3 text-right">Last Activity</th>
                <th className="px-4 py-3 text-right">Action</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-line text-ink">
              {businessesQuery.isLoading ? (
                Array.from({ length: 5 }).map((_, idx) => (
                  <tr key={idx}><td colSpan={COLS} className="px-4 py-3"><Skeleton className="h-6 w-full" /></td></tr>
                ))
              ) : businessesQuery.isError ? (
                <tr>
                  <td colSpan={COLS} className="py-8 text-center text-danger">
                    <AlertCircle className="mx-auto mb-1.5 h-5 w-5" />
                    Failed to load restaurant cost contributors.
                    <div className="mt-2"><Button variant="outline" size="sm" onClick={() => businessesQuery.refetch()}>Retry</Button></div>
                  </td>
                </tr>
              ) : visibleRows.length === 0 ? (
                <tr>
                  <td colSpan={COLS} className="py-8 text-center text-ink-muted" data-testid="costs-empty">
                    {rows.length === 0
                      ? 'No restaurant cost records found matching the criteria.'
                      : sort === 'calls' && direction === 'desc' && page === 1 && !debouncedSearch.trim()
                        ? 'No restaurant had AI activity in this period.'
                        : 'No restaurant on this page had AI activity in this period.'}
                  </td>
                </tr>
              ) : (
                visibleRows.map((biz) => {
                  const unresolved = biz.unresolved_cost_calls ?? 0;
                  return (
                    <tr key={biz.id} onClick={() => openDetail(biz)} className="cursor-pointer transition-colors hover:bg-counter">
                      <td className="px-4 py-3">
                        <div className="font-semibold text-ink">{biz.name}</div>
                        <div className="mt-0.5 flex items-center gap-1.5">
                          <span className="text-xs capitalize text-ink-subtle">{biz.type}</span>
                          <span className="text-ink-subtle">·</span>
                          <Badge variant="outline" className={biz.provider_mode === 'business_api' ? 'border-purple-200 bg-purple-50 px-1 py-0 text-xs text-purple-700' : 'border-accent/30 bg-accent-soft px-1 py-0 text-xs text-accent-strong'}>
                            {biz.provider_mode === 'business_api' ? 'BYOK' : 'Managed'}
                          </Badge>
                        </div>
                      </td>
                      <td className="px-3 py-3 text-right font-medium text-accent-strong">{cellMoney(biz.provider_costs?.managed)}</td>
                      <td className="px-3 py-3 text-right font-medium text-purple-700">{cellMoney(biz.provider_costs?.byok)}</td>
                      <td className="px-3 py-3 text-right text-ink-muted">{biz.calls.toLocaleString()}</td>
                      <td className="px-3 py-3 text-center">
                        {unresolved > 0 ? (
                          <Badge variant="outline" className="border-danger/30 bg-danger-soft text-xs font-semibold text-danger">{unresolved} calls</Badge>
                        ) : (
                          <span className="text-ink-subtle">—</span>
                        )}
                      </td>
                      <td className="px-3 py-3 text-right text-xs text-ink-subtle">{biz.last_activity ? new Date(biz.last_activity).toLocaleDateString() : '—'}</td>
                      <td className="px-4 py-3 text-right">
                        <Button variant="ghost" size="sm" onClick={(e) => { e.stopPropagation(); openDetail(biz); }} className="min-h-11 sm:min-h-0 sm:h-7 text-xs text-ink-muted hover:text-ink">
                          <Eye className="mr-1 h-3.5 w-3.5 text-ink-subtle" />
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

        {/* Phone / narrow tablet: the same rows as cards */}
        <ul className="divide-y divide-line md:hidden" data-testid="costs-cards">
          {businessesQuery.isLoading ? (
            <li className="p-4"><Skeleton className="h-16 w-full" /></li>
          ) : visibleRows.map((biz) => {
            const unresolved = biz.unresolved_cost_calls ?? 0;
            return (
              <li key={biz.id}>
                <button type="button" onClick={() => openDetail(biz)} className="w-full space-y-1 p-4 text-left text-xs hover:bg-counter">
                  <div className="flex items-center justify-between gap-2">
                    <span className="text-sm font-semibold text-ink">{biz.name}</span>
                    <Badge variant="outline" className={biz.provider_mode === 'business_api' ? 'border-purple-200 bg-purple-50 px-1 py-0 text-xs text-purple-700' : 'border-accent/30 bg-accent-soft px-1 py-0 text-xs text-accent-strong'}>
                      {biz.provider_mode === 'business_api' ? 'BYOK' : 'Managed'}
                    </Badge>
                  </div>
                  <div className="flex justify-between"><span className="text-ink-muted">OrderPilot expense</span><span className="font-medium text-accent-strong">{cellMoney(biz.provider_costs?.managed)}</span></div>
                  <div className="flex justify-between"><span className="text-ink-muted">Customer-key usage</span><span className="font-medium text-purple-700">{cellMoney(biz.provider_costs?.byok)}</span></div>
                  <div className="flex justify-between"><span className="text-ink-muted">Calls</span><span>{biz.calls.toLocaleString()}{unresolved > 0 ? ` · ${unresolved} not calculated` : ''}</span></div>
                </button>
              </li>
            );
          })}
        </ul>

        {hiddenCount > 0 && (
          <div className="flex flex-wrap items-center justify-between gap-2 border-t border-line bg-counter px-4 py-2.5 text-xs text-ink-muted" data-testid="idle-hidden-note">
            <span>{hiddenCount} restaurant{hiddenCount === 1 ? '' : 's'} with no AI activity in this period {hiddenCount === 1 ? 'is' : 'are'} hidden on this page.</span>
            <Button type="button" variant="ghost" size="sm" className="min-h-11 sm:min-h-0 sm:h-7 text-xs" onClick={() => setShowIdle(true)}>Show restaurants with no activity</Button>
          </div>
        )}

        {meta && meta.last_page > 1 && (
          <div className="flex items-center justify-between border-t border-line bg-counter p-3 text-xs text-ink-muted">
            <span>Page {meta.current_page} of {meta.last_page} ({meta.total} restaurants)</span>
            <div className="flex items-center gap-1.5">
              <Button variant="outline" size="sm" disabled={page <= 1} onClick={() => setPage((p) => Math.max(1, p - 1))} className="min-h-11 sm:min-h-0 sm:h-7 text-xs">Previous</Button>
              <Button variant="outline" size="sm" disabled={page >= meta.last_page} onClick={() => setPage((p) => p + 1)} className="min-h-11 sm:min-h-0 sm:h-7 text-xs">Next</Button>
            </div>
          </div>
        )}
      </div>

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
