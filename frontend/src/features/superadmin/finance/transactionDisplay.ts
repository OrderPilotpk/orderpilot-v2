import { formatPkrMinor } from '../../settings/api/walletBillingApi';
import type { RestaurantWalletTransaction } from '../api/commercialBillingAdminApi';
import type { Tone } from './payg/paygDisplay';

/**
 * Plain wording for one wallet ledger row. Four kinds, never mixed: money added to the wallet (funding, not revenue), funds held for an
 * order in progress (held, not spent), money actually charged (spent), and money given back (refund / reversal).
 */
export type TransactionKind = 'funding' | 'held' | 'released' | 'spent' | 'returned';

export interface TransactionInfo { label: string; kind: TransactionKind; tone: Tone; note: string }

export function transactionInfo(tx: Pick<RestaurantWalletTransaction, 'type' | 'source_type'>): TransactionInfo {
  const addon = tx.source_type === 'addon_purchase';
  switch (tx.type) {
    case 'credit': return { label: 'Top-up credited', kind: 'funding', tone: 'ok', note: 'Restaurant funds added to the wallet. Not OrderPilot revenue.' };
    case 'reservation': return { label: 'Held for order', kind: 'held', tone: 'warn', note: 'Held while the order is in progress. Held, not spent.' };
    case 'reservation_adjustment': return { label: 'Hold adjusted', kind: 'held', tone: 'warn', note: 'The held amount for an order changed. Still held, not spent.' };
    case 'release': return { label: 'Hold released', kind: 'released', tone: 'neutral', note: 'The held funds went back to available. Nothing was charged.' };
    case 'debit': return { label: addon ? 'Add-on charged' : 'Commission charged', kind: 'spent', tone: 'info', note: addon ? 'Spent: an add-on purchase.' : 'Spent: commission for a completed order.' };
    case 'reversal':
      if (tx.source_type === 'wallet_topup') return { label: 'Top-up reversed', kind: 'returned', tone: 'danger', note: 'A verified top-up was taken back out of the wallet.' };
      return { label: addon ? 'Add-on refunded' : 'Commission refunded', kind: 'returned', tone: 'ok', note: 'Money given back to the wallet by an audited reversal.' };
    default: return { label: String(tx.type).replace(/_/g, ' '), kind: 'spent', tone: 'neutral', note: 'Reported by the server.' };
  }
}

/** A signed amount in Rs.; zero is shown as an em dash so a column of non-changes stays quiet. */
export function signedPkr(minor: number): string {
  if (minor === 0) return '—';
  return `${minor > 0 ? '+' : '−'}${formatPkrMinor(Math.abs(minor))}`;
}
