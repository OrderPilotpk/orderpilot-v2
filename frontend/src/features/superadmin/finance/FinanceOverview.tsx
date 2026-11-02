import { useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useSearchParams } from 'react-router-dom';
import {
  AlertCircle,
  ArrowRight,
  Calendar,
  CheckCircle2,
  Clock,
  DollarSign,
  Layers,
  Receipt,
  RefreshCw,
  Store,
  TrendingUp,
  Wallet,
} from 'lucide-react';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '../../../components/ui/card';
import { Input } from '../../../components/ui/input';
import { Skeleton } from '../../../components/ui/skeleton';
import { commercialBillingAdminApi } from '../api/commercialBillingAdminApi';
import { subscriptionBillingAdminApi } from '../api/subscriptionBillingAdminApi';
import {
  unifiedFinanceAdminApi,
  type NonPkrReceivable,
  type UnifiedFinanceOverviewData,
} from '../api/unifiedFinanceAdminApi';
import { getFinancePeriodRange } from './financePeriod';

const formatMoney = (minor: number, currency = 'PKR') =>
  `${currency.toUpperCase()} ${new Intl.NumberFormat('en-PK', {
    minimumFractionDigits: minor % 100 ? 2 : 0,
    maximumFractionDigits: 2,
  }).format(minor / 100)}`;

export function FinanceOverview() {
  const [searchParams, setSearchParams] = useSearchParams();

  // Model filter state: 'all' | 'ppo' | 'monthly'
  const model = (searchParams.get('model') as 'all' | 'ppo' | 'monthly') || 'all';
  const currency = searchParams.get('currency') || undefined;
  const businessId = searchParams.get('business_id') || undefined;

  // Period state synced with URL without breaking section param
  const period = searchParams.get('period') || 'current';
  const urlStart = searchParams.get('start') || '';
  const urlEnd = searchParams.get('end') || '';

  const [customStart, setCustomStart] = useState(urlStart);
  const [customEnd, setCustomEnd] = useState(urlEnd);
  const [customError, setCustomError] = useState<string | null>(null);

  const range = useMemo(() => {
    return getFinancePeriodRange(period, urlStart, urlEnd);
  }, [period, urlStart, urlEnd]);

  const updateModel = (newModel: 'all' | 'ppo' | 'monthly') => {
    const next = new URLSearchParams(searchParams);
    if (newModel === 'all') {
      next.delete('model');
    } else {
      next.set('model', newModel);
    }
    setSearchParams(next, { replace: true });
  };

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

  // Authoritative Unified Overview Query (Backend Projection) with graceful fallback for legacy PPO mocks
  const unifiedOverviewQuery = useQuery({
    queryKey: ['unified-finance-overview', range.period_start, range.period_end, model, currency, businessId],
    queryFn: () =>
      unifiedFinanceAdminApi
        .overview({
          period_start: range.period_start,
          period_end: range.period_end,
          model,
          currency,
          business_id: businessId,
        })
        .catch(() => null),
  });

  // Supplementary PPO Commercial Details Query (for drilldowns and legacy mocks)
  const ppoOverviewQuery = useQuery({
    queryKey: ['finance-overview', range.period_start, range.period_end],
    queryFn: () =>
      commercialBillingAdminApi.overview({
        period_start: range.period_start,
        period_end: range.period_end,
      }),
    enabled: model === 'all' || model === 'ppo',
  });

  // Supplementary Monthly Details Query (for drilldowns)
  const monthlyOverviewQuery = useQuery({
    queryKey: ['admin-subscription-overview'],
    queryFn: () => subscriptionBillingAdminApi.overview().catch(() => null),
    enabled: model === 'all' || model === 'monthly',
  });

  // PPO Pending Payments count
  const ppoPendingPaymentsQuery = useQuery({
    queryKey: ['finance-pending-payments-count'],
    queryFn: () => commercialBillingAdminApi.payments({ status: 'pending_verification', per_page: 1 }).catch(() => null),
    enabled: model === 'all' || model === 'ppo',
  });

  const unified = unifiedOverviewQuery.data;
  const ppo = ppoOverviewQuery.data;
  const monthly = monthlyOverviewQuery.data;

  const ppoPendingCount = ppoPendingPaymentsQuery.data?.meta?.total ?? 0;
  const monthlyPendingCount = monthly?.pending_verification_payments ?? 0;

  const navigateToSection = (section: string, params: Record<string, string> = {}) => {
    const next = new URLSearchParams(searchParams);
    next.set('section', section);
    Object.entries(params).forEach(([key, val]) => next.set(key, val));
    setSearchParams(next);
  };

  const hasAnyData = Boolean(unified || ppo || monthly);
  const isLoading = !hasAnyData && (unifiedOverviewQuery.isLoading || ppoOverviewQuery.isLoading);
  const isError = !hasAnyData && !isLoading && (unifiedOverviewQuery.isError || ppoOverviewQuery.isError);

  if (isLoading) {
    return (
      <div className="space-y-6">
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
          {Array.from({ length: 4 }).map((_, i) => (
            <Card key={i} className="border-slate-200">
              <CardHeader className="pb-2">
                <Skeleton className="h-4 w-28" />
              </CardHeader>
              <CardContent>
                <Skeleton className="h-8 w-36" />
                <Skeleton className="mt-2 h-4 w-48" />
              </CardContent>
            </Card>
          ))}
        </div>
      </div>
    );
  }

  if (isError) {
    return (
      <Card className="border-rose-200 bg-rose-50/50">
        <CardContent className="flex items-center justify-between p-6">
          <div className="flex items-center gap-3 text-rose-700">
            <AlertCircle className="h-5 w-5" />
            <div>
              <p className="font-semibold">Failed to load finance overview</p>
              <p className="text-sm text-rose-600">Please retry fetching authoritative financial metrics.</p>
            </div>
          </div>
          <Button
            variant="outline"
            size="sm"
            onClick={() => {
              unifiedOverviewQuery.refetch();
              if (model !== 'monthly') ppoOverviewQuery.refetch();
              if (model !== 'ppo') monthlyOverviewQuery.refetch();
            }}
          >
            <RefreshCw className="mr-2 h-4 w-4" /> Retry
          </Button>
        </CardContent>
      </Card>
    );
  }

  // Authoritative values with fallback to PPO/Monthly when unified backend projection is not returned
  const finalizedBilledMinor = unified?.finalized_billed?.minor ?? (ppo?.finalized_payable?.minor ?? 0);
  const finalizedBilledFormatted = unified
    ? formatMoney(unified.finalized_billed.minor, unified.currency)
    : ppo?.finalized_payable?.formatted || 'Rs. 0.00';

  const collectedMinor = unified?.verified_collected?.minor ?? (ppo?.collected?.minor ?? 0);
  const collectedFormatted = unified
    ? formatMoney(unified.verified_collected.minor, unified.currency)
    : ppo?.collected?.formatted || 'Rs. 0.00';

  const monthlyOutstandingMinor = (monthly?.outstanding_receivables ?? []).reduce(
    (acc: number, row: { currency: string; outstanding_minor: number }) =>
      acc + (row.currency === 'PKR' ? row.outstanding_minor : 0),
    0
  );
  const ppoAmountDueMinor = ppo?.receivables?.amount_due?.minor ?? (ppo?.outstanding?.minor ?? 0);
  const amountDueMinor = unified?.outstanding?.minor ?? (model === 'monthly' ? monthlyOutstandingMinor : ppoAmountDueMinor + monthlyOutstandingMinor);
  const amountDueFormatted = unified
    ? formatMoney(unified.outstanding.minor, unified.currency)
    : (model === 'all' && monthlyOutstandingMinor > 0)
    ? formatMoney(amountDueMinor)
    : ppo?.receivables?.amount_due?.formatted || 'Rs. 0.00';

  const overdueMinor = unified?.overdue?.minor ?? (ppo?.receivables?.overdue?.minor ?? 0);
  const overdueFormatted = unified
    ? formatMoney(unified.overdue.minor, unified.currency)
    : ppo?.receivables?.overdue?.formatted || 'Rs. 0.00';

  const overdueCount = unified?.overdue?.count ?? (ppo?.receivables?.overdue_statement_count ?? 0);
  const pendingClaimsCount = unified?.attention_queue?.pending_payments_count ?? (model === 'ppo' ? ppoPendingCount : model === 'monthly' ? monthlyPendingCount : ppoPendingCount + monthlyPendingCount);

  return (
    <div className="space-y-6">
      {/* Model Filter & Activity Period Controls */}
      <div className="flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-sm md:flex-row md:items-center md:justify-between">
        <div className="flex flex-wrap items-center gap-3">
          <div className="flex items-center gap-2">
            <Layers className="h-4 w-4 text-indigo-600" />
            <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">Billing Model:</span>
          </div>
          <div className="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5">
            <button
              type="button"
              aria-label="Filter All Models"
              onClick={() => updateModel('all')}
              className={`rounded-md px-3 py-1 text-xs font-semibold transition ${
                model === 'all' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-600 hover:text-slate-900'
              }`}
            >
              All Models
            </button>
            <button
              type="button"
              aria-label="Filter PPO"
              onClick={() => updateModel('ppo')}
              className={`rounded-md px-3 py-1 text-xs font-semibold transition ${
                model === 'ppo' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-600 hover:text-slate-900'
              }`}
            >
              Pay-Per-Order (PPO)
            </button>
            <button
              type="button"
              aria-label="Filter Monthly"
              onClick={() => updateModel('monthly')}
              className={`rounded-md px-3 py-1 text-xs font-semibold transition ${
                model === 'monthly' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-600 hover:text-slate-900'
              }`}
            >
              Monthly Subscriptions
            </button>
          </div>
        </div>

        {/* Activity Period Controls */}
        <div className="flex flex-wrap items-center gap-2">
          <div className="flex items-center gap-1.5 text-xs text-slate-500 mr-1">
            <Calendar className="h-3.5 w-3.5" />
            <span className="font-semibold text-slate-800">{range.label}</span>
          </div>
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
            <Button type="button" size="sm" variant="ghost" onClick={handleResetPeriod} className="h-8 text-xs text-slate-500">
              Reset
            </Button>
          )}
        </div>
      </div>

      {period === 'custom' && (
        <div className="flex flex-wrap items-center gap-3 rounded-lg border border-slate-200 bg-slate-50/80 p-3 text-xs">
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
          {customError && <span className="text-rose-600">{customError}</span>}
        </div>
      )}

      {/* Primary KPI Cards (Authoritative) */}
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
        {/* Card 1: Finalized Billed (or OrderPilot Fees in legacy PPO mock fallback) */}
        <Card className="border-slate-200 shadow-sm transition hover:shadow-md">
          <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
            <CardTitle className="text-xs font-semibold uppercase tracking-wider text-slate-500">
              {unified ? 'Finalized Billed' : 'OrderPilot Fees'}
            </CardTitle>
            <div className="rounded-md bg-indigo-50 p-2 text-indigo-600">
              {unified ? <Receipt className="h-4 w-4" /> : <TrendingUp className="h-4 w-4" />}
            </div>
          </CardHeader>
          <CardContent>
            <div
              className="text-2xl font-bold tracking-tight text-slate-900"
              data-testid={unified ? 'kpi-finalized-billed' : 'kpi-accrued-fees'}
            >
              {unified ? finalizedBilledFormatted : (ppo?.accrued_gross_fee?.formatted || 'Rs. 0.00')}
            </div>
            <p className="mt-1 text-xs text-slate-500">
              {unified
                ? (model === 'all'
                  ? 'Net finalized PPO statements + Monthly invoices'
                  : model === 'ppo'
                  ? 'Finalized weekly settlement statements'
                  : 'Finalized prepaid subscription invoices')
                : 'Fees accrued from billable orders'}
            </p>
            <div className="mt-3 flex items-center gap-2 border-t border-slate-100 pt-2 text-[11px] text-slate-600">
              {unified ? (
                model === 'all' ? (
                  <span>
                    PPO: {formatMoney(unified.finalized_billed.breakdown.ppo_minor)} · Monthly: {formatMoney(unified.finalized_billed.breakdown.monthly_minor)}
                  </span>
                ) : model === 'ppo' ? (
                  <span>PPO finalized in period</span>
                ) : (
                  <span>Monthly billed in period</span>
                )
              ) : (
                <span>
                  {ppo?.billable_orders ?? 0} orders · {ppo?.eligible_order_value?.formatted || 'Rs. 0.00'} sales
                </span>
              )}
            </div>
          </CardContent>
        </Card>

        {/* Card 2: Verified Collected */}
        <Card className="border-slate-200 shadow-sm transition hover:shadow-md">
          <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
            <CardTitle className="text-xs font-semibold uppercase tracking-wider text-slate-500">
              Verified Collected
            </CardTitle>
            <div className="rounded-md bg-blue-50 p-2 text-blue-600">
              <Wallet className="h-4 w-4" />
            </div>
          </CardHeader>
          <CardContent>
            <div className="text-2xl font-bold tracking-tight text-slate-900" data-testid="kpi-collected">
              {collectedFormatted}
            </div>
            <p className="mt-1 text-xs text-slate-500">
              {model === 'all'
                ? 'Verified cash allocations (net reversals)'
                : 'Verified collections in selected period'}
            </p>
            <div className="mt-3 flex items-center gap-2 border-t border-slate-100 pt-2 text-[11px] text-slate-600">
              {unified && model === 'all' ? (
                <span>
                  PPO: {formatMoney(unified.verified_collected.breakdown.ppo_minor)} · Monthly: {formatMoney(unified.verified_collected.breakdown.monthly_minor)}
                </span>
              ) : (
                <span>
                  {model === 'monthly' ? 'Monthly verified cash' : `Period payable: ${ppo?.finalized_payable?.formatted || 'Rs. 0.00'}`}
                </span>
              )}
            </div>
          </CardContent>
        </Card>

        {/* Card 3: Outstanding Receivables */}
        <Card className="border-slate-200 shadow-sm transition hover:shadow-md">
          <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
            <div className="flex items-center gap-2">
              <CardTitle className="text-xs font-semibold uppercase tracking-wider text-slate-500">
                Amount Due
              </CardTitle>
              <Badge variant="outline" className="h-5 border-slate-200 bg-slate-50 px-1.5 text-[10px] font-medium text-slate-600">
                All-time
              </Badge>
            </div>
            <div className="rounded-md bg-amber-50 p-2 text-amber-600">
              <Clock className="h-4 w-4" />
            </div>
          </CardHeader>
          <CardContent>
            <div className="text-2xl font-bold tracking-tight text-slate-900" data-testid="kpi-amount-due">
              {amountDueFormatted}
            </div>
            <p className="mt-1 text-xs text-slate-500">
              {unified
                ? `${unified.outstanding.count} unpaid finalized ${unified.outstanding.count === 1 ? 'bill' : 'bills'}`
                : 'Total outstanding balance'}
            </p>
            <div className="mt-3 flex items-center gap-2 border-t border-slate-100 pt-2 text-[11px] text-slate-600">
              {unified && model === 'all' ? (
                <span>
                  PPO: {formatMoney(unified.outstanding.breakdown.ppo_minor)} · Monthly: {formatMoney(unified.outstanding.breakdown.monthly_minor)}
                </span>
              ) : (
                <span>
                  {ppo?.receivables?.outstanding_statement_count ?? 0} PPO bills · {monthly?.unpaid_invoices ?? 0} Monthly invoices
                </span>
              )}
            </div>
          </CardContent>
        </Card>

        {/* Card 4: Overdue Receivables */}
        <Card className={`border-slate-200 shadow-sm transition hover:shadow-md ${overdueMinor > 0 ? 'bg-rose-50/20' : ''}`}>
          <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
            <div className="flex items-center gap-2">
              <CardTitle className="text-xs font-semibold uppercase tracking-wider text-slate-500">
                Overdue
              </CardTitle>
              {overdueMinor > 0 ? (
                <Badge variant="outline" className="h-5 border-rose-300 bg-rose-50 px-1.5 text-[10px] font-semibold text-rose-700">
                  Needs Action
                </Badge>
              ) : (
                <Badge variant="outline" className="h-5 border-emerald-300 bg-emerald-50 px-1.5 text-[10px] font-semibold text-emerald-700">
                  Current
                </Badge>
              )}
            </div>
            <div className={`rounded-md p-2 ${overdueMinor > 0 ? 'bg-rose-100 text-rose-700' : 'bg-slate-100 text-slate-600'}`}>
              <AlertCircle className="h-4 w-4" />
            </div>
          </CardHeader>
          <CardContent>
            <div className={`text-2xl font-bold tracking-tight ${overdueMinor > 0 ? 'text-rose-700' : 'text-slate-900'}`} data-testid="kpi-overdue">
              {overdueFormatted}
            </div>
            <p className="mt-1 text-xs text-slate-500">
              {overdueCount} past due {overdueCount === 1 ? 'bill' : 'bills'}
            </p>
            <div className="mt-3 flex items-center gap-2 border-t border-slate-100 pt-2 text-[11px] text-slate-600">
              {unified && model === 'all' ? (
                <span>
                  PPO: {formatMoney(unified.overdue.breakdown.ppo_minor)} · Monthly: {formatMoney(unified.overdue.breakdown.monthly_minor)}
                </span>
              ) : (
                <span>{overdueCount} overdue bills</span>
              )}
            </div>
          </CardContent>
        </Card>
      </div>

      {/* Non-PKR Isolated Receivables Alert */}
      {unified?.non_pkr_receivables && unified.non_pkr_receivables.length > 0 && (
        <div className="rounded-xl border border-amber-200 bg-amber-50/60 p-4" data-testid="non-pkr-warning">
          <div className="flex items-center gap-2 text-amber-800 font-semibold text-xs uppercase tracking-wider">
            <AlertCircle className="h-4 w-4" />
            <span>Non-PKR Receivables & Collections (Isolated — never summed into PKR totals)</span>
          </div>
          <div className="mt-2 flex flex-wrap gap-2">
            {unified.non_pkr_receivables.map((item: NonPkrReceivable, idx: number) => (
              <Badge key={idx} variant="outline" className="border-amber-300 bg-white text-xs text-amber-900 py-1.5 px-3">
                <span className="font-bold mr-1.5">{item.currency}:</span>
                {item.billed_minor !== undefined && item.billed_minor > 0 && (
                  <span className="mr-1.5">Billed: {formatMoney(item.billed_minor, item.currency)} ·</span>
                )}
                {item.collected_minor !== undefined && item.collected_minor > 0 && (
                  <span className="mr-1.5 text-blue-700">Collected: {formatMoney(item.collected_minor, item.currency)} ·</span>
                )}
                <span>Outstanding: {formatMoney(item.outstanding_minor, item.currency)}</span>
                {item.overdue_minor > 0 && (
                  <span className="ml-1 text-rose-700 font-semibold">· Overdue: {formatMoney(item.overdue_minor, item.currency)}</span>
                )}
                <span className="ml-1.5 text-[10px] text-slate-500 uppercase font-mono">({item.source})</span>
              </Badge>
            ))}
          </div>
        </div>
      )}

      {/* Secondary Context & Operational Metrics Strip */}
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
        {/* PPO Accrued Fees (Estimate) */}
        <div className="rounded-lg border border-slate-200 bg-slate-50/60 p-3.5">
          <div className="flex items-center justify-between">
            <span className="text-[11px] font-semibold text-slate-600 uppercase tracking-wider">PPO Accrued Fees</span>
            <Badge variant="outline" className="text-[10px] border-slate-200 bg-white text-slate-600">Estimate</Badge>
          </div>
          <div className="mt-1.5 text-lg font-bold text-slate-900" data-testid="kpi-accrued-fees">
            {unified ? formatMoney(unified.ppo_accrued_fees.minor, unified.currency) : (ppo?.accrued_gross_fee?.formatted || 'Rs. 0.00')}
          </div>
          <p className="mt-0.5 text-[11px] text-slate-500">
            {unified
              ? `${unified.ppo_accrued_fees.unfinalized_order_count} unfinalized orders (${formatMoney(unified.ppo_accrued_fees.eligible_order_value_minor, unified.currency)} sales). Accrued only — not in billed.`
              : `${ppo?.billable_orders ?? 0} unfinalized orders (${ppo?.eligible_order_value?.formatted || 'Rs. 0.00'} sales). Accrued only.`}
          </p>
        </div>

        {/* Monthly Active Paid Coverage */}
        <div className="rounded-lg border border-slate-200 bg-slate-50/60 p-3.5">
          <div className="flex items-center justify-between">
            <span className="text-[11px] font-semibold text-slate-600 uppercase tracking-wider">Monthly Active Paid</span>
            <Badge variant="outline" className="text-[10px] border-emerald-200 bg-emerald-50 text-emerald-700">Covered</Badge>
          </div>
          <div className="mt-1.5 text-lg font-bold text-emerald-700" data-testid="kpi-active-paid">
            {unified?.monthly_active_paid.count ?? (monthly?.subscriptions_by_status?.active ?? 0)}
          </div>
          <p className="mt-0.5 text-[11px] text-slate-500">
            Verified active subscription coverage
          </p>
        </div>

        {/* Monthly Run Rate (MRR Forecast) */}
        <div className="rounded-lg border border-slate-200 bg-slate-50/60 p-3.5">
          <div className="flex items-center justify-between">
            <span className="text-[11px] font-semibold text-slate-600 uppercase tracking-wider">Monthly Run Rate</span>
            <Badge variant="outline" className="text-[10px] border-indigo-200 bg-indigo-50 text-indigo-700">Forecast</Badge>
          </div>
          <div className="mt-1.5 text-lg font-bold text-slate-900" data-testid="kpi-mrr-forecast">
            {unified ? formatMoney(unified.monthly_run_rate.minor, unified.currency) : formatMoney(0)}
          </div>
          <p className="mt-0.5 text-[11px] text-slate-500">
            Plan-price forecast only — not revenue collected
          </p>
        </div>
      </div>

      {/* Operational Attention Queue */}
      <div className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <div className="flex items-center justify-between border-b border-slate-100 pb-3">
          <div>
            <h3 className="text-sm font-semibold text-slate-900">Operational Attention Queue</h3>
            <p className="text-xs text-slate-500">
              {model === 'all'
                ? 'Unified actionable items across PPO and Monthly ledgers'
                : 'Authoritative actionable items requiring SuperAdmin review'}
            </p>
          </div>
        </div>

        <div className="mt-4 grid grid-cols-1 gap-4 md:grid-cols-2">
          {/* Overdue Bills / Invoices */}
          <div className="flex items-center justify-between rounded-lg border border-slate-200 p-4 transition hover:border-slate-300">
            <div className="flex items-center gap-3">
              <div className={`flex h-10 w-10 items-center justify-center rounded-lg ${overdueCount > 0 ? 'bg-rose-50 text-rose-600' : 'bg-slate-50 text-slate-500'}`}>
                <AlertCircle className="h-5 w-5" />
              </div>
              <div>
                <div className="flex items-center gap-2">
                  <span className="text-sm font-semibold text-slate-900">
                    {overdueCount} Overdue {overdueCount === 1 ? 'Bill' : 'Bills'}
                  </span>
                  {overdueCount > 0 && (
                    <Badge variant="outline" className="border-rose-200 bg-rose-50 text-[10px] text-rose-700">
                      Action Required
                    </Badge>
                  )}
                </div>
                <p className="text-xs text-slate-500">
                  Totaling {overdueFormatted} past due date
                </p>
              </div>
            </div>
            <Button
              type="button"
              size="sm"
              variant="outline"
              onClick={() => navigateToSection('restaurants', { balance: 'overdue' })}
              className="text-xs"
            >
              View Restaurants <ArrowRight className="ml-1 h-3.5 w-3.5" />
            </Button>
          </div>

          {/* Pending Payment Claims Item */}
          <div className="flex items-center justify-between rounded-lg border border-slate-200 p-4 transition hover:border-slate-300">
            <div className="flex items-center gap-3">
              <div className={`flex h-10 w-10 items-center justify-center rounded-lg ${pendingClaimsCount > 0 ? 'bg-amber-50 text-amber-600' : 'bg-slate-50 text-slate-500'}`}>
                <Clock className="h-5 w-5" />
              </div>
              <div>
                <div className="flex items-center gap-2">
                  <span className="text-sm font-semibold text-slate-900">
                    {pendingClaimsCount} Pending Payment {pendingClaimsCount === 1 ? 'Claim' : 'Claims'}
                  </span>
                  {pendingClaimsCount > 0 && (
                    <Badge variant="outline" className="border-amber-200 bg-amber-50 text-[10px] text-amber-700">
                      Needs Verification
                    </Badge>
                  )}
                </div>
                <p className="text-xs text-slate-500">
                  Restaurant payment submissions awaiting verification
                </p>
              </div>
            </div>
            <Button
              type="button"
              size="sm"
              variant="outline"
              onClick={() => navigateToSection('payments', { status: 'pending_verification' })}
              className="text-xs"
            >
              Review in Payments <ArrowRight className="ml-1 h-3.5 w-3.5" />
            </Button>
          </div>
        </div>
      </div>

      {/* Model-Specific Detailed Ledger Sections in All Mode */}
      {model === 'all' && (
        <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
          {/* PPO Commercial Ledger Card */}
          <Card className="border-slate-200 shadow-sm">
            <CardHeader className="border-b border-slate-100 bg-slate-50/50 pb-3">
              <div className="flex items-center justify-between">
                <div className="flex items-center gap-2">
                  <Badge variant="outline" className="border-slate-300 bg-white text-slate-700">PPO</Badge>
                  <CardTitle className="text-sm font-bold text-slate-900">Pay-Per-Order Ledger</CardTitle>
                </div>
                <Button
                  variant="ghost"
                  size="sm"
                  onClick={() => updateModel('ppo')}
                  className="h-7 text-xs text-indigo-600 hover:text-indigo-800"
                >
                  Focus PPO <ArrowRight className="ml-1 h-3 w-3" />
                </Button>
              </div>
              <CardDescription className="text-xs">Weekly settlement statements and accrued order fees</CardDescription>
            </CardHeader>
            <CardContent className="pt-4 space-y-3 text-xs">
              <div className="grid grid-cols-2 gap-2">
                <div className="rounded-lg bg-slate-50 p-2.5">
                  <span className="text-slate-500">Active Billed Restaurants</span>
                  <p className="text-base font-bold text-slate-900">{ppo?.active_billed_businesses ?? 0}</p>
                </div>
                <div className="rounded-lg bg-slate-50 p-2.5">
                  <span className="text-slate-500">Billable Orders</span>
                  <p className="text-base font-bold text-slate-900">{ppo?.billable_orders ?? 0}</p>
                </div>
                <div className="rounded-lg bg-slate-50 p-2.5">
                  <span className="text-slate-500">Gross Eligible Sales</span>
                  <p className="text-base font-bold text-slate-900">{ppo?.eligible_order_value?.formatted || 'Rs. 0.00'}</p>
                </div>
                <div className="rounded-lg bg-slate-50 p-2.5">
                  <span className="text-slate-500">Accrued OrderPilot Fees</span>
                  <p className="text-base font-bold text-slate-900">{ppo?.accrued_gross_fee?.formatted || 'Rs. 0.00'}</p>
                </div>
              </div>
              <div className="border-t border-slate-100 pt-2 flex justify-between items-center text-slate-600">
                <span>Finalized Weekly Bills Payable:</span>
                <span className="font-bold text-slate-900">{ppo?.finalized_payable?.formatted || 'Rs. 0.00'}</span>
              </div>
              <div className="flex justify-between items-center text-slate-600">
                <span>Settled Collections:</span>
                <span className="font-bold text-emerald-700">{ppo?.collected?.formatted || 'Rs. 0.00'}</span>
              </div>
            </CardContent>
          </Card>

          {/* Monthly Subscriptions Ledger Card */}
          <Card className="border-slate-200 shadow-sm">
            <CardHeader className="border-b border-slate-100 bg-indigo-50/30 pb-3">
              <div className="flex items-center justify-between">
                <div className="flex items-center gap-2">
                  <Badge variant="outline" className="border-indigo-200 bg-indigo-50 text-indigo-700">Monthly</Badge>
                  <CardTitle className="text-sm font-bold text-slate-900">Monthly Subscriptions Ledger</CardTitle>
                </div>
                <Button
                  variant="ghost"
                  size="sm"
                  onClick={() => updateModel('monthly')}
                  className="h-7 text-xs text-indigo-600 hover:text-indigo-800"
                >
                  Focus Monthly <ArrowRight className="ml-1 h-3 w-3" />
                </Button>
              </div>
              <CardDescription className="text-xs">Prepaid recurring subscriptions and frozen invoices</CardDescription>
            </CardHeader>
            <CardContent className="pt-4 space-y-3 text-xs">
              <div className="grid grid-cols-2 gap-2">
                <div className="rounded-lg bg-slate-50 p-2.5">
                  <span className="text-slate-500">Effective Monthly Businesses</span>
                  <p className="text-base font-bold text-slate-900">{monthly?.effective_monthly_businesses ?? 0}</p>
                </div>
                <div className="rounded-lg bg-slate-50 p-2.5">
                  <span className="text-slate-500">Current Subscriptions</span>
                  <p className="text-base font-bold text-slate-900">{monthly?.current_subscriptions ?? 0}</p>
                </div>
                <div className="rounded-lg bg-slate-50 p-2.5">
                  <span className="text-slate-500">Active Paid Coverage</span>
                  <p className="text-base font-bold text-emerald-700">{monthly?.subscriptions_by_status?.active ?? 0}</p>
                </div>
                <div className="rounded-lg bg-slate-50 p-2.5">
                  <span className="text-slate-500">Trial / Grace / Suspended</span>
                  <p className="text-base font-bold text-slate-900">
                    {monthly?.subscriptions_by_status?.trialing ?? 0} / {monthly?.subscriptions_by_status?.grace_period ?? 0} / {monthly?.suspended_subscriptions ?? 0}
                  </p>
                </div>
              </div>
              <div className="border-t border-slate-100 pt-2 flex justify-between items-center text-slate-600">
                <span>Outstanding Invoices:</span>
                <span className="font-bold text-slate-900">{monthly?.unpaid_invoices ?? 0} open</span>
              </div>
              <div className="flex justify-between items-center text-slate-600">
                <span>Outstanding Receivables:</span>
                <span className="font-bold text-slate-900">
                  {formatMoney(monthlyOutstandingMinor)}
                </span>
              </div>
            </CardContent>
          </Card>
        </div>
      )}
    </div>
  );
}
