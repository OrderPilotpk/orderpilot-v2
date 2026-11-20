import { useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { AlertCircle, ExternalLink, Loader2, RefreshCw } from 'lucide-react';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import {
  commercialBillingAdminApi,
  formatAccountLimitMoney,
  type RestaurantWallet,
  type RestaurantWalletTransaction,
  type WalletTopUpClaim,
  type WalletTransactionType,
} from '../api/commercialBillingAdminApi';
import { getFinancePeriodRange } from './financePeriod';

const MODE_LABEL = { prepaid_payg: 'Pay-as-you-go', legacy_weekly: 'Legacy weekly billing' } as const;

export function BillingModeBadge({ mode }: { mode: RestaurantWallet['billing_mode'] }) {
  const prepaid = mode === 'prepaid_payg';
  return (
    <Badge
      variant="outline"
      data-testid="billing-mode-badge"
      className={prepaid ? 'border-violet-300 bg-violet-50 text-violet-700' : 'border-slate-300 bg-slate-100 text-slate-700'}
    >
      {MODE_LABEL[mode]}
    </Badge>
  );
}

/** Live wallet position (balance, reserved, available). Prepaid restaurants only. */
export function WalletPositionCards({ wallet }: { wallet: RestaurantWallet['wallet'] }) {
  const cell = (label: string, minor: number, testId: string, hint: string) => (
    <div className="rounded-xl border border-slate-200 bg-slate-50/60 p-4">
      <div className="text-xs font-semibold uppercase tracking-wider text-slate-500">{label}</div>
      <div className="mt-2 text-2xl font-bold text-slate-900" data-testid={testId}>
        {formatAccountLimitMoney(minor, wallet.currency)}
      </div>
      <p className="mt-1 text-xs text-slate-500">{hint}</p>
    </div>
  );
  return (
    <div className="grid grid-cols-1 gap-3 sm:grid-cols-3" data-testid="wallet-position">
      {cell('Wallet Balance', wallet.balance_minor, 'wallet-balance', 'Verified funds in the wallet')}
      {cell('Reserved', wallet.reserved_minor, 'wallet-reserved', 'Held for open orders')}
      {cell('Available', wallet.available_minor, 'wallet-available', 'Balance minus reserved')}
    </div>
  );
}

const TYPE_LABEL: Record<WalletTransactionType, string> = {
  credit: 'Top-up credit',
  debit: 'Order fee',
  reservation: 'Reservation',
  reservation_adjustment: 'Reservation adjusted',
  release: 'Release',
  reversal: 'Reversal',
};

const TOPUP_STATUS: Record<WalletTopUpClaim['status'], { label: string; className: string }> = {
  verified: { label: 'Verified', className: 'border-emerald-300 bg-emerald-50 text-emerald-700' },
  pending_verification: { label: 'Pending review', className: 'border-amber-300 bg-amber-50 text-amber-700' },
  rejected: { label: 'Rejected', className: 'border-rose-300 bg-rose-50 text-rose-700' },
  reversed: { label: 'Reversed', className: 'border-slate-300 bg-slate-100 text-slate-600' },
};

function Pager({ page, last, onChange }: { page: number; last: number; onChange: (p: number) => void }) {
  if (last <= 1) return null;
  return (
    <div className="flex items-center justify-between pt-2 text-xs text-slate-500">
      <span>Page {page} of {last}</span>
      <div className="flex gap-1">
        <Button type="button" size="sm" variant="outline" disabled={page <= 1} onClick={() => onChange(page - 1)} className="h-7 text-xs">Previous</Button>
        <Button type="button" size="sm" variant="outline" disabled={page >= last} onClick={() => onChange(page + 1)} className="h-7 text-xs">Next</Button>
      </div>
    </div>
  );
}

function ErrorBox({ message, onRetry }: { message: string; onRetry: () => void }) {
  return (
    <div className="rounded-xl border border-rose-200 bg-rose-50 p-4 text-center text-sm text-rose-700">
      <AlertCircle className="mx-auto mb-1 h-5 w-5" />
      <p className="font-semibold">{message}</p>
      <Button variant="outline" size="sm" onClick={onRetry} className="mt-2"><RefreshCw className="mr-2 h-4 w-4" /> Retry</Button>
    </div>
  );
}

const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString() : '—');

type ReportingPeriod = { period_start: string; period_end: string; label: string };

/**
 * Net wallet flows for the selected period, aggregated by the server over the whole ledger (never from a page of rows).
 * Shown beside, never added to, accrued fees or weekly bills.
 */
function WalletPeriodTotals({ businessId, period }: { businessId: string; period: ReportingPeriod }) {
  const summaryQuery = useQuery({
    queryKey: ['admin-restaurant-wallet-summary', businessId, period.period_start, period.period_end],
    queryFn: () => commercialBillingAdminApi.restaurantWalletSummary(businessId, { period_start: period.period_start, period_end: period.period_end }),
  });
  const summary = summaryQuery.data;
  const empty = summary && summary.net_topups_received.minor === 0 && summary.net_commissions_collected.minor === 0;

  const cell = (label: string, value: string, testId: string, hint: string) => (
    <div className="rounded-xl border border-slate-200 bg-white p-4">
      <div className="text-xs font-semibold uppercase tracking-wider text-slate-500">{label}</div>
      <div className="mt-2 text-xl font-bold text-slate-900" data-testid={testId}>{value}</div>
      <p className="mt-1 text-xs text-slate-500">{hint}</p>
    </div>
  );

  return (
    <section data-testid="wallet-period-totals">
      <div className="mb-2 flex flex-wrap items-center gap-2">
        <h4 className="text-sm font-semibold text-slate-900">Selected period</h4>
        <Badge variant="outline" className="border-slate-200 bg-slate-50 text-[10px] font-medium text-slate-600" data-testid="wallet-period-label">{period.label}</Badge>
        <span className="text-[11px] text-slate-500">UTC, by ledger posting date</span>
      </div>
      {summaryQuery.isLoading ? (
        <div className="flex justify-center p-6"><Loader2 className="h-5 w-5 animate-spin text-slate-400" aria-label="Loading period totals" /></div>
      ) : summaryQuery.isError || !summary ? (
        <ErrorBox message="Failed to load period totals" onRetry={() => summaryQuery.refetch()} />
      ) : (
        <>
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
            {cell('Top-ups Received (net)', summary.net_topups_received.formatted, 'wallet-period-topups',
              'Verified top-ups minus reversals posted in this period. Restaurant funds, not OrderPilot revenue.')}
            {cell('PAYG Commissions Collected (net)', summary.net_commissions_collected.formatted, 'wallet-period-commissions',
              'Order fees charged to the wallet minus reversals. Already part of accrued fees, not extra revenue.')}
          </div>
          {empty && <p className="mt-2 text-xs text-slate-500" data-testid="wallet-period-empty">No wallet top-ups or commissions were posted in this period.</p>}
        </>
      )}
    </section>
  );
}

/**
 * Read-only wallet activity: position, period totals, top-up history and the wallet ledger. Verification stays in Wallets & Top-ups.
 * `hidePosition` drops the position cards and the model line when the surrounding page already shows them.
 */
export function RestaurantWalletTab({ businessId, period, hidePosition = false }: { businessId: string; period?: ReportingPeriod; hidePosition?: boolean }) {
  const [topUpPage, setTopUpPage] = useState(1);
  const [txPage, setTxPage] = useState(1);
  const reportingPeriod = useMemo(() => period ?? getFinancePeriodRange('current'), [period]);

  const walletQuery = useQuery({
    queryKey: ['admin-restaurant-wallet', businessId],
    queryFn: () => commercialBillingAdminApi.restaurantWallet(businessId),
  });
  const topUpsQuery = useQuery({
    queryKey: ['admin-restaurant-wallet-topups', businessId, topUpPage],
    queryFn: () => commercialBillingAdminApi.walletTopUps({ business_id: businessId, page: topUpPage, per_page: 10 }),
  });
  const txQuery = useQuery({
    queryKey: ['admin-restaurant-wallet-transactions', businessId, txPage],
    queryFn: () => commercialBillingAdminApi.restaurantWalletTransactions(businessId, { page: txPage, per_page: 20 }),
  });

  const topUps = topUpsQuery.data?.data ?? [];
  const topUpMeta = topUpsQuery.data?.meta;
  const rows = txQuery.data?.data ?? [];
  const txMeta = txQuery.data?.meta;

  const reference = (row: RestaurantWalletTransaction) => {
    if (row.order_number) return `Order ${row.order_number}`;
    if (row.reference) return row.reference;
    return row.type === 'reversal' && row.reason ? row.reason : '—';
  };

  return (
    <div className="space-y-6" data-testid="restaurant-wallet-tab">
      {hidePosition ? null : walletQuery.isLoading ? (
        <div className="flex justify-center p-6"><Loader2 className="h-5 w-5 animate-spin text-slate-400" /></div>
      ) : walletQuery.isError || !walletQuery.data ? (
        <ErrorBox message="Failed to load wallet" onRetry={() => walletQuery.refetch()} />
      ) : (
        <>
          <div className="flex flex-wrap items-center gap-2">
            <BillingModeBadge mode={walletQuery.data.billing_mode} />
            {!walletQuery.data.is_prepaid && (
              <span className="text-xs text-slate-500" data-testid="wallet-legacy-note">
                This restaurant is billed weekly. Its wallet is not used for fees.
              </span>
            )}
          </div>
          <WalletPositionCards wallet={walletQuery.data.wallet} />
        </>
      )}

      <WalletPeriodTotals businessId={businessId} period={reportingPeriod} />

      <section>
        <div className="mb-2 flex items-center justify-between gap-2">
          <h4 className="text-sm font-semibold text-slate-900">Top-up history</h4>
          <Link
            to={`/admin/finance?section=wallets&business_id=${encodeURIComponent(businessId)}`}
            className="inline-flex items-center gap-1 text-xs font-semibold text-emerald-700 hover:underline"
            data-testid="view-in-wallet-topups"
          >
            View in Wallets & Top-ups <ExternalLink className="h-3 w-3" />
          </Link>
        </div>
        {topUpsQuery.isError ? (
          <ErrorBox message="Failed to load top-ups" onRetry={() => topUpsQuery.refetch()} />
        ) : (
          <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
            <table className="w-full text-left text-xs" data-testid="wallet-topups-table">
              <thead className="border-b border-slate-200 bg-slate-50 font-semibold text-slate-500">
                <tr>
                  <th className="p-3">Submitted</th>
                  <th className="p-3">Amount</th>
                  <th className="p-3">Method</th>
                  <th className="p-3">Reference</th>
                  <th className="p-3">Status</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {topUpsQuery.isLoading ? (
                  <tr><td colSpan={5} className="p-6 text-center"><Loader2 className="mx-auto h-5 w-5 animate-spin text-slate-400" /></td></tr>
                ) : topUps.length === 0 ? (
                  <tr><td colSpan={5} className="p-6 text-center text-slate-500">No top-ups yet for this restaurant.</td></tr>
                ) : (
                  topUps.map((t) => {
                    const status = TOPUP_STATUS[t.status];
                    return (
                      <tr key={t.id}>
                        <td className="p-3 text-slate-600">{when(t.submitted_at)}</td>
                        <td className="p-3 font-semibold text-slate-900">{formatAccountLimitMoney(t.amount_minor, t.currency)}</td>
                        <td className="p-3 capitalize text-slate-700">{t.payment_method.replace(/_/g, ' ')}</td>
                        <td className="p-3 font-mono text-slate-600">{t.reference || '—'}</td>
                        <td className="p-3"><Badge variant="outline" className={status.className}>{status.label}</Badge></td>
                      </tr>
                    );
                  })
                )}
              </tbody>
            </table>
          </div>
        )}
        {topUpMeta && <Pager page={topUpMeta.current_page} last={topUpMeta.last_page} onChange={setTopUpPage} />}
        <p className="mt-2 text-[11px] text-slate-500">Verification and rejection happen in Finance → Wallets & Top-ups.</p>
      </section>

      <section>
        <h4 className="mb-2 text-sm font-semibold text-slate-900">Wallet transactions</h4>
        {txQuery.isError ? (
          <ErrorBox message="Failed to load wallet transactions" onRetry={() => txQuery.refetch()} />
        ) : (
          <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
            <table className="w-full text-left text-xs" data-testid="wallet-transactions-table">
              <thead className="border-b border-slate-200 bg-slate-50 font-semibold text-slate-500">
                <tr>
                  <th className="p-3">Date</th>
                  <th className="p-3">Type</th>
                  <th className="p-3">Reference</th>
                  <th className="p-3 text-right">Amount</th>
                  <th className="p-3 text-right">Balance after</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {txQuery.isLoading ? (
                  <tr><td colSpan={5} className="p-6 text-center"><Loader2 className="mx-auto h-5 w-5 animate-spin text-slate-400" /></td></tr>
                ) : rows.length === 0 ? (
                  <tr><td colSpan={5} className="p-6 text-center text-slate-500">No wallet transactions yet.</td></tr>
                ) : (
                  rows.map((row) => {
                    // The balance change is what matters for money; reservations move held funds only.
                    const heldOnly = row.balance_delta_minor === 0;
                    const signed = heldOnly ? row.reserved_delta_minor : row.balance_delta_minor;
                    return (
                      <tr key={row.id}>
                        <td className="p-3 text-slate-600">{when(row.created_at)}</td>
                        <td className="p-3 text-slate-800">
                          {TYPE_LABEL[row.type] ?? row.type}
                          {heldOnly && <span className="ml-1 text-[10px] text-slate-400">(held funds)</span>}
                        </td>
                        <td className="p-3 font-mono text-slate-600">{reference(row)}</td>
                        <td className={`p-3 text-right font-semibold ${signed < 0 ? 'text-rose-700' : 'text-slate-900'}`}>
                          {signed > 0 ? '+' : ''}{formatAccountLimitMoney(signed, row.currency)}
                        </td>
                        <td className="p-3 text-right text-slate-700">{formatAccountLimitMoney(row.balance_after_minor, row.currency)}</td>
                      </tr>
                    );
                  })
                )}
              </tbody>
            </table>
          </div>
        )}
        {txMeta && <Pager page={txMeta.current_page} last={txMeta.last_page} onChange={setTxPage} />}
      </section>
    </div>
  );
}
