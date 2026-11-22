import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Link, useSearchParams } from 'react-router-dom';
import { formatInZone } from '../../../lib/billingDisplay';
import { formatPkrMinor } from '../../settings/api/walletBillingApi';
import { commercialBillingAdminApi } from '../api/commercialBillingAdminApi';
import { prepaidAdminApi } from '../api/prepaidAdminApi';
import { FinanceSectionHeader } from './FinanceSectionHeader';
import { restaurantProfilePath } from './financeRoutes';
import { Empty, ErrorBox, LoadingBlock, Pager, Pill, SectionCard } from './payg/paygUi';
import { TopUpRestaurantPicker } from './TopUpRestaurantPicker';
import { signedPkr, transactionInfo } from './transactionDisplay';

/**
 * Transactions & Audit. The server has no platform-wide ledger, so this page never invents one: wallet transactions and audit history are
 * read one restaurant at a time (server-paginated), and without a restaurant only the platform-level audit that exists is shown.
 */
export function FinanceTransactions() {
  const [params, setParams] = useSearchParams();
  const businessId = params.get('business_id') || undefined;
  const setBusiness = (id: string | undefined) => {
    const next = new URLSearchParams(params);
    if (id) next.set('business_id', id); else next.delete('business_id');
    setParams(next);
  };
  const business = useQuery({
    queryKey: ['admin-commercial-business', businessId],
    queryFn: () => commercialBillingAdminApi.business(businessId!),
    enabled: !!businessId,
  });

  return (
    <div className="space-y-5" data-testid="finance-transactions">
      <FinanceSectionHeader
        title="Transactions & Audit"
        purpose="Trace where a restaurant's money went and who changed what. Choose a restaurant to see its wallet ledger and audit history."
        actions={<TopUpRestaurantPicker selectedId={businessId} selectedName={business.data?.business?.name} onPick={setBusiness} />}
      />
      {businessId ? <RestaurantActivity businessId={businessId} name={business.data?.business?.name} /> : <PlatformAudit />}
    </div>
  );
}

function RestaurantActivity({ businessId, name }: { businessId: string; name?: string }) {
  return (
    <div className="space-y-5" data-testid="transactions-restaurant">
      <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm">
        <span className="font-semibold text-slate-900">{name ?? 'Selected restaurant'}</span>
        <Link className="font-medium text-emerald-700 hover:underline" to={restaurantProfilePath(businessId)}>Open financial profile</Link>
        <Link className="font-medium text-emerald-700 hover:underline" to={`/admin/finance?section=wallets&business_id=${encodeURIComponent(businessId)}`} data-testid="topup-decisions-link">Top-up claims and decisions</Link>
      </div>
      <WalletLedger businessId={businessId} />
      <RestaurantAudit businessId={businessId} />
    </div>
  );
}

function WalletLedger({ businessId }: { businessId: string }) {
  const [page, setPage] = useState(1);
  const q = useQuery({
    queryKey: ['admin-restaurant-wallet-transactions', businessId, page],
    queryFn: () => commercialBillingAdminApi.restaurantWalletTransactions(businessId, { page, per_page: 20 }),
    placeholderData: (prev) => prev,
  });
  const rows = q.data?.data ?? [];
  return (
    <SectionCard title="Wallet transactions" description="Newest first. Held funds are not spent; top-ups are funding, not revenue." testId="wallet-ledger-card">
      {q.isLoading ? <LoadingBlock label="Loading wallet transactions…" /> : q.isError || !q.data ? <ErrorBox message="Wallet transactions could not be loaded." onRetry={() => q.refetch()} /> : rows.length === 0 ? (
        <Empty testId="no-transactions">No wallet transactions yet for this restaurant.</Empty>
      ) : (
        <div className="overflow-x-auto">
          <table className="w-full min-w-[760px] text-left text-sm" data-testid="transactions-table">
            <thead className="text-xs uppercase tracking-wider text-slate-500">
              <tr><th className="py-2 pr-3">When (UTC)</th><th className="pr-3">What happened</th><th className="pr-3">Order / reference</th><th className="pr-3 text-right">Wallet balance</th><th className="pr-3 text-right">Held funds</th><th className="text-right">Balance after</th></tr>
            </thead>
            <tbody>
              {rows.map((tx) => {
                const info = transactionInfo(tx);
                return (
                  <tr key={tx.id} className="border-t border-slate-100 align-top" data-testid="transaction-row" data-kind={info.kind}>
                    <td className="whitespace-nowrap py-2 pr-3 text-xs text-slate-600">{tx.created_at ? formatInZone(tx.created_at, 'UTC') : '—'}</td>
                    <td className="py-2 pr-3">
                      <Pill tone={info.tone} title={info.note}>{info.label}</Pill>
                      {tx.reason && <div className="mt-0.5 text-xs text-slate-600">{tx.reason}</div>}
                    </td>
                    <td className="py-2 pr-3 text-xs text-slate-600">{tx.order_number ? `Order ${tx.order_number}` : tx.reference ?? '—'}</td>
                    <td className={`py-2 pr-3 text-right tabular-nums ${tx.balance_delta_minor < 0 ? 'text-slate-900' : tx.balance_delta_minor > 0 ? 'text-emerald-700' : 'text-slate-400'}`}>{signedPkr(tx.balance_delta_minor)}</td>
                    <td className={`py-2 pr-3 text-right tabular-nums ${tx.reserved_delta_minor !== 0 ? 'text-amber-700' : 'text-slate-400'}`}>{signedPkr(tx.reserved_delta_minor)}</td>
                    <td className="py-2 text-right tabular-nums font-medium">{formatPkrMinor(tx.balance_after_minor)}</td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      )}
      {q.data && <Pager meta={q.data.meta} onPage={setPage} label="Wallet transaction pages" />}
      <p className="mt-3 text-xs text-slate-500" data-testid="filter-gap-note">
        Filtering by type or date is not available from the server yet, so the full ledger is paged instead of a partial filtered view.
        "Wallet balance" is money added or spent; "Held funds" is money set aside for orders in progress and can be released.
      </p>
    </SectionCard>
  );
}

function RestaurantAudit({ businessId }: { businessId: string }) {
  const [page, setPage] = useState(1);
  const q = useQuery({
    queryKey: ['payg-audit', businessId, page],
    queryFn: () => prepaidAdminApi.audit(businessId, page),
    placeholderData: (prev) => prev,
  });
  return (
    <SectionCard title="Audit history" description="Billing actions recorded for this restaurant: who, when and why." testId="restaurant-audit-card">
      {q.isLoading ? <LoadingBlock label="Loading audit history…" /> : q.isError || !q.data ? <ErrorBox message="Audit history could not be loaded." onRetry={() => q.refetch()} /> : q.data.data.length === 0 ? (
        <Empty testId="no-audit">No audited billing action yet.</Empty>
      ) : (
        <ul className="space-y-2">
          {q.data.data.map((a) => (
            <li key={a.id} className="rounded-lg border border-slate-100 p-2 text-xs" data-testid="audit-row">
              <div className="font-semibold text-slate-900">{a.action.replace(/[._]/g, ' ')}</div>
              <div className="text-slate-500">{formatInZone(a.created_at, 'UTC')} · {a.actor?.name ?? 'System'}</div>
              {a.reason && <div className="text-slate-700">{a.reason}</div>}
            </li>
          ))}
        </ul>
      )}
      {q.data?.meta && <Pager meta={q.data.meta} onPage={setPage} label="Audit pages" />}
    </SectionCard>
  );
}

function PlatformAudit() {
  const [page, setPage] = useState(1);
  const q = useQuery({
    queryKey: ['finance-setup-audit', page],
    queryFn: () => commercialBillingAdminApi.setupAudit({ page, per_page: 15 }),
    placeholderData: (prev) => prev,
  });
  return (
    <div className="space-y-4" data-testid="transactions-platform">
      <p className="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700" role="note">
        Wallet transactions are recorded per restaurant, so choose a restaurant above to see its ledger. Below is the audit trail of platform-wide finance policy changes.
      </p>
      <SectionCard
        title="Policy change history"
        description="Pricing, receiving-account and billing-policy changes, newest first."
        testId="policy-audit-card"
        action={<Link to="/admin/finance?section=incidents" className="text-xs font-medium text-emerald-700 hover:underline" data-testid="incidents-link">Finance incidents</Link>}
      >
        {q.isLoading ? <LoadingBlock label="Loading policy history…" /> : q.isError || !q.data ? <ErrorBox message="Policy history could not be loaded." onRetry={() => q.refetch()} /> : q.data.data.length === 0 ? (
          <Empty testId="no-policy-audit">No finance policy change has been recorded yet.</Empty>
        ) : (
          <ul className="space-y-2">
            {q.data.data.map((a) => (
              <li key={a.id} className="rounded-lg border border-slate-100 p-2 text-xs" data-testid="policy-audit-row">
                <div className="font-semibold text-slate-900">{a.action.replace(/[._]/g, ' ')}</div>
                <div className="text-slate-500">{formatInZone(a.created_at, 'UTC')} · {a.actor?.name ?? 'System'}</div>
                {a.reason && <div className="text-slate-700">{a.reason}</div>}
              </li>
            ))}
          </ul>
        )}
        {q.data?.meta && <Pager meta={q.data.meta} onPage={setPage} label="Policy history pages" />}
      </SectionCard>
    </div>
  );
}
