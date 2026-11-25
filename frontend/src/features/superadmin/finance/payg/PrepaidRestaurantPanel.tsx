import { useQuery } from '@tanstack/react-query';
import { formatInZone } from '../../../../lib/billingDisplay';
import { formatPkrMinor } from '../../../settings/api/walletBillingApi';
import { prepaidAdminApi } from '../../api/prepaidAdminApi';
import {
  ENTITLEMENT_LABEL, accessText, causeLabel, incidentStatusInfo, ownerLabel, shownDecimal, termsSourceLabel, termsText, termsWindow,
} from './paygDisplay';
import { Empty, ErrorBox, LoadingBlock, Pager, Pill, SectionCard } from './paygUi';
import { useState } from 'react';

const Row = ({ label, value, testId, strong }: { label: string; value: string; testId?: string; strong?: boolean }) => (
  <div className="flex items-baseline justify-between gap-3 border-b border-line py-1.5 text-sm"><dt className="text-ink-muted">{label}</dt><dd className={`tabular-nums ${strong ? 'font-bold' : 'font-medium'} text-ink`} data-testid={testId}>{value}</dd></div>
);

/** A PAYG restaurant's wallet, how the balance is made up from the ledger, and its top-up claims. Reads only; a restaurant that is not on pay-as-you-go gets nothing here. */
export function WalletPositionSection({ businessId }: { businessId: string }) {
  const q = useQuery({ queryKey: ['payg-detail', businessId], queryFn: () => prepaidAdminApi.detail(businessId) });
  if (q.isLoading) return <LoadingBlock label="Loading wallet…" />;
  if (q.isError || !q.data) return <ErrorBox message="The wallet details could not be loaded." onRetry={() => q.refetch()} />;
  const d = q.data;
  if (!d.is_prepaid) return <Empty testId="not-payg">This restaurant is not on pay-as-you-go and has no wallet.</Empty>;
  const b = d.ledger.breakdown;
  const issues = d.ledger.integrity.issues;
  return (
    <div className="space-y-4" data-testid="ledger-section">
      {!d.ledger.matches_wallet && (
        <div role="alert" className="rounded-lg border border-danger/30 bg-danger-soft p-3 text-sm text-danger" data-testid="mismatch-alert">
          <strong>The wallet disagrees with its ledger.</strong> Stored balance {formatPkrMinor(d.wallet.balance_minor)}, ledger {formatPkrMinor(d.ledger.derived_balance_minor)}; held {formatPkrMinor(d.wallet.reserved_minor)}, ledger {formatPkrMinor(d.ledger.derived_reserved_minor)}.
          The ledger is the record. Do not correct the wallet by hand; investigate first.
          {issues.length > 0 && <ul className="mt-1 list-disc pl-5 text-xs">{issues.map((i) => <li key={i}>{i}</li>)}</ul>}
        </div>
      )}
      <SectionCard title="Wallet" description={`As of ${formatInZone(d.generated_at, 'UTC')}. Verified balance is what has been credited and not yet charged; held funds are not spendable.`} testId="wallet-card">
        <dl>
          <Row label="Verified balance" value={formatPkrMinor(d.wallet.balance_minor)} testId="wallet-balance" />
          <Row label="Held for orders in progress" value={formatPkrMinor(d.wallet.reserved_minor)} testId="wallet-reserved" />
          <Row label="Available funds" value={formatPkrMinor(d.wallet.available_minor)} testId="wallet-available" strong />
          <Row label="Active holds" value={`${d.ledger.active_holds.count} (${formatPkrMinor(d.ledger.active_holds.total_minor)})`} testId="wallet-holds" />
        </dl>
      </SectionCard>
      <SectionCard title="How the balance is made up" description={`From ${d.ledger.entries} immutable ledger entries. Top-ups are not revenue; commission is.`} testId="breakdown-card">
        <dl>
          <Row label="Verified top-ups credited" value={formatPkrMinor(b.topup_credits_minor)} testId="bk-credits" />
          <Row label="Top-ups reversed" value={formatPkrMinor(-b.topup_reversals_minor)} testId="bk-reversals" />
          <Row label="Commission charged" value={formatPkrMinor(-b.commission_debits_minor)} testId="bk-commission" />
          <Row label="Commission refunded" value={formatPkrMinor(b.commission_refunds_minor)} testId="bk-commission-refunds" />
          <Row label="Add-ons charged" value={formatPkrMinor(-b.addon_debits_minor)} testId="bk-addons" />
          <Row label="Add-ons refunded" value={formatPkrMinor(b.addon_refunds_minor)} testId="bk-addon-refunds" />
          <Row label="Ledger balance" value={formatPkrMinor(d.ledger.derived_balance_minor)} testId="bk-total" strong />
        </dl>
      </SectionCard>
      <SectionCard title="Top-up claims" testId="topups-card">
        <dl>
          <Row label="Awaiting verification" value={`${d.topups.pending.count} (${formatPkrMinor(d.topups.pending.total_minor)})`} testId="tu-pending" />
          <Row label="Verified" value={`${d.topups.verified.count} (${formatPkrMinor(d.topups.verified.total_minor)})`} testId="tu-verified" />
          <Row label="Rejected" value={`${d.topups.rejected.count} (${formatPkrMinor(d.topups.rejected.total_minor)})`} />
          <Row label="Reversed" value={`${d.topups.reversed.count} (${formatPkrMinor(d.topups.reversed.total_minor)})`} />
        </dl>
        <p className="mt-2 text-xs text-ink-muted">Approve, reject or reverse a claim in Finance → Wallets & Top-ups. Nothing is changed from this page.</p>
      </SectionCard>
    </div>
  );
}

/** The commission terms in force (and after the trial), with where they come from and when they apply. Values are the server's, never recomputed. */
export function CommissionTermsCard({ businessId }: { businessId: string }) {
  const q = useQuery({ queryKey: ['payg-detail', businessId], queryFn: () => prepaidAdminApi.detail(businessId) });
  if (q.isLoading) return <LoadingBlock label="Loading pricing…" />;
  if (q.isError || !q.data) return <ErrorBox message="The pricing terms could not be loaded." onRetry={() => q.refetch()} />;
  const d = q.data;
  return (
    <div data-testid="terms-wrap">
      <SectionCard title="Commission terms" testId="terms-card">
        <dl>
          <Row label="Now" value={termsText(d.commission.current)} testId="terms-current" />
          {d.commission.current && <Row label="Now: source" value={`${termsSourceLabel(d.commission.current.source)}, ${termsWindow(d.commission.current)}`} testId="terms-current-source" />}
          {d.trial.state === 'active' && <Row label="After the trial" value={termsText(d.commission.after_trial)} testId="terms-after" />}
          {d.commission.current?.channels_sentence && <Row label="Now: charged on" value={d.commission.current.channels_sentence} testId="terms-current-channels" />}
          {d.commission.current?.discount_basis_sentence && <Row label="Now: calculated" value={d.commission.current.discount_basis_sentence} testId="terms-current-discount-basis" />}
          {d.trial.state === 'active' && d.commission.after_trial?.channels_sentence && <Row label="After: charged on" value={d.commission.after_trial.channels_sentence} testId="terms-after-channels" />}
          {d.trial.state === 'active' && d.commission.after_trial?.discount_basis_sentence && <Row label="After: calculated" value={d.commission.after_trial.discount_basis_sentence} testId="terms-after-discount-basis" />}
          {d.trial.state === 'active' && d.commission.after_trial && <Row label="After: source" value={`${termsSourceLabel(d.commission.after_trial.source)}, ${termsWindow(d.commission.after_trial)}`} testId="terms-after-source" />}
        </dl>
        <p className="mt-2 text-xs text-ink-muted" data-testid="pricing-state">
          {!d.pricing.effective ? 'The price for new orders cannot be determined: the platform terms cannot be resolved.'
            : d.pricing.stored_version_in_force ? 'A pricing version is stored and in force.'
              : `No pricing version is stored yet. The platform terms (${(d.pricing.effective.rate_basis_points / 100).toFixed(2)}%) will be stored at the first order; nothing is missing.`}
        </p>
      </SectionCard>
    </div>
  );
}

export function AccessSection({ businessId }: { businessId: string }) {
  const q = useQuery({ queryKey: ['payg-access', businessId], queryFn: () => prepaidAdminApi.accessLifecycle(businessId) });
  if (q.isLoading) return <LoadingBlock label="Loading commercial access…" />;
  if (q.isError || !q.data) return <ErrorBox message="Commercial access could not be loaded." onRetry={() => q.refetch()} />;
  const v = q.data;
  const access = accessText(v.commercial_access);
  return (
    <div className="space-y-4" data-testid="access-section">
      <SectionCard title="Commercial access" testId="access-card">
        <div className="flex flex-wrap items-center gap-2"><Pill tone={access.tone}>{access.label}</Pill><span className="text-xs text-ink-muted">Policy: {v.policy.mode}{v.policy.enforcing ? ' (enforced)' : ''}</span></div>
        {access.note && <p className="mt-1 text-xs text-ink-muted">{access.note}</p>}
        <p className="mt-1 text-xs text-ink-muted" data-testid="grace-config">{v.policy.grace_hours === null ? 'No grace length is configured.' : `Grace length: ${v.policy.grace_hours} hours.`}</p>
        {v.commercial_access.grace_ends_at && <p className="text-xs text-ink-muted">Grace ends {formatInZone(v.commercial_access.grace_ends_at, 'UTC')}.</p>}
      </SectionCard>
      <SectionCard title="Finance incidents" testId="incidents-card">
        {v.finance_incidents.length === 0 ? <Empty testId="no-incidents">No finance incident for this restaurant.</Empty> : (
          <ul className="space-y-2">{v.finance_incidents.map((i) => (
            <li key={i.id} className="rounded-lg border border-line p-2 text-xs" data-testid="restaurant-incident">
              <Pill tone={incidentStatusInfo(i.status).tone}>{incidentStatusInfo(i.status).label}</Pill>{' '}
              Opened {formatInZone(i.opened_at, 'UTC')} at {formatPkrMinor(i.opening_balance_minor)} · {causeLabel(i.opening_cause, i.opening_wallet_transaction_id)}
              {i.acknowledgement_note && <div className="text-ink-muted">Acknowledged: {i.acknowledgement_note}</div>}
              {i.resolution_reason && <div className="text-ink-muted">Resolved: {i.resolution_reason}</div>}
            </li>
          ))}</ul>
        )}
        <p className="mt-2 text-xs text-ink-muted">Acknowledge or resolve in Finance → Restaurants → Incident history.</p>
      </SectionCard>
      <SectionCard title="State changes" description="Every recorded transition, oldest first." testId="transitions-card">
        {v.transitions.length === 0 ? <Empty testId="no-transitions">No state change has been recorded.</Empty> : (
          <ol className="space-y-1 text-xs">{v.transitions.map((t) => (
            <li key={t.sequence} data-testid="transition">#{t.sequence} {t.from_state} → {t.to_state} · {t.reason_code} · {formatInZone(t.occurred_at, 'UTC')} · available {formatPkrMinor(t.available_minor)}</li>
          ))}</ol>
        )}
      </SectionCard>
    </div>
  );
}

export function FeaturesSection({ businessId }: { businessId: string }) {
  const q = useQuery({ queryKey: ['payg-entitlements', businessId], queryFn: () => prepaidAdminApi.entitlements(businessId) });
  if (q.isLoading) return <LoadingBlock label="Loading features…" />;
  if (q.isError || !q.data) return <ErrorBox message="Features could not be loaded." onRetry={() => q.refetch()} />;
  const v = q.data;
  return (
    <div className="space-y-4" data-testid="features-section">
      <SectionCard title="Feature access" description="Why each feature is or is not available." testId="entitlements-card">
        <ul className="divide-y divide-line">{v.features.map((f) => {
          const label = ENTITLEMENT_LABEL[f.state] ?? { label: f.state, tone: 'neutral' as const };
          return (
            <li key={f.feature} className="flex items-center justify-between py-1.5 text-sm" data-testid="entitlement" data-state={f.state}>
              <span>{f.name}</span><span className="flex items-center gap-2">{f.ends_at && <span className="text-xs text-ink-muted">until {formatInZone(f.ends_at, 'UTC')}</span>}<Pill tone={label.tone}>{label.label}</Pill></span>
            </li>
          );
        })}</ul>
      </SectionCard>
      <SectionCard title="Add-on periods bought" description="Each was charged from the wallet at the catalog price in force." testId="periods-card">
        {v.addon_periods.length === 0 ? <Empty testId="no-periods">No add-on has been bought.</Empty> : (
          <ul className="space-y-1 text-xs">{v.addon_periods.map((p) => <li key={p.id} data-testid="period">{p.sku} · {formatPkrMinor(p.amount_minor)} · {formatInZone(p.period_starts_at, 'UTC')} → {formatInZone(p.period_ends_at, 'UTC')}</li>)}</ul>
        )}
      </SectionCard>
    </div>
  );
}

export function WhatsAppSection({ businessId }: { businessId: string }) {
  const q = useQuery({ queryKey: ['payg-whatsapp', businessId], queryFn: () => prepaidAdminApi.whatsappUsage(businessId) });
  if (q.isLoading) return <LoadingBlock label="Loading WhatsApp usage…" />;
  if (q.isError || !q.data) return <ErrorBox message="WhatsApp usage could not be loaded." onRetry={() => q.refetch()} />;
  const v = q.data;
  const u = v.usage;
  const unknownOwner = u.unknown_owner_billable_messages + u.unknown_owner_undetermined_messages;
  return (
    <div className="space-y-4" data-testid="whatsapp-section">
      <p className="rounded-lg border border-warning/30 bg-warning-soft px-3 py-2 text-xs text-warning" role="note" data-testid="estimate-note">
        Estimate only, from OrderPilot's rate card. Not verified against any Meta invoice. Period {formatInZone(v.period.start, 'UTC')} → {formatInZone(v.period.end, 'UTC')} (server calendar month).
      </p>
      {unknownOwner > 0 && <p role="alert" className="rounded-lg border border-danger/30 bg-danger-soft px-3 py-2 text-xs text-danger" data-testid="unknown-owner">{unknownOwner} message(s) have no confirmed Meta billing owner, so their cost is not attributed to anyone.</p>}
      <SectionCard title="Estimated cost borne by OrderPilot" testId="wa-cost-card">
        <dl>
          <Row label="Estimated (PKR)" value={`${shownDecimal(u.orderpilot_borne.estimated_pkr)} · estimate`} testId="wa-estimate" strong />
          <Row label="Billable messages" value={String(u.orderpilot_borne.billable_messages)} />
          <Row label="Priced / unpriced" value={`${u.orderpilot_borne.priced_messages} / ${u.orderpilot_borne.unpriced_messages}`} />
          <Row label="Evidence" value={u.orderpilot_borne.complete ? 'Complete' : 'Incomplete: the estimate may be low'} testId="wa-complete" />
        </dl>
        <p className="mt-2 text-xs text-ink-muted" data-testid="invoice-state">Invoice: not verified.</p>
      </SectionCard>
      <SectionCard title="Numbers" testId="wa-numbers-card">
        {u.numbers.length === 0 ? <Empty testId="wa-none">No WhatsApp number recorded usage this month.</Empty> : (
          <ul className="space-y-2 text-xs">{u.numbers.map((n) => (
            <li key={n.phone_number_id} className="rounded-lg border border-line p-2" data-testid="wa-number">
              <div className="font-mono">{n.phone_number_id}</div>
              <div>Delivered {n.delivered} · free {n.free} · billable {n.billable} · unknown pricing {n.unknown_pricing}</div>
              <div>Recorded billing owner: {n.owners_seen.length === 0 ? 'none seen' : n.owners_seen.map(ownerLabel).join(', ')}</div>
              <div className="text-ink-muted">Recorded by a SuperAdmin; not independently verified with Meta.</div>
            </li>
          ))}</ul>
        )}
      </SectionCard>
    </div>
  );
}

export function ContributionSection({ businessId }: { businessId: string }) {
  const q = useQuery({ queryKey: ['payg-contribution', businessId], queryFn: () => prepaidAdminApi.contribution(businessId) });
  if (q.isLoading) return <LoadingBlock label="Loading contribution…" />;
  if (q.isError || !q.data) return <ErrorBox message="Contribution could not be loaded." onRetry={() => q.refetch()} />;
  const r = q.data.restaurant;
  if (!r) return <Empty testId="no-contribution">No contribution figures for this restaurant.</Empty>;
  const money = (m: { formatted: string | null }) => m.formatted ?? 'Not available';
  return (
    <div className="space-y-4" data-testid="contribution-section">
      <SectionCard title="Contribution" description="Commission earned minus estimated costs. Top-ups are never revenue." testId="contribution-card">
        <dl>
          <Row label="Net commission" value={money(r.commission.payg.net)} testId="ct-net" />
          <Row label="Estimated AI cost" value={`${money(r.ai_cost.estimated)} (estimate)`} />
          <Row label="Estimated Meta cost borne" value={`${money(r.meta_cost.orderpilot_borne_estimated)} (estimate)`} />
          <Row label="Contribution after AI and Meta" value={r.contribution_after_ai_and_meta.excluded ? `Excluded: ${r.contribution_after_ai_and_meta.exclusion_reason ?? 'unresolved costs'}` : money(r.contribution_after_ai_and_meta)} testId="ct-after" strong />
          <Row label="Top-ups received (not revenue)" value={money(r.wallet_topups_received)} />
        </dl>
      </SectionCard>
    </div>
  );
}

export function HistorySection({ businessId }: { businessId: string }) {
  const [page, setPage] = useState(1);
  const q = useQuery({ queryKey: ['payg-audit', businessId, page], queryFn: () => prepaidAdminApi.audit(businessId, page), placeholderData: (p) => p });
  if (q.isLoading) return <LoadingBlock label="Loading history…" />;
  if (q.isError || !q.data) return <ErrorBox message="History could not be loaded." onRetry={() => q.refetch()} />;
  const rows = q.data.data;
  return (
    <div className="space-y-3" data-testid="history-section">
      {rows.length === 0 ? <Empty testId="no-history">No audited billing action yet.</Empty> : (
        <ul className="space-y-2">{rows.map((a) => (
          <li key={a.id} className="rounded-lg border border-line p-2 text-xs" data-testid="audit-row">
            <div className="font-semibold text-ink">{a.action.replace(/[._]/g, ' ')}</div>
            <div className="text-ink-muted">{formatInZone(a.created_at, 'UTC')} · {a.actor?.name ?? 'System'}</div>
            {a.reason && <div className="text-ink">{a.reason}</div>}
          </li>
        ))}</ul>
      )}
      {q.data.meta && <Pager meta={{ current_page: q.data.meta.current_page, last_page: q.data.meta.last_page, total: q.data.meta.total }} onPage={setPage} label="History pages" />}
    </div>
  );
}

