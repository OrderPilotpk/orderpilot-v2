import { useQuery } from '@tanstack/react-query';
import { commercialBillingAdminApi } from '../api/commercialBillingAdminApi';

/**
 * Where restaurant wallet money stands right now, from the server's wallet totals (the same figures as the Overview). Claims waiting for
 * verification are NOT funds and are not added to them. Shows nothing if the totals cannot be read.
 */
export function WalletPositionStrip() {
  const q = useQuery({ queryKey: ['finance-overview', 'wallet-position'], queryFn: () => commercialBillingAdminApi.overview(), staleTime: 60_000 });
  const wallet = q.data?.prepaid_wallet;
  if (!wallet) return null;
  return (
    <dl className="grid grid-cols-3 gap-3 rounded-xl border border-line bg-paper p-3 text-sm" data-testid="wallet-position-strip" aria-label="Wallet position, right now">
      <div><dt className="text-xs font-semibold uppercase tracking-wider text-ink-muted">Funds in wallets</dt><dd className="font-bold text-ink">{wallet.current_balance.formatted}</dd></div>
      <div><dt className="text-xs font-semibold uppercase tracking-wider text-ink-muted">Held for orders</dt><dd className="font-bold text-ink">{wallet.current_reserved.formatted}</dd></div>
      <div><dt className="text-xs font-semibold uppercase tracking-wider text-ink-muted">Available</dt><dd className="font-bold text-ink">{wallet.current_available.formatted}</dd></div>
      <p className="col-span-3 text-xs text-ink-muted">Right now, across {wallet.wallet_count} wallet{wallet.wallet_count === 1 ? '' : 's'}. Held funds are reserved for orders in progress, not spent. Claims waiting below are not funds yet.</p>
    </dl>
  );
}
