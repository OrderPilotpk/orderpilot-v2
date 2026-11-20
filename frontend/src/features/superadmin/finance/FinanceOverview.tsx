import { useMemo, useState, type ReactNode } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Link, useSearchParams } from 'react-router-dom';
import { AlertCircle, ArrowRight, Calendar, CheckCircle2, RefreshCw } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Input } from '../../../components/ui/input';
import { Skeleton } from '../../../components/ui/skeleton';
import { formatPkrMinor } from '../../settings/api/walletBillingApi';
import { commercialBillingAdminApi, type CommercialKpis } from '../api/commercialBillingAdminApi';
import { prepaidAdminApi, type PaygOverview } from '../api/prepaidAdminApi';
import { getFinancePeriodRange } from './financePeriod';
import { FinanceSectionHeader } from './FinanceSectionHeader';

/** What a figure covers. Every number on this page says whether it is for the chosen period, right now, or all time. */
function Scope({ children }: { children: ReactNode }) {
  return <span className="rounded-full border border-slate-200 bg-slate-50 px-2 py-0.5 text-[10px] font-medium text-slate-600">{children}</span>;
}

function Metric({ label, scope, value, valueTestId, sub, subTestId, action, tone = 'neutral' }: {
  label: string; scope: string; value: ReactNode; valueTestId?: string; sub: ReactNode; subTestId?: string; action?: ReactNode; tone?: 'neutral' | 'warn';
}) {
  return (
    <div className={`flex h-full flex-col rounded-xl border p-4 shadow-sm ${tone === 'warn' ? 'border-amber-200 bg-amber-50/50' : 'border-slate-200 bg-white'}`}>
      <div className="flex items-center justify-between gap-2">
        <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">{label}</span>
        <Scope>{scope}</Scope>
      </div>
      <div className="mt-2 text-2xl font-bold tracking-tight text-slate-900" data-testid={valueTestId}>{value}</div>
      <p className="mt-1 text-xs text-slate-500" data-testid={subTestId}>{sub}</p>
      {action ? <div className="mt-auto pt-3">{action}</div> : null}
    </div>
  );
}

const linkClass = 'inline-flex items-center gap-1 text-sm font-medium text-emerald-700 hover:underline';
const Go = ({ to, children }: { to: string; children: ReactNode }) => <Link to={to} className={linkClass}>{children}<ArrowRight className="h-3.5 w-3.5" aria-hidden="true" /></Link>;

interface AttentionItem { id: string; label: string; detail: string; to: string; cta: string; tone: 'danger' | 'warn' }

/** Only things that are actually wrong or waiting, each with the count the server reported. An empty queue is a single calm line. */
export function buildAttention(payg: PaygOverview | undefined, kpis: CommercialKpis | undefined, pendingPaymentClaims: number): AttentionItem[] {
  const items: AttentionItem[] = [];
  const restaurants = (cohort: string) => `/admin/finance?section=restaurants&model=payg&pcohort=${cohort}`;
  if (payg) {
    if (payg.topups_pending.count > 0) items.push({ id: 'topups', tone: 'warn', label: `${payg.topups_pending.count} wallet top-up${payg.topups_pending.count === 1 ? '' : 's'} waiting for verification`, detail: `${formatPkrMinor(payg.topups_pending.total_minor)} claimed. Confirm the money arrived before approving.`, to: '/admin/finance?section=wallets', cta: 'Review top-ups' });
    if (payg.wallet_health.negative_count > 0) items.push({ id: 'negative', tone: 'danger', label: `${payg.wallet_health.negative_count} wallet${payg.wallet_health.negative_count === 1 ? ' is' : 's are'} below zero`, detail: `${formatPkrMinor(payg.wallet_health.negative_total_minor)} below zero in total, after reversals.`, to: restaurants('negative'), cta: 'See restaurants' });
    if (payg.incidents.outstanding > 0) items.push({ id: 'incidents', tone: 'danger', label: `${payg.incidents.outstanding} unresolved finance incident${payg.incidents.outstanding === 1 ? '' : 's'}`, detail: 'A wallet went negative and the incident is not resolved yet.', to: '/admin/finance?section=incidents', cta: 'Open incidents' });
    if (payg.anomalies.ledger_mismatch > 0) items.push({ id: 'mismatch', tone: 'danger', label: `${payg.anomalies.ledger_mismatch} wallet${payg.anomalies.ledger_mismatch === 1 ? '' : 's'} disagree with the ledger`, detail: 'The ledger is the record. Investigate before correcting anything.', to: restaurants('mismatch'), cta: 'See restaurants' });
    if (payg.anomalies.ledger_mismatch_deleted > 0) items.push({ id: 'mismatch-deleted', tone: 'warn', label: `${payg.anomalies.ledger_mismatch_deleted} deleted restaurant wallet${payg.anomalies.ledger_mismatch_deleted === 1 ? '' : 's'} disagree with the ledger`, detail: 'These restaurants are deleted, so they are not in the restaurant list. The ledger is the record.', to: '/admin/finance?section=transactions', cta: 'Open transactions' });
    if (payg.anomalies.pricing_unavailable > 0) items.push({ id: 'pricing', tone: 'danger', label: `${payg.anomalies.pricing_unavailable} restaurant${payg.anomalies.pricing_unavailable === 1 ? '' : 's'} with no resolvable price`, detail: 'The platform terms cannot be resolved for these restaurants.', to: '/admin/finance?section=settings&s=pricing', cta: 'Review pricing' });
    if (payg.anomalies.suspended_but_funded > 0) items.push({ id: 'suspended', tone: 'warn', label: `${payg.anomalies.suspended_but_funded} suspended restaurant${payg.anomalies.suspended_but_funded === 1 ? '' : 's'} with available funds`, detail: 'A top-up never lifts a suspension.', to: restaurants('suspended'), cta: 'See restaurants' });
    if (payg.cohorts.no_available_after_trial > 0) items.push({ id: 'nofunds', tone: 'warn', label: `${payg.cohorts.no_available_after_trial} restaurant${payg.cohorts.no_available_after_trial === 1 ? '' : 's'} out of funds after the trial`, detail: 'New orders that carry a commission cannot be accepted.', to: restaurants('no_available'), cta: 'See restaurants' });
  }
  const overdue = kpis?.receivables?.overdue_statement_count ?? 0;
  if (overdue > 0) items.push({ id: 'overdue', tone: 'danger', label: `${overdue} overdue weekly bill${overdue === 1 ? '' : 's'}`, detail: `${kpis?.receivables?.overdue.formatted ?? ''} past due on legacy weekly billing.`, to: '/admin/finance?section=restaurants&model=legacy&balance=overdue', cta: 'See restaurants' });
  if (pendingPaymentClaims > 0) items.push({ id: 'claims', tone: 'warn', label: `${pendingPaymentClaims} weekly payment claim${pendingPaymentClaims === 1 ? '' : 's'} waiting for verification`, detail: 'Legacy weekly billing payments submitted by restaurants.', to: '/admin/finance?section=legacy&view=payments', cta: 'Review payments' });
  return items;
}

export function FinanceOverview() {
  const [searchParams, setSearchParams] = useSearchParams();

  const period = searchParams.get('period') || 'current';
  const urlStart = searchParams.get('start') || '';
  const urlEnd = searchParams.get('end') || '';
  const [customStart, setCustomStart] = useState(urlStart);
  const [customEnd, setCustomEnd] = useState(urlEnd);
  const [customError, setCustomError] = useState<string | null>(null);
  const range = useMemo(() => getFinancePeriodRange(period, urlStart, urlEnd), [period, urlStart, urlEnd]);

  const updatePeriod = (newPeriod: string, startVal?: string, endVal?: string) => {
    const next = new URLSearchParams(searchParams);
    next.set('period', newPeriod);
    if (newPeriod === 'custom' && startVal && endVal) { next.set('start', startVal); next.set('end', endVal); } else { next.delete('start'); next.delete('end'); }
    setSearchParams(next, { replace: true });
  };
  const applyCustom = () => {
    if (!customStart || !customEnd) return setCustomError('Both start and end dates are required.');
    if (new Date(customStart) >= new Date(customEnd)) return setCustomError('End date must be after start date.');
    setCustomError(null);
    updatePeriod('custom', customStart, customEnd);
  };
  const resetPeriod = () => { setCustomStart(''); setCustomEnd(''); setCustomError(null); updatePeriod('current'); };

  const overviewQuery = useQuery({
    queryKey: ['finance-overview', range.period_start, range.period_end],
    queryFn: () => commercialBillingAdminApi.overview({ period_start: range.period_start, period_end: range.period_end }),
  });
  const paygQuery = useQuery({ queryKey: ['payg-overview'], queryFn: prepaidAdminApi.overview });
  const pendingPaymentsQuery = useQuery({
    queryKey: ['finance-pending-payments-count'],
    queryFn: () => commercialBillingAdminApi.payments({ status: 'pending_verification', per_page: 1 }),
  });

  const overview = overviewQuery.data;
  const prepaid = overview?.prepaid_wallet;
  const payg = paygQuery.data;
  const pendingClaims = pendingPaymentsQuery.data?.meta?.total ?? 0;
  const attention = useMemo(() => buildAttention(payg, overview, pendingClaims), [payg, overview, pendingClaims]);
  const legacyCount = payg?.cohorts.legacy_weekly ?? null;
  const legacyActive = legacyCount === null || legacyCount > 0 || (overview?.receivables?.amount_due?.minor ?? 0) > 0 || (overview?.collected?.minor ?? 0) > 0;

  if (overviewQuery.isLoading) {
    return (
      <div className="space-y-4" aria-busy="true">
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">{Array.from({ length: 4 }).map((_, i) => <Skeleton key={i} className="h-36 w-full rounded-xl" />)}</div>
        <Skeleton className="h-48 w-full rounded-xl" />
      </div>
    );
  }
  if (overviewQuery.isError) {
    return (
      <div className="flex items-center justify-between gap-3 rounded-xl border border-rose-200 bg-rose-50/60 p-5" role="alert">
        <div className="flex items-center gap-3 text-rose-700">
          <AlertCircle className="h-5 w-5" aria-hidden="true" />
          <div><p className="font-semibold">The finance overview could not be loaded</p><p className="text-sm text-rose-600">Nothing is shown rather than a wrong number. Try again.</p></div>
        </div>
        <Button variant="outline" size="sm" onClick={() => overviewQuery.refetch()}><RefreshCw className="mr-2 h-4 w-4" /> Retry</Button>
      </div>
    );
  }

  return (
    <div className="space-y-6">
      <FinanceSectionHeader
        title="Financial overview"
        purpose="What OrderPilot has earned, what restaurants hold in their wallets, and what needs your attention."
        actions={(
          <div className="flex flex-wrap items-center gap-1.5" role="group" aria-label="Reporting period">
            <Calendar className="h-4 w-4 text-slate-500" aria-hidden="true" />
            <span className="mr-1 text-sm font-semibold text-slate-900" data-testid="period-label">{range.label}</span>
            {([['current', 'This month'], ['previous', 'Last month']] as const).map(([id, label]) => (
              <Button key={id} type="button" size="sm" variant={period === id ? 'default' : 'outline'} onClick={() => updatePeriod(id)} className="h-8 text-xs">{label}</Button>
            ))}
            <Button type="button" size="sm" variant={period === 'custom' ? 'default' : 'outline'} onClick={() => updatePeriod('custom', customStart, customEnd)} className="h-8 text-xs">Custom</Button>
            {period === 'custom' && <Button type="button" size="sm" variant="ghost" onClick={resetPeriod} className="h-8 text-xs text-slate-500">Reset</Button>}
          </div>
        )}
      />

      {period === 'custom' && (
        <div className="flex flex-wrap items-center gap-3 rounded-lg border border-slate-200 bg-slate-50/80 p-3 text-xs">
          <span className="font-medium text-slate-600">Select range:</span>
          <Input type="date" aria-label="Range start" value={customStart} onChange={(e) => setCustomStart(e.target.value)} className="h-8 w-36 bg-white text-xs" />
          <span className="text-slate-400">to</span>
          <Input type="date" aria-label="Range end" value={customEnd} onChange={(e) => setCustomEnd(e.target.value)} className="h-8 w-36 bg-white text-xs" />
          <Button type="button" size="sm" onClick={applyCustom} className="h-8 text-xs">Apply range</Button>
          {customError && <span className="text-rose-600">{customError}</span>}
        </div>
      )}

      {/* The four numbers that matter. Each says what it covers; none is added to another. */}
      <section aria-label="Key figures" className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <Metric
          label="Fees earned" scope="This period" value={overview?.accrued_gross_fee?.formatted || 'Rs. 0.00'} valueTestId="kpi-accrued-fees"
          sub={<span data-testid="kpi-accrued-fees-scope">OrderPilot fees on {overview?.billable_orders ?? 0} billable orders ({overview?.eligible_order_value?.formatted || 'Rs. 0.00'} sales). Earned, not cash received. Includes the wallet commissions below.</span>}
        />
        <Metric
          label="Restaurant wallet funds" scope="Right now" value={prepaid?.current_balance?.formatted ?? '—'} valueTestId="kpi-wallet-balance"
          sub={prepaid ? <>Held for restaurants, <strong>not revenue</strong>. {prepaid.current_available.formatted} available · {prepaid.current_reserved.formatted} held for orders in progress · {prepaid.wallet_count} wallet{prepaid.wallet_count === 1 ? '' : 's'}.</> : 'Wallet balances are not available.'}
          action={<Go to="/admin/finance?section=restaurants&model=payg">Open restaurants</Go>}
        />
        <Metric
          label="Waiting for approval" scope="Right now" tone={payg && payg.topups_pending.count > 0 ? 'warn' : 'neutral'}
          value={payg ? String(payg.topups_pending.count) : '—'} valueTestId="kpi-pending-topups"
          sub={payg ? (payg.topups_pending.count > 0 ? `${formatPkrMinor(payg.topups_pending.total_minor)} of wallet top-ups to verify.` : 'No wallet top-ups to verify.') : 'Pending top-ups are not available.'}
          action={<Go to="/admin/finance?section=wallets">Review top-ups</Go>}
        />
        <Metric
          label="Needs attention" scope="Right now" tone={attention.length > 0 ? 'warn' : 'neutral'}
          value={String(attention.length)} valueTestId="kpi-attention"
          sub={attention.length > 0 ? `Item${attention.length === 1 ? '' : 's'} listed below.` : 'Nothing is waiting.'}
          action={attention.length > 0 ? <a href="#attention" className={linkClass}>See the list<ArrowRight className="h-3.5 w-3.5" aria-hidden="true" /></a> : undefined}
        />
      </section>

      {/* Attention queue: only real exceptions. */}
      <section id="attention" aria-label="Needs attention" className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm" data-testid="attention-queue">
        <h3 className="text-sm font-semibold text-slate-900">Needs attention</h3>
        {paygQuery.isError && (
          <p className="mt-2 text-xs text-amber-800" role="status">Wallet exceptions could not be loaded, so this list may be incomplete. <button type="button" className="font-medium underline" onClick={() => paygQuery.refetch()}>Retry</button></p>
        )}
        {attention.length === 0 && !paygQuery.isError ? (
          <p className="mt-3 flex items-center gap-2 text-sm text-slate-600" data-testid="attention-empty"><CheckCircle2 className="h-4 w-4 text-emerald-600" aria-hidden="true" /> Nothing needs attention right now.</p>
        ) : (
          <ul className="mt-3 divide-y divide-slate-100">
            {attention.map((item) => (
              <li key={item.id} className="flex flex-wrap items-center justify-between gap-2 py-3" data-testid={`attention-${item.id}`}>
                <div className="min-w-0">
                  <div className="flex items-center gap-2 text-sm font-semibold text-slate-900"><span className={`h-2 w-2 rounded-full ${item.tone === 'danger' ? 'bg-rose-500' : 'bg-amber-500'}`} aria-hidden="true" />{item.label}</div>
                  <p className="ml-4 text-xs text-slate-500">{item.detail}</p>
                </div>
                <Go to={item.to}>{item.cta}</Go>
              </li>
            ))}
          </ul>
        )}
      </section>

      {/* Supporting detail: collapsed by default so the page stays readable. */}
      <details className="rounded-xl border border-slate-200 bg-white shadow-sm" data-testid="prepaid-wallet-section">
        <summary className="cursor-pointer select-none p-4 text-sm font-semibold text-slate-900">Wallet movement this period <span className="ml-2 font-normal text-slate-500">top-ups, commissions and held funds</span></summary>
        <div className="space-y-3 border-t border-slate-100 p-4">
          <p className="text-xs text-slate-500">Restaurant funds are separate from earned fees: top-ups are never revenue, and wallet commissions are already part of &quot;Fees earned&quot;, so never add them to it.</p>
          <dl className="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <div className="rounded-lg border border-slate-200 p-3"><dt className="flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-slate-500">Top-ups received (net) <Scope>This period</Scope></dt><dd className="mt-1 text-lg font-bold text-slate-900" data-testid="kpi-wallet-topups">{prepaid?.net_topups_received?.formatted || 'Rs. 0.00'}</dd><p className="text-xs text-slate-500">Verified top-ups minus reversals. Restaurant funds, not OrderPilot revenue.</p></div>
            <div className="rounded-lg border border-slate-200 p-3"><dt className="flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-slate-500">Wallet commissions (net) <Scope>This period</Scope></dt><dd className="mt-1 text-lg font-bold text-slate-900" data-testid="kpi-wallet-commissions">{prepaid?.net_commissions_collected?.formatted || 'Rs. 0.00'}</dd><p className="text-xs text-slate-500" data-testid="kpi-wallet-commissions-scope">Charged for completed orders minus reversals. Held funds are not counted. Already included in Fees earned, not extra revenue.</p></div>
            <div className="rounded-lg border border-slate-200 p-3" data-testid="wallet-current-balances"><dt className="flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-slate-500">Wallet balances <Scope>Right now</Scope></dt>
              <dd className="mt-1 text-sm text-slate-700">Total <strong data-testid="kpi-wallet-balance-detail">{prepaid?.current_balance?.formatted || 'Rs. 0.00'}</strong><br />Held <strong data-testid="kpi-wallet-reserved">{prepaid?.current_reserved?.formatted || 'Rs. 0.00'}</strong> · Available <strong data-testid="kpi-wallet-available">{prepaid?.current_available?.formatted || 'Rs. 0.00'}</strong></dd>
              <p className="mt-1 text-xs text-slate-500">As of now, not affected by the period. Held funds are reserved, not spent.</p></div>
          </dl>
        </div>
      </details>

      {legacyActive && (
        <details className="rounded-xl border border-slate-200 bg-white shadow-sm" data-testid="legacy-receivables">
          <summary className="cursor-pointer select-none p-4 text-sm font-semibold text-slate-900">Legacy weekly billing <span className="ml-2 font-normal text-slate-500">receivables from restaurants billed weekly{legacyCount !== null ? ` (${legacyCount})` : ''}</span></summary>
          <div className="space-y-3 border-t border-slate-100 p-4">
            <dl className="grid grid-cols-2 gap-3 lg:grid-cols-4">
              <div className="rounded-lg border border-slate-200 p-3"><dt className="text-xs font-semibold uppercase tracking-wider text-slate-500">Weekly bills collected <Scope>This period</Scope></dt><dd className="mt-1 text-lg font-bold text-slate-900" data-testid="kpi-collected">{overview?.collected?.formatted || 'Rs. 0.00'}</dd><p className="text-xs text-slate-500">Legacy weekly bills only; excludes wallets. Period payable {overview?.finalized_payable?.formatted || 'Rs. 0.00'}.</p></div>
              <div className="rounded-lg border border-slate-200 p-3"><dt className="text-xs font-semibold uppercase tracking-wider text-slate-500">Amount due <Scope>All time</Scope></dt><dd className="mt-1 text-lg font-bold text-slate-900" data-testid="kpi-amount-due">{overview?.receivables?.amount_due?.formatted || 'Rs. 0.00'}</dd><p className="text-xs text-slate-500">{overview?.receivables?.outstanding_statement_count ?? 0} unpaid finalized bills.</p></div>
              <div className="rounded-lg border border-slate-200 p-3"><dt className="text-xs font-semibold uppercase tracking-wider text-slate-500">Overdue <Scope>All time</Scope></dt><dd className="mt-1 text-lg font-bold text-slate-900" data-testid="kpi-overdue">{overview?.receivables?.overdue?.formatted || 'Rs. 0.00'}</dd><p className="text-xs text-slate-500">{overview?.receivables?.overdue_statement_count ?? 0} overdue bills past their due date.</p></div>
              <div className="rounded-lg border border-slate-200 p-3"><dt className="text-xs font-semibold uppercase tracking-wider text-slate-500">Restaurants billed <Scope>This period</Scope></dt><dd className="mt-1 text-lg font-bold text-slate-900">{overview?.active_billed_businesses ?? 0}</dd><p className="text-xs text-slate-500">With pricing configured.</p></div>
            </dl>
            <Go to="/admin/finance?section=legacy">Open legacy weekly billing</Go>
          </div>
        </details>
      )}

      {payg && (
        <p className="text-xs text-slate-500" data-testid="overview-mix">
          {payg.cohorts.payg_total} restaurant{payg.cohorts.payg_total === 1 ? '' : 's'} on pay-as-you-go ({payg.cohorts.trial_active} in free trial) · {payg.cohorts.legacy_weekly} on legacy weekly billing ·{' '}
          <Link to="/admin/finance?section=settings&s=pricing" className="font-medium text-emerald-700 hover:underline">Review pricing</Link> ·{' '}
          <Link to="/admin/finance?section=transactions" className="font-medium text-emerald-700 hover:underline">Open transactions</Link>
        </p>
      )}
    </div>
  );
}
