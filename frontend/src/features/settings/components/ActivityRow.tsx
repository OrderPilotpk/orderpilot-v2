import type { ReactNode } from 'react';
import { ArrowDownLeft, Clock, Lock, LockOpen, Percent, Receipt, RotateCcw, Undo2, XCircle, type LucideIcon } from 'lucide-react';
import { formatPkrMinor, type WalletLedgerRow, type WalletTopUp } from '../api/walletBillingApi';
import { formatInZone, ledgerView } from '../../../lib/billingDisplay';
import type { ActivityItem } from './activityModel';

type Tone = 'credit' | 'debit' | 'neutral' | 'pending' | 'rejected' | 'danger';

const ICON_BOX: Record<Tone, string> = {
  credit: 'bg-emerald-50 text-[#16A34A] border-emerald-200/60',
  debit: 'bg-slate-50 text-slate-600 border-slate-200/70',
  neutral: 'bg-slate-50 text-slate-500 border-slate-200/70',
  pending: 'bg-amber-50 text-amber-600 border-amber-200/70',
  rejected: 'bg-rose-50 text-rose-500 border-rose-200/70',
  danger: 'bg-rose-50 text-rose-600 border-rose-200/70',
};

/** A hold changes what is available, not the balance, so it never shows a "balance after": it says what the hold is. */
function rowCaption(row: WalletLedgerRow): string {
  if (row.type === 'reservation') return row.amount_minor === 0 ? 'No commission charged' : 'Held, not spent yet';
  if (row.type === 'reservation_adjustment') return 'Held, not spent yet';
  if (row.type === 'release') return 'Returned to available';
  return `Balance after ${formatPkrMinor(row.balance_after_minor)}`;
}

function ledgerIcon(row: WalletLedgerRow): { Icon: LucideIcon; tone: Tone } {
  const topUp = row.source_type === 'wallet_topup';
  switch (row.type) {
    case 'credit': return { Icon: ArrowDownLeft, tone: 'credit' };
    case 'debit': return { Icon: row.source_type === 'addon_purchase' ? Receipt : Percent, tone: 'debit' };
    case 'reversal': return topUp ? { Icon: RotateCcw, tone: 'danger' } : { Icon: Undo2, tone: 'credit' };
    case 'release': return { Icon: LockOpen, tone: 'neutral' };
    default: return { Icon: Lock, tone: 'neutral' };
  }
}

/** What a top-up request is, in the owner's words. */
export function claimLabel(c: WalletTopUp): { label: string; detail: string } {
  return c.status === 'pending_verification'
    ? { label: 'Top-up awaiting verification', detail: `Reference ${c.reference}` }
    : { label: 'Top-up rejected', detail: [`Reference ${c.reference}`, c.rejection_reason].filter(Boolean).join(' · ') };
}

/** The amount of a request together with what it means right now, so a pending or rejected amount is never read as wallet money. */
export function claimAmountText(c: WalletTopUp): string {
  const amount = formatPkrMinor(c.amount_minor);
  switch (c.status) {
    case 'pending_verification': return `${amount} pending`;
    case 'rejected': return `${amount} not added`;
    case 'reversed': return `${amount} reversed`;
    default: return `${amount} added`;
  }
}

/** A short caption under a request's amount. */
export function claimCaption(c: WalletTopUp): string {
  return c.status === 'pending_verification' ? 'Pending verification' : c.status === 'rejected' ? 'Not added to wallet' : c.status === 'reversed' ? 'Reversed' : 'Added to wallet';
}

/**
 * One financial activity row: an icon that says what kind of movement it is, a title, the date, and a right-aligned amount. Green is
 * used only for money that actually entered the wallet; pending and rejected requests are neutral with a caption saying they are not
 * wallet money. `extra` is for proof/status controls of a request.
 */
export function ActivityRow({ item, timezone, extra }: { item: ActivityItem; timezone: string | null | undefined; extra?: ReactNode }) {
  if (item.source === 'claim') {
    const c = item.claim;
    const view = claimLabel(c);
    const pending = c.status === 'pending_verification';
    const tone: Tone = pending ? 'pending' : 'rejected';
    const Icon = pending ? Clock : XCircle;
    return (
      <li className="py-3 flex flex-wrap items-start gap-x-3 gap-y-1" data-testid="activity-topup-request" data-status={c.status}>
        <span className={`mt-0.5 shrink-0 rounded-xl border p-2 ${ICON_BOX[tone]}`} aria-hidden="true"><Icon className="w-4 h-4" /></span>
        <div className="min-w-[11rem] flex-1 break-words">
          <p className="text-sm font-medium text-slate-900">{view.label}</p>
          <p className="text-xs text-slate-500">{[formatInZone(item.at ? new Date(item.at).toISOString() : null, timezone), view.detail].filter(Boolean).join(' · ')}</p>
          {extra}
        </div>
        <div className="text-right shrink-0 ml-auto">
          <p className="text-sm font-semibold text-slate-500" data-testid="claim-amount">{formatPkrMinor(c.amount_minor)}</p>
          <p className={`text-[11px] ${pending ? 'text-amber-700' : 'text-rose-600'}`} data-testid="claim-caption">{claimCaption(c)}</p>
        </div>
      </li>
    );
  }

  const row = item.row;
  const view = ledgerView(row);
  const { Icon, tone } = ledgerIcon(row);
  const amount = view.balanceDelta !== 0
    ? (view.balanceDelta > 0 ? `+${formatPkrMinor(view.balanceDelta)}` : formatPkrMinor(view.balanceDelta))
    : view.heldDelta !== 0 ? `${view.heldDelta > 0 ? 'Held' : 'Released'} ${formatPkrMinor(Math.abs(view.heldDelta))}` : formatPkrMinor(0);
  return (
    <li className="py-3 flex flex-wrap items-start gap-x-3 gap-y-1" data-testid="ledger-row" data-type={row.type}>
      <span className={`mt-0.5 shrink-0 rounded-xl border p-2 ${ICON_BOX[tone]}`} aria-hidden="true"><Icon className="w-4 h-4" /></span>
      <div className="min-w-[11rem] flex-1 break-words">
        <p className="text-sm font-medium text-slate-900">{view.label}</p>
        <p className="text-xs text-slate-500">{[formatInZone(row.created_at, timezone), view.detail].filter(Boolean).join(' · ')}</p>
        {extra}
      </div>
      <div className="text-right shrink-0 ml-auto">
        <p className={`text-sm font-semibold tabular-nums ${view.balanceDelta > 0 ? 'text-emerald-700' : view.balanceDelta < 0 ? 'text-slate-900' : 'text-slate-500'}`} data-testid="ledger-amount">{amount}</p>
        <p className="text-[11px] text-slate-400" data-testid="ledger-caption">{rowCaption(row)}</p>
      </div>
    </li>
  );
}
