import type { ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { commercialBillingAdminApi, type BusinessDetailResponse } from '../api/commercialBillingAdminApi';
import { subscriptionBillingAdminApi, type SubscriptionBusinessDetail } from '../api/subscriptionBillingAdminApi';

type Props = {
  detail: SubscriptionBusinessDetail;
  commercial?: BusinessDetailResponse;
  commercialLoading?: boolean;
  commercialFailed?: boolean;
  timezone?: string;
  onTrial: () => void;
  onPlan: () => void;
  onSwitch: () => void;
  onHold: () => void;
  featureTable: ReactNode;
};

export const billingMoney = (minor: number | null | undefined, currency: string | null | undefined) =>
  minor === null || minor === undefined || !currency ? 'Not available' : `${currency} ${(minor / 100).toLocaleString('en-PK', { maximumFractionDigits: 2 })}`;
export const billingDate = (value: string | null | undefined, timezone = 'Asia/Karachi') => {
  if (!value || !Number.isFinite(Date.parse(value))) return 'Not available';
  try { return `${new Intl.DateTimeFormat('en-PK', { dateStyle: 'medium', timeStyle: 'short', timeZone: timezone }).format(new Date(value))} (${timezone})`; }
  catch { return 'Not available'; }
};
const readable = (value: string | null | undefined) => value ? value.replace(/_/g, ' ').toLowerCase().replace(/^./, char => char.toUpperCase()) : 'Not available';
const fact = (label: string, value: ReactNode) => <div className="rounded-xl border border-brand-border/70 bg-brand-bg/40 p-3"><dt className="text-xs text-brand-muted">{label}</dt><dd className="mt-1 text-sm font-semibold text-brand-navy">{value}</dd></div>;

export function Business360OverviewBilling({ detail, commercial, timezone, loading, failed }: { detail?: SubscriptionBusinessDetail; commercial?: BusinessDetailResponse; timezone?: string; loading: boolean; failed: boolean }) {
  const model = detail?.billing_model;
  const monthly = model === 'monthly_subscription';
  const ppo = model === 'pay_per_order';
  const id = detail?.business.id;
  const status = detail?.billing_status;
  const latestPpoStatement = useQuery({
    queryKey: ['business360-ppo-latest-finalized-statement', id],
    queryFn: () => commercialBillingAdminApi.statements(id!, { status: 'finalized', per_page: 1 }),
    enabled: ppo && Boolean(id),
  });
  const financeUrl = monthly
    ? `/admin/finance?section=monthly&sub_tab=restaurants&sub_business_id=${encodeURIComponent(id || '')}`
    : `/admin/finance?section=restaurants&business_id=${encodeURIComponent(id || '')}&detail_tab=overview`;
  return <section className="rounded-2xl border border-brand-border/80 bg-white p-5 shadow-xs space-y-3" aria-labelledby="billing-overview-title">
    <div className="flex flex-wrap items-center justify-between gap-2"><div><h2 id="billing-overview-title" className="text-base font-bold text-brand-navy">OrderPilot Billing Summary</h2><p className="text-xs text-brand-muted">{monthly ? 'Monthly subscription coverage and receivables' : ppo ? 'PPO order fees and finalized weekly statements' : 'Billing model needs review'}</p></div>{(monthly || ppo) && <Link to={financeUrl} className="text-sm font-semibold text-brand-primary hover:underline">Open {monthly ? 'Monthly' : 'PPO'} Finance</Link>}</div>
    {loading ? <p role="status" className="text-sm text-brand-muted">Loading billing facts…</p> : failed ? <p role="alert" className="text-sm text-rose-700">Billing facts are unavailable. Refresh before making a decision.</p> : monthly ? <dl className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
      {fact('Pinned plan', detail?.subscription?.plan ? `${detail.subscription.plan.name || 'Plan name unavailable'} · v${detail.subscription.plan.version}` : 'No current plan')}
      {fact('Billing status', status?.state_label || 'Not available')}
      {fact('Due now', billingMoney(status?.due_today_minor, status?.currency))}
      {fact('Access', detail?.access ? detail.access.new_managed_orders_allowed ? 'Operations allowed' : `Restricted · ${readable(detail.access.restriction_reason)}` : 'Not available')}
    </dl> : ppo ? <dl className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
      {fact('Current commission', commercial?.current_pricing_version?.percent || commercial?.overview.current_fee_rate?.percent || 'Not configured')}
      {fact('Estimated fees this week', commercial?.overview.current_week?.estimated_fee ? billingMoney(commercial.overview.current_week.estimated_fee.minor, commercial.overview.current_week.estimated_fee.currency) : 'Not available')}
      {fact('Finalized due', commercial?.overview.receivables ? billingMoney(commercial.overview.receivables.amount_due.minor, commercial.overview.receivables.amount_due.currency) : 'Not available')}
      {fact('Access', detail?.access ? detail.access.new_managed_orders_allowed ? 'Operations allowed' : `Restricted · ${readable(detail.access.restriction_reason)}` : 'Not available')}
    </dl> : <p className="text-sm text-amber-900">Billing model needs review. No plan, fee or payment status is assumed.</p>}
    {!loading && !failed && monthly && <p className="text-xs text-brand-slate">{detail?.subscription?.status === 'trialing' ? `Trial ends ${billingDate(detail.subscription.trial_ends_at, timezone)}` : `Paid through ${billingDate(status?.paid_through_at, timezone)}`} · Upcoming {billingMoney(status?.upcoming_minor, status?.currency)} · {detail?.pending_verification_payments ?? 0} payment claim(s) awaiting verification.</p>}
    {!loading && !failed && ppo && <p className="text-xs text-brand-slate">Overdue {commercial?.overview.receivables ? billingMoney(commercial.overview.receivables.overdue.minor, commercial.overview.receivables.overdue.currency) : 'Not available'} · Latest finalized statement: {latestPpoStatement.isLoading ? 'Loading…' : latestPpoStatement.data?.data[0]?.statement_number || 'None available'} · Next outstanding due {billingDate(commercial?.overview.receivables?.next_due_at, timezone)}.</p>}
  </section>;
}

export function Business360BillingAccess({ detail, commercial, commercialLoading, commercialFailed, timezone, onTrial, onPlan, onSwitch, onHold, featureTable }: Props) {
  const id = detail.business.id;
  const monthly = detail.billing_model === 'monthly_subscription';
  const ppo = detail.billing_model === 'pay_per_order';
  const financeUrl = monthly
    ? `/admin/finance?section=monthly&sub_tab=restaurants&sub_business_id=${encodeURIComponent(id)}`
    : `/admin/finance?section=restaurants&business_id=${encodeURIComponent(id)}&detail_tab=overview`;
  const invoices = useQuery({ queryKey: ['business360-monthly-invoices', id], queryFn: () => subscriptionBillingAdminApi.invoices(id, { per_page: 5 }), enabled: monthly });
  const payments = useQuery({ queryKey: ['business360-monthly-payments', id], queryFn: () => subscriptionBillingAdminApi.payments({ business_id: id, per_page: 5 }), enabled: monthly });
  const statements = useQuery({ queryKey: ['business360-ppo-statements', id], queryFn: () => commercialBillingAdminApi.statements(id, { per_page: 5 }), enabled: ppo });
  const collections = useQuery({ queryKey: ['business360-ppo-payments', id], queryFn: () => commercialBillingAdminApi.payments({ business_id: id, per_page: 5 }), enabled: ppo });
  const audit = useQuery({ queryKey: ['business360-billing-audit', id], queryFn: () => commercialBillingAdminApi.audit(id), enabled: monthly || ppo });
  const sub = monthly ? detail.subscription : null;
  const status = monthly ? detail.billing_status : null;
  const currency = status?.currency || sub?.plan?.currency || commercial?.business.currency;
  const restricted = detail.access?.new_managed_orders_allowed === false;
  const latestStatement = statements.data?.data.find(row => row.statement_status === 'finalized');
  const activity = [
    ...(detail.recent_subscription_activity ?? []).map(row => ({ ...row, source: 'Monthly', actor: row.actor_id || 'System' })),
    ...(audit.data?.data ?? []).filter(row => /billing_model_switch|pricing|cutoff|collection|payment|restriction/.test(row.action)).map(row => ({ ...row, source: 'PPO / model', actor: row.actor?.name || row.actor?.email || 'System' })),
  ].sort((a, b) => Date.parse(b.created_at || '') - Date.parse(a.created_at || '')).slice(0, 12);

  return <div className="space-y-5" data-testid="business360-billing-access">
    {commercialLoading && <p role="status" className="rounded-xl border border-brand-border bg-white p-3 text-sm text-brand-muted">Loading {ppo ? 'PPO' : 'historical PPO'} financial facts…</p>}
    {commercialFailed && <p role="alert" className="rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700">PPO financial facts are unavailable. Review PPO Finance before making a financial decision.</p>}
    <section className="rounded-2xl border border-brand-border/80 bg-white p-5 shadow-xs space-y-4" aria-labelledby="contract-title">
      <div><h2 id="contract-title" className="text-base font-bold text-brand-navy">Current contract & entitlements</h2><p className="text-xs text-brand-muted">Contract facts come from the effective billing model.</p></div>
      {!monthly && !ppo ? <p className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">Billing model needs review. No pricing or plan is assumed.</p> : <>
        <dl className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
          {fact('Billing model', monthly ? 'Monthly Subscription' : 'Pay Per Order')}
          {fact('Effective from', billingDate(detail.current_contract?.effective_from, timezone))}
          {detail.current_contract?.effective_until && fact('Effective until', billingDate(detail.current_contract.effective_until, timezone))}
          {monthly ? <>
            {fact('Pinned plan', sub?.plan ? `${sub.plan.name || 'Plan name unavailable'} · v${sub.plan.version}` : 'No current Monthly plan')}
            {fact('Plan price', billingMoney(sub?.plan?.price_minor, sub?.plan?.currency))}
            {fact('Staff seats', sub?.plan ? `${detail.active_staff_count ?? 'Not available'} active / ${sub.plan.staff_limit} in plan` : 'Not available')}
            {fact('Monthly policy', status?.policy_version ? status.policy_version.replace(/_/g, ' ') : 'Not available')}
          </> : <>
            {fact('PPO rate', commercial ? commercial.current_pricing_version?.percent || commercial.overview.current_fee_rate?.percent ? `${commercial.current_pricing_version?.percent || commercial.overview.current_fee_rate.percent} of eligible order value` : 'Not configured' : 'Not available')}
            {fact('Pricing currency', commercial?.current_pricing_version?.currency || commercial?.business.currency || 'Not available')}
            {fact('Active staff / seat limit', detail.active_staff_count === undefined ? 'Not available' : `${detail.active_staff_count} / ${detail.staff_seat_limit ?? 'Not available'}`)}
          </>}
        </dl>
        {monthly && status?.policy_version && <p className="text-xs text-brand-muted">Invoice amounts are frozen at issuance. The plan price above is the pinned version price; an invoice may differ under the applicable billing policy.</p>}
        {featureTable}
      </>}
    </section>

    <section className="rounded-2xl border border-brand-border/80 bg-white p-5 shadow-xs space-y-4" aria-labelledby="payment-title">
      <div><h2 id="payment-title" className="text-base font-bold text-brand-navy">Payment & operational status</h2><p className="text-xs text-brand-muted">Billing lifecycle and operational access are separate decisions.</p></div>
      {detail.access ? <p className={`rounded-lg border p-3 text-sm ${restricted ? 'border-rose-200 bg-rose-50 text-rose-900' : 'border-emerald-200 bg-emerald-50 text-emerald-900'}`}>
        <strong>{restricted ? 'Operations restricted' : 'Operations allowed'}</strong>{restricted && detail.access.restriction_reason ? ` · ${readable(detail.access.restriction_reason)}` : ''}
      </p> : <p className="text-sm text-brand-muted">Operational access is unavailable. Refresh before making a decision.</p>}
      {detail.operational_hold && <p className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950"><strong>Operational hold active.</strong> This hold is separate from Monthly payment coverage and security suspension; resuming it cannot clear either restriction.</p>}
      {detail.access?.restriction_codes && detail.access.restriction_codes.length > 1 && <ul aria-label="All current access restrictions" className="list-disc space-y-1 pl-5 text-xs text-brand-muted">{detail.access.restriction_codes.map(code => <li key={code}>{readable(code)}</li>)}</ul>}
      {monthly ? <>
        <dl className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
          {fact('Billing status', status?.state_label || 'Not available')}
          {fact('Due now', billingMoney(status?.due_today_minor, currency))}
          {fact('Verified collected', billingMoney(status?.collected_minor, currency))}
          {fact('Upcoming', billingMoney(status?.upcoming_minor, currency))}
          {sub?.status === 'trialing' ? fact('Trial ends', billingDate(sub.trial_ends_at, timezone)) : fact('Paid through', billingDate(status?.paid_through_at, timezone))}
          {fact('Next payment due', billingDate(status?.next_payment_due_at, timezone))}
          {fact('Pending verification', detail.pending_verification_payments)}
          {fact('Lifecycle', readable(sub?.status))}
        </dl>
        {status?.current_invoice && <p className="text-sm text-brand-slate">Current invoice {status.current_invoice.invoice_number}: {billingMoney(status.current_invoice.outstanding_minor, currency)} outstanding. Due {billingDate(status.current_invoice.due_at, timezone)}.</p>}
        {restricted && <p className="text-xs text-brand-muted">The owner can review the invoice and submit payment proof in Settings → OrderPilot Billing. Access changes only after the backend verifies eligible payment.</p>}
        <div><h3 className="text-sm font-semibold text-brand-navy">Recent invoices & payment claims</h3>
          {(invoices.isLoading || payments.isLoading) && <p className="text-sm text-brand-muted">Loading Monthly history…</p>}
          {(invoices.isError || payments.isError) && <p role="alert" className="text-sm text-rose-700">Monthly history unavailable. Open Monthly Finance for details.</p>}
          <ul className="mt-2 space-y-1 text-sm text-brand-slate">{invoices.data?.data.slice(0, 3).map(row => <li key={row.id}>Invoice {row.invoice_number} · {readable(row.invoice_status)} / {readable(row.collection_status)} · {billingMoney(row.outstanding_minor, row.currency)} due</li>)}{payments.data?.data.slice(0, 3).map(row => <li key={row.id}>Payment {readable(row.status)} · {billingMoney(row.amount_minor, row.currency)}</li>)}</ul>
          {!invoices.isLoading && !invoices.data?.data.length && !payments.data?.data.length && <p className="text-sm text-brand-muted">No Monthly financial records yet.</p>}
        </div>
      </> : ppo ? <>
        <dl className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
          {fact('PPO billing', readable(commercial?.billing_status))}
          {fact('Estimated fees this week', commercial?.overview.current_week?.estimated_fee ? billingMoney(commercial.overview.current_week.estimated_fee.minor, commercial.overview.current_week.estimated_fee.currency) : 'Not available')}
          {fact('Finalized due', commercial?.overview.receivables ? billingMoney(commercial.overview.receivables.amount_due.minor, commercial.overview.receivables.amount_due.currency) : 'Not available')}
          {fact('Overdue', commercial?.overview.receivables ? billingMoney(commercial.overview.receivables.overdue.minor, commercial.overview.receivables.overdue.currency) : 'Not available')}
          {fact('Latest finalized statement', latestStatement ? `${latestStatement.statement_number} · ${billingMoney(latestStatement.outstanding.minor, latestStatement.currency)} due` : 'None in recent statements')}
          {fact('Next outstanding due', billingDate(commercial?.overview.receivables?.next_due_at, timezone))}
        </dl>
        {(statements.isLoading || collections.isLoading) && <p className="text-sm text-brand-muted">Loading PPO history…</p>}
        {(statements.isError || collections.isError) && <p role="alert" className="text-sm text-rose-700">PPO history unavailable. Open PPO Finance for details.</p>}
        <ul className="space-y-1 text-sm text-brand-slate">{statements.data?.data.slice(0, 3).map(row => <li key={row.id}>Statement {row.statement_number} · {readable(row.collection_status)} · {billingMoney(row.outstanding.minor, row.currency)} due</li>)}{collections.data?.data.slice(0, 3).map(row => <li key={row.id}>Collection {readable(row.status)} · {billingMoney(row.amount.minor, row.currency)}</li>)}</ul>
      </> : <p className="text-sm text-brand-muted">Financial status needs review before management actions are available.</p>}
      {(monthly || ppo) && <Link className="inline-block text-sm font-semibold text-brand-primary underline-offset-2 hover:underline" to={financeUrl}>Open {monthly ? 'Monthly' : 'PPO'} Finance</Link>}
      {ppo && detail.outstanding_balances.length > 0 && <p className="text-xs text-brand-muted">Historical Monthly debt: {detail.outstanding_balances.map(row => billingMoney(row.outstanding_minor, row.currency)).join(', ')}. <Link className="font-semibold text-brand-primary hover:underline" to={`/admin/finance?section=monthly&sub_tab=restaurants&sub_business_id=${encodeURIComponent(id)}`}>Review Monthly invoices</Link>.</p>}
      {monthly && commercial?.overview.receivables && commercial.overview.receivables.amount_due.minor > 0 && <p className="text-xs text-brand-muted">Historical PPO statements still due: {billingMoney(commercial.overview.receivables.amount_due.minor, commercial.overview.receivables.amount_due.currency)}. <Link className="font-semibold text-brand-primary hover:underline" to={`/admin/finance?section=restaurants&business_id=${encodeURIComponent(id)}&detail_tab=bills`}>Review PPO statements</Link>.</p>}
    </section>

    <section className="rounded-2xl border border-brand-border/80 bg-white p-5 shadow-xs space-y-3" aria-labelledby="manage-title">
      <div><h2 id="manage-title" className="text-base font-bold text-brand-navy">Manage business billing</h2><p className="text-xs text-brand-muted">Changes require a server preview, a reason and confirmation.</p></div>
      <div className="flex flex-wrap gap-2">
        {monthly && <>
          {sub?.status === 'trialing' && <button type="button" className="rounded-lg border border-brand-primary px-3 py-2 text-sm font-semibold text-brand-primary" onClick={onTrial}>Extend trial</button>}
          {sub && !['cancelled', 'expired'].includes(sub.status) && <button type="button" className="rounded-lg border border-brand-primary px-3 py-2 text-sm font-semibold text-brand-primary" onClick={onPlan}>Change Monthly plan</button>}
          <button type="button" className="rounded-lg bg-brand-primary px-3 py-2 text-sm font-semibold text-white" onClick={onSwitch}>Switch to PPO</button>
        </>}
        {ppo && <>
          <Link className="rounded-lg border border-brand-primary px-3 py-2 text-sm font-semibold text-brand-primary" to={`/admin/finance?section=restaurants&business_id=${encodeURIComponent(id)}&detail_tab=settings`}>Manage commission</Link>
          <Link className="rounded-lg border border-brand-primary px-3 py-2 text-sm font-semibold text-brand-primary" to={`/admin/finance?section=restaurants&business_id=${encodeURIComponent(id)}&detail_tab=bills`}>View weekly statements</Link>
          <button type="button" className="rounded-lg bg-brand-primary px-3 py-2 text-sm font-semibold text-white" onClick={onSwitch}>Switch to Monthly</button>
        </>}
        {(monthly || ppo) && <button type="button" className="rounded-lg border border-amber-500 px-3 py-2 text-sm font-semibold text-amber-800" onClick={onHold}>{detail.operational_hold ? 'Resume operations' : 'Pause operations'}</button>}
        {!monthly && !ppo && <p className="text-sm text-amber-800">Assign and review an effective billing contract before taking action.</p>}
      </div>
      <p className="text-xs text-brand-muted">Security suspension is managed separately in the business header. Financial payment restrictions cannot be removed by changing a display status.</p>
    </section>

    <section className="rounded-2xl border border-brand-border/80 bg-white p-5 shadow-xs space-y-3" aria-labelledby="history-title">
      <div className="flex flex-wrap items-center justify-between gap-2"><h2 id="history-title" className="text-base font-bold text-brand-navy">Financial & contract history</h2>{(monthly || ppo) && <Link to={financeUrl} className="text-sm font-semibold text-brand-primary hover:underline">Open in Finance</Link>}</div>
      {audit.isLoading && <p className="text-sm text-brand-muted">Loading billing activity…</p>}
      {audit.isError && <p role="alert" className="text-sm text-rose-700">Commercial audit is unavailable. Subscription events shown below may be incomplete.</p>}
      {activity.length ? <ol className="space-y-2 text-sm">{activity.map(row => <li key={`${row.source}-${row.id}`} className="rounded-lg border border-brand-border/70 p-3"><span className="font-semibold text-brand-navy">{readable(row.action)}</span><span className="ml-2 text-brand-muted">{row.source} · {billingDate(row.created_at, timezone)} · Actor: {row.actor}</span>{row.reason && <p className="mt-1 text-brand-slate">Reason: {row.reason}</p>}</li>)}</ol> : !audit.isLoading && <p className="text-sm text-brand-muted">No recent billing activity recorded. Historical invoices and statements remain available in Finance.</p>}
    </section>
  </div>;
}
