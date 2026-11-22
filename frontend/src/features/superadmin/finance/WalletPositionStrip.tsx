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
    <dl className="grid grid-cols-3 gap-3 rounded-xl border border-slate-200 bg-white p-3 text-sm" data-testid="wallet-position-strip" aria-label="Wallet position, right now">
      <div><dt className="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Funds in wallets</dt><dd className="font-bold text-slate-900">{wallet.current_balance.formatted}</dd></div>
      <div><dt className="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Held for orders</dt><dd className="font-bold text-slate-900">{wallet.current_reserved.formatted}</dd></div>
      <div><dt className="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Available</dt><dd className="font-bold text-slate-900">{wallet.current_available.formatted}</dd></div>
      <p className="col-span-3 text-xs text-slate-500">Right now, across {wallet.wallet_count} wallet{wallet.wallet_count === 1 ? '' : 's'}. Held funds are reserved for orders in progress, not spent. Claims waiting below are not funds yet.</p>
    </dl>
  );
}
