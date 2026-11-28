import type { WalletLedgerRow, WalletTopUp } from '../api/walletBillingApi';

/**
 * One display model for the wallet activity feed. A feed entry is either a real wallet transaction (a ledger row) or a top-up
 * REQUEST that has not become wallet money (awaiting verification, or rejected). Verified and reversed requests are never listed from
 * the request side: they are already ledger entries (the credit and its reversal), so a transaction appears once.
 */
export type ActivityItem =
  | { source: 'ledger'; key: string; at: number; row: WalletLedgerRow }
  | { source: 'claim'; key: string; at: number; claim: WalletTopUp };

/** Top-up requests that are not wallet transactions. */
export function unsettledClaims(claims: WalletTopUp[] | undefined): WalletTopUp[] {
  return (claims ?? []).filter((c) => c.status === 'pending_verification' || c.status === 'rejected');
}

const time = (iso: string | null | undefined): number => {
  const value = iso ? Date.parse(iso) : NaN;
  return Number.isFinite(value) ? value : 0;
};

/** The moment that matters for a request: when it was submitted, or (once rejected) when it was rejected. */
export function claimEventTime(c: WalletTopUp): number {
  return c.status === 'rejected' ? time(c.rejected_at ?? c.submitted_at) : time(c.submitted_at);
}

/**
 * Newest first by the meaningful event time. Equal times keep their input order (ledger rows first, as the server returned them),
 * so the order is stable.
 */
export function mergeActivity(rows: WalletLedgerRow[], claims: WalletTopUp[]): ActivityItem[] {
  const items: Array<ActivityItem & { order: number }> = [
    ...rows.map((row, i) => ({ source: 'ledger' as const, key: `l:${row.id}`, at: time(row.created_at), row, order: i })),
    ...claims.map((claim, i) => ({ source: 'claim' as const, key: `c:${claim.id}`, at: claimEventTime(claim), claim, order: rows.length + i })),
  ];
  return items.sort((a, b) => b.at - a.at || a.order - b.order).map(({ order: _order, ...item }) => item as ActivityItem);
}
