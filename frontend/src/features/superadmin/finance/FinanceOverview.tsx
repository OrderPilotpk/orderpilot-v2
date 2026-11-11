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
import { getFinancePeriodRange } from './financePeriod';

export function FinanceOverview() {
  const [searchParams, setSearchParams] = useSearchParams();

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

  const overviewQuery = useQuery({
    queryKey: ['finance-overview', range.period_start, range.period_end],
    queryFn: () => commercialBillingAdminApi.overview({ period_start: range.period_start, period_end: range.period_end }),
  });

  const pendingPaymentsQuery = useQuery({
    queryKey: ['finance-pending-payments-count'],
    queryFn: () => commercialBillingAdminApi.payments({ status: 'pending_verification', per_page: 1 }),
  });

  const overview = overviewQuery.data;
  const prepaid = overview?.prepaid_wallet;
  const pendingReviewCount = pendingPaymentsQuery.data?.meta?.total ?? 0;
  const overdueCount = overview?.receivables?.overdue_statement_count ?? 0;
  const overdueMinor = overview?.receivables?.overdue?.minor ?? 0;

  const navigateToSection = (section: string, params: Record<string, string> = {}) => {
    const next = new URLSearchParams(searchParams);
    next.set('section', section);
    Object.entries(params).forEach(([key, val]) => next.set(key, val));
    setSearchParams(next);
  };

  if (overviewQuery.isLoading) {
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

  if (overviewQuery.isError) {
    return (
      <Card className="border-rose-200 bg-rose-50/50">
        <CardContent className="flex items-center justify-between p-6">
          <div className="flex items-center gap-3 text-rose-700">
            <AlertCircle className="h-5 w-5" />
            <div>
              <p className="font-semibold">Failed to load finance overview</p>
              <p className="text-sm text-rose-600">Please retry fetching commercial accounting metrics.</p>
            </div>
          </div>
          <Button variant="outline" size="sm" onClick={() => overviewQuery.refetch()}>
            <RefreshCw className="mr-2 h-4 w-4" /> Retry
          </Button>
        </CardContent>
      </Card>
    );
  }

  return (
    <div className="space-y-6">
      {/* Activity Period Controls */}
      <div className="flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-sm md:flex-row md:items-center md:justify-between">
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

      {/* Primary KPI Cards */}
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
        {/* Card 1: OrderPilot Fees (Selected-period accrued fee) */}
        <Card className="border-slate-200 shadow-sm transition hover:shadow-md">
          <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
            <CardTitle className="text-xs font-semibold uppercase tracking-wider text-slate-500">
              OrderPilot Fees
            </CardTitle>
            <div className="rounded-md bg-emerald-50 p-2 text-emerald-600">
              <TrendingUp className="h-4 w-4" />
            </div>
          </CardHeader>
          <CardContent>
            <div className="text-2xl font-bold tracking-tight text-slate-900" data-testid="kpi-accrued-fees">
              {overview?.accrued_gross_fee?.formatted || 'Rs. 0.00'}
            </div>
            <p className="mt-1 text-xs text-slate-500" data-testid="kpi-accrued-fees-scope">Order fees accrued from billable orders of weekly and prepaid restaurants (not cash received). Includes the prepaid wallet commissions below.</p>
            <div className="mt-3 flex items-center gap-2 border-t border-slate-100 pt-2 text-[11px] text-slate-600">
              <span>{overview?.billable_orders ?? 0} orders</span>
              <span>·</span>
              <span>{overview?.eligible_order_value?.formatted || 'Rs. 0.00'} sales</span>
            </div>
          </CardContent>
        </Card>

        {/* Card 2: Received (Selected-period collections against bills) */}
        <Card className="border-slate-200 shadow-sm transition hover:shadow-md">
          <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
            <CardTitle className="text-xs font-semibold uppercase tracking-wider text-slate-500">
              Weekly Bills Collected
            </CardTitle>
            <div className="rounded-md bg-blue-50 p-2 text-blue-600">
              <Wallet className="h-4 w-4" />
            </div>
          </CardHeader>
          <CardContent>
            <div className="text-2xl font-bold tracking-tight text-slate-900" data-testid="kpi-collected">
              {overview?.collected?.formatted || 'Rs. 0.00'}
            </div>
            <p className="mt-1 text-xs text-slate-500">Legacy weekly bills only; excludes prepaid wallets</p>
            <div className="mt-3 flex items-center gap-2 border-t border-slate-100 pt-2 text-[11px] text-slate-600">
              <span>Period payable:</span>
              <span className="font-semibold text-slate-800">{overview?.finalized_payable?.formatted || 'Rs. 0.00'}</span>
            </div>
          </CardContent>
        </Card>

        {/* Card 3: Amount Due (All-time receivable truth) */}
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
              {overview?.receivables?.amount_due?.formatted || 'Rs. 0.00'}
            </div>
            <p className="mt-1 text-xs text-slate-500">Total outstanding balance</p>
            <div className="mt-3 flex items-center gap-2 border-t border-slate-100 pt-2 text-[11px] text-slate-600">
              <span>{overview?.receivables?.outstanding_statement_count ?? 0} unpaid finalized bills</span>
            </div>
          </CardContent>
        </Card>

        {/* Card 4: Overdue (All-time overdue truth) */}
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
              {overview?.receivables?.overdue?.formatted || 'Rs. 0.00'}
            </div>
            <p className="mt-1 text-xs text-slate-500">Past due date</p>
            <div className="mt-3 flex items-center gap-2 border-t border-slate-100 pt-2 text-[11px] text-slate-600">
              <span>{overdueCount} overdue bills</span>
            </div>
          </CardContent>
        </Card>
      </div>

      {/* Prepaid PAYG wallets: separate from weekly bills; figures are never summed with them */}
      <div className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm" data-testid="prepaid-wallet-section">
        <div className="border-b border-slate-100 pb-3">
          <h3 className="text-sm font-semibold text-slate-900">Prepaid Wallets (PAYG)</h3>
          <p className="text-xs text-slate-500">Separate from weekly bills. These figures are not added to the weekly totals above, and prepaid commissions are already part of OrderPilot Fees, so never add them to it.</p>
        </div>

        <div className="mt-4 grid grid-cols-1 gap-4 md:grid-cols-2">
          <div className="rounded-lg border border-slate-200 p-4">
            <div className="flex items-center gap-2">
              <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">Wallet Top-ups Received (net)</span>
              <Badge variant="outline" className="h-5 border-slate-200 bg-slate-50 px-1.5 text-[10px] font-medium text-slate-600">Selected period</Badge>
            </div>
            <div className="mt-1 text-xl font-bold tracking-tight text-slate-900" data-testid="kpi-wallet-topups">
              {prepaid?.net_topups_received?.formatted || 'Rs. 0.00'}
            </div>
            <p className="mt-1 text-xs text-slate-500">Verified top-ups minus reversals. Restaurant funds held in wallets, not OrderPilot revenue.</p>
          </div>
          <div className="rounded-lg border border-slate-200 p-4">
            <div className="flex items-center gap-2">
              <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">PAYG Commissions Collected (net)</span>
              <Badge variant="outline" className="h-5 border-slate-200 bg-slate-50 px-1.5 text-[10px] font-medium text-slate-600">Selected period</Badge>
            </div>
            <div className="mt-1 text-xl font-bold tracking-tight text-slate-900" data-testid="kpi-wallet-commissions">
              {prepaid?.net_commissions_collected?.formatted || 'Rs. 0.00'}
            </div>
            <p className="mt-1 text-xs text-slate-500" data-testid="kpi-wallet-commissions-scope">Wallet charges for completed orders minus reversals. Held funds are not counted. Cash already collected from fees included in OrderPilot Fees, not extra revenue.</p>
          </div>
        </div>

        <div className="mt-4 rounded-lg border border-dashed border-slate-300 bg-slate-50/60 p-3" data-testid="wallet-current-balances">
          <div className="flex flex-wrap items-center gap-2">
            <span className="text-xs font-semibold uppercase tracking-wider text-slate-600">Current wallet balances</span>
            <Badge variant="outline" className="h-5 border-slate-300 bg-white px-1.5 text-[10px] font-medium text-slate-600">
              As of now, not affected by the date selector
            </Badge>
            <span className="text-[11px] text-slate-500">{prepaid?.wallet_count ?? 0} wallets</span>
          </div>
          <div className="mt-2 grid grid-cols-3 gap-3">
            <div>
              <div className="text-[11px] font-medium uppercase tracking-wider text-slate-500">Total balance</div>
              <div className="text-base font-bold text-slate-900" data-testid="kpi-wallet-balance">{prepaid?.current_balance?.formatted || 'Rs. 0.00'}</div>
            </div>
            <div>
              <div className="text-[11px] font-medium uppercase tracking-wider text-slate-500">Reserved</div>
              <div className="text-base font-bold text-slate-900" data-testid="kpi-wallet-reserved">{prepaid?.current_reserved?.formatted || 'Rs. 0.00'}</div>
            </div>
            <div>
              <div className="text-[11px] font-medium uppercase tracking-wider text-slate-500">Available</div>
              <div className="text-base font-bold text-slate-900" data-testid="kpi-wallet-available">{prepaid?.current_available?.formatted || 'Rs. 0.00'}</div>
            </div>
          </div>
        </div>
      </div>

      {/* Needs Attention Section */}
      <div className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <div className="flex items-center justify-between border-b border-slate-100 pb-3">
          <div>
            <h3 className="text-sm font-semibold text-slate-900">Operational Attention Queue</h3>
            <p className="text-xs text-slate-500">Authoritative actionable items requiring SuperAdmin review</p>
          </div>
        </div>

        <div className="mt-4 grid grid-cols-1 gap-4 md:grid-cols-2">
          {/* Overdue Bills Item */}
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
                  Totaling {overview?.receivables?.overdue?.formatted || 'Rs. 0.00'} past due date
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
              <div className={`flex h-10 w-10 items-center justify-center rounded-lg ${pendingReviewCount > 0 ? 'bg-amber-50 text-amber-600' : 'bg-slate-50 text-slate-500'}`}>
                <Clock className="h-5 w-5" />
              </div>
              <div>
                <div className="flex items-center gap-2">
                  <span className="text-sm font-semibold text-slate-900">
                    {pendingReviewCount} Pending Payment {pendingReviewCount === 1 ? 'Claim' : 'Claims'}
                  </span>
                  {pendingReviewCount > 0 && (
                    <Badge variant="outline" className="border-amber-200 bg-amber-50 text-[10px] text-amber-700">
                      Needs Verification
                    </Badge>
                  )}
                </div>
                <p className="text-xs text-slate-500">Restaurant payment submissions awaiting verification</p>
              </div>
            </div>
            <Button
              type="button"
              size="sm"
              variant="outline"
              onClick={() => navigateToSection('payments')}
              className="text-xs"
            >
              Review in Payments <ArrowRight className="ml-1 h-3.5 w-3.5" />
            </Button>
          </div>
        </div>
      </div>

      {/* Secondary Context Strip */}
      <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
        <div className="rounded-lg border border-slate-200 bg-slate-50/60 p-3">
          <div className="text-[11px] font-medium text-slate-500 uppercase tracking-wider">Billable Sales</div>
          <div className="mt-1 text-base font-bold text-slate-900">{overview?.eligible_order_value?.formatted || 'Rs. 0.00'}</div>
          <div className="mt-0.5 text-[10px] text-slate-500">Selected period gross eligible</div>
        </div>
        <div className="rounded-lg border border-slate-200 bg-slate-50/60 p-3">
          <div className="text-[11px] font-medium text-slate-500 uppercase tracking-wider">Active Billed</div>
          <div className="mt-1 text-base font-bold text-slate-900">{overview?.active_billed_businesses ?? 0}</div>
          <div className="mt-0.5 text-[10px] text-slate-500">Restaurants with pricing</div>
        </div>
        <div className="rounded-lg border border-slate-200 bg-slate-50/60 p-3">
          <div className="text-[11px] font-medium text-slate-500 uppercase tracking-wider">Finalized Payable</div>
          <div className="mt-1 text-base font-bold text-slate-900">{overview?.finalized_payable?.formatted || 'Rs. 0.00'}</div>
          <div className="mt-0.5 text-[10px] text-slate-500">Bills created in period</div>
        </div>
        <div className="rounded-lg border border-slate-200 bg-slate-50/60 p-3">
          <div className="text-[11px] font-medium text-slate-500 uppercase tracking-wider">Settlement Rate</div>
          <div className="mt-1 text-base font-bold text-slate-900">
            {overview?.finalized_payable && overview.finalized_payable.minor > 0
              ? `${Math.min(100, Math.round((overview.collected.minor / overview.finalized_payable.minor) * 100))}%`
              : '100%'}
          </div>
          <div className="mt-0.5 text-[10px] text-slate-500">Settled vs finalized in period</div>
        </div>
      </div>
    </div>
  );
}
