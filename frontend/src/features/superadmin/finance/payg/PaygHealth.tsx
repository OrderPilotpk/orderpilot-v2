import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { RefreshCw } from 'lucide-react';
import { Button } from '../../../../components/ui/button';
import { formatPkrMinor } from '../../../settings/api/walletBillingApi';
import { formatInZone } from '../../../../lib/billingDisplay';
import { prepaidAdminApi, type PaygCohort } from '../../api/prepaidAdminApi';
import { ANOMALIES, type Tone } from './paygDisplay';
import { ErrorBox, LoadingBlock, Pill, SectionCard, Stat } from './paygUi';

export type PaygTarget = { tab: 'restaurants'; cohort: PaygCohort } | { tab: 'incidents' } | { tab: 'pricing' };

/**
 * Phase 9 — PAYG health: one overview of the pay-as-you-go cohort. Every number is counted by the server from the wallet rows,
 * the immutable ledger, the top-up claims and the incident table; this screen adds nothing up itself. Each figure links to the
 * list it counts, so a number can always be traced to restaurants.
 */
export function PaygHealth({ onOpen }: { onOpen: (target: PaygTarget) => void }) {
  const overview = useQuery({ queryKey: ['payg-overview'], queryFn: prepaidAdminApi.overview });

  if (overview.isLoading) return <LoadingBlock label="Loading PAYG overview…" />;
  if (overview.isError || !overview.data) return <ErrorBox message="The PAYG overview could not be loaded." onRetry={() => overview.refetch()} />;
  const o = overview.data;
  const link = (label: string, cohort: PaygCohort) => (
    <button type="button" className="whitespace-nowrap text-xs font-medium text-emerald-700 hover:underline" onClick={() => onOpen({ tab: 'restaurants', cohort })} aria-label={`Show restaurants: ${label}`}>
      Show restaurants
    </button>
  );
  const lifecycleText = !o.lifecycle.tracking
    ? 'The commercial access lifecycle is off: no grace or pause is recorded or applied, and no negative-wallet incident is raised.'
    : o.lifecycle.enforcing
      ? 'The commercial access lifecycle is enforced: grace and pause restrict new public orders.'
      : `The commercial access lifecycle is in "${o.lifecycle.mode}" mode: states and incidents are recorded, nothing is restricted${o.lifecycle.grace_configured ? '' : ' (no grace length is configured)'}.`;
  const anomalyRows = ([
    ['ledger_mismatch', o.anomalies.ledger_mismatch, 'mismatch'], ['negative_balance', o.anomalies.negative_balance, 'negative'],
    ['pricing_unavailable', o.anomalies.pricing_unavailable, 'pricing_unavailable'], ['no_stored_pricing', o.anomalies.no_stored_pricing, 'no_stored_pricing'], ['suspended_but_funded', o.anomalies.suspended_but_funded, null],
  ] as const);

  return (
    <div className="space-y-5" data-testid="payg-health">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-700" role="note" data-testid="lifecycle-note">{lifecycleText}</p>
        <div className="flex items-center gap-2">
          <span className="text-xs text-slate-500" data-testid="generated-at">As of {formatInZone(o.generated_at, 'UTC')}</span>
          <Button variant="outline" size="sm" onClick={() => overview.refetch()} disabled={overview.isFetching} aria-label="Refresh PAYG overview">
            <RefreshCw className={`mr-2 h-4 w-4 ${overview.isFetching ? 'animate-spin' : ''}`} aria-hidden="true" /> Refresh
          </Button>
        </div>
      </div>

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <Stat label="PAYG restaurants" value={o.cohorts.payg_total} testId="kpi-payg-total" hint={`${o.cohorts.legacy_weekly} on legacy weekly billing (not counted here)`} action={link('all', 'all')} />
        <Stat label="In free trial" value={o.cohorts.trial_active} testId="kpi-trial" tone="neutral" action={link('in free trial', 'trial')} />
        <Stat label="Trial ended" value={o.cohorts.trial_ended} testId="kpi-post-trial" hint={o.cohorts.no_trial_dates > 0 ? `${o.cohorts.no_trial_dates} without trial dates` : undefined} action={link('trial ended', 'post_trial')} />
        <Stat label="No funds after trial" value={o.cohorts.no_available_after_trial} testId="kpi-no-available" tone={o.cohorts.no_available_after_trial > 0 ? 'warn' : 'neutral'} hint="Available funds at or below zero" action={link('no funds after trial', 'no_available')} />
      </div>

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <SectionCard title="Wallet health" description="From wallet balances; held funds are not spendable." testId="wallet-health">
          <dl className="grid grid-cols-2 gap-3 text-sm">
            <div><dt className="text-xs text-slate-500">Wallets below zero</dt><dd className="text-xl font-bold text-slate-900" data-testid="kpi-negative-count">{o.wallet_health.negative_count}</dd></div>
            <div><dt className="text-xs text-slate-500">Total below zero</dt><dd className="text-xl font-bold text-rose-700" data-testid="kpi-negative-total">{formatPkrMinor(o.wallet_health.negative_total_minor)}</dd></div>
            <div><dt className="text-xs text-slate-500">Top-ups awaiting verification</dt><dd className="text-xl font-bold text-slate-900" data-testid="kpi-pending-topups">{o.topups_pending.count}</dd></div>
            <div><dt className="text-xs text-slate-500">Amount awaiting verification</dt><dd className="text-xl font-bold text-slate-900" data-testid="kpi-pending-amount">{formatPkrMinor(o.topups_pending.total_minor)}</dd></div>
          </dl>
          <div className="mt-3 flex flex-wrap items-center gap-3 text-xs">
            {link('negative balance', 'negative')}
            <Link to="/admin/finance?section=wallet-topups" className="font-medium text-emerald-700 hover:underline">Review top-ups</Link>
            {o.topups_pending.oldest_submitted_at && <span className="text-slate-500" data-testid="oldest-pending">Oldest claim: {formatInZone(o.topups_pending.oldest_submitted_at, 'UTC')}</span>}
          </div>
        </SectionCard>

        <SectionCard title="Commercial access" description="As last recorded by the lifecycle; the live decision can be newer." testId="access-states">
          <ul className="grid grid-cols-2 gap-3 text-sm">
            {([['Healthy', o.access_states_recorded.healthy, 'ok', null], ['Grace', o.access_states_recorded.grace, 'warn', 'grace'], ['Paused', o.access_states_recorded.paused, 'danger', 'paused'], ['Not tracked', o.access_states_recorded.not_tracked, 'neutral', null]] as const).map(([label, count, tone, cohort]) => (
              <li key={label} className="flex flex-wrap items-center justify-between gap-x-2 gap-y-1 rounded-lg border border-slate-100 px-3 py-2">
                <span className="flex items-center gap-2"><Pill tone={tone as Tone}>{label}</Pill></span>
                <span className="flex items-center gap-2"><strong data-testid={`access-${label.toLowerCase().replace(' ', '-')}`}>{count}</strong>{cohort && count > 0 ? link(label, cohort as PaygCohort) : null}</span>
              </li>
            ))}
          </ul>
        </SectionCard>
      </div>

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <SectionCard title="Finance incidents" description="Negative-wallet incidents. Only a cleared incident can be resolved." testId="incident-summary"
          action={<Button variant="outline" size="sm" onClick={() => onOpen({ tab: 'incidents' })}>Open incident queue</Button>}>
          <dl className="grid grid-cols-2 gap-2 text-center text-sm sm:grid-cols-4">
            {([['Open', o.incidents.open, 'danger'], ['Acknowledged', o.incidents.acknowledged, 'warn'], ['Cleared', o.incidents.cleared_unresolved, 'info'], ['Resolved', o.incidents.resolved, 'ok']] as const).map(([label, count, tone]) => (
              <div key={label} className="rounded-lg border border-slate-100 p-2"><dt><Pill tone={tone as Tone}>{label}</Pill></dt><dd className="mt-1 text-xl font-bold text-slate-900" data-testid={`incidents-${label.toLowerCase()}`}>{count}</dd></div>
            ))}
          </dl>
          <p className="mt-2 text-xs text-slate-500" data-testid="incidents-outstanding">{o.incidents.outstanding} outstanding (wallet still negative).</p>
        </SectionCard>

        <SectionCard title="Anomalies" description="Differences are shown here, never hidden. Each links to the restaurants affected." testId="anomalies">
          <ul className="space-y-2">
            {anomalyRows.map(([key, count, cohort]) => (
              <li key={key} className="border-b border-slate-100 pb-2 text-sm last:border-0" data-testid={`anomaly-${key}`} data-count={count}>
                <div className="flex items-center justify-between gap-2"><Pill tone={count > 0 ? ANOMALIES[key].tone : 'neutral'}>{ANOMALIES[key].label}</Pill><span className="flex items-center gap-3"><strong>{count}</strong>{count > 0 && cohort ? link(ANOMALIES[key].label, cohort as PaygCohort) : null}</span></div>
                <p className="mt-1 text-xs text-slate-500">{ANOMALIES[key].explain}</p>
              </li>
            ))}
            <li className="border-b border-slate-100 pb-2 text-sm" data-testid="anomaly-ledger_mismatch_deleted" data-count={o.anomalies.ledger_mismatch_deleted}>
              <div className="flex items-center justify-between gap-2"><Pill tone={o.anomalies.ledger_mismatch_deleted > 0 ? 'warn' : 'neutral'}>Deleted restaurants</Pill><strong>{o.anomalies.ledger_mismatch_deleted}</strong></div>
              <p className="mt-1 text-xs text-slate-500">Ledger mismatch on deleted restaurants; not in the list above.</p>
            </li>
            <li className="text-sm" data-testid="anomaly-expired_addons" data-count={o.anomalies.expired_addons}>
              <div className="flex items-center justify-between gap-2"><Pill tone="neutral">Expired add-ons</Pill><strong>{o.anomalies.expired_addons}</strong></div>
              <p className="mt-1 text-xs text-slate-500">Bought an add-on, none active now.</p>
            </li>
          </ul>
        </SectionCard>
      </div>

      <p className="text-xs text-slate-500">
        Revenue, commissions earned and wallet totals are on the <Link to="/admin/finance?section=overview" className="font-medium text-emerald-700 hover:underline">Finance Overview</Link>; top-ups are never revenue.
        Policies and flags are on <button type="button" className="font-medium text-emerald-700 hover:underline" onClick={() => onOpen({ tab: 'pricing' })}>Pricing &amp; Features</button>.
      </p>
    </div>
  );
}
