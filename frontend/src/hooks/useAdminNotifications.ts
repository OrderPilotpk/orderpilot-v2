import { useEffect, useRef } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useNavigate } from 'react-router-dom';
import { toast } from 'sonner';
import { superAdminApi } from '../api/superadmin.api';

/** How often the admin screens ask what needs attention. A restaurant's payment shows up within this time. */
export const ADMIN_NOTIFICATIONS_REFRESH_MS = 30_000;

/**
 * What needs the SuperAdmin's attention (restaurant payments and prepaid wallet top-ups waiting for verification).
 *
 * `announce` makes this call pop up a message when a payment arrives that was not there before. Use it in ONE place
 * (the admin layout) so it is announced once; everywhere else just reads the same shared data.
 */
export function useAdminNotifications({ announce = false }: { announce?: boolean } = {}) {
  const navigate = useNavigate();
  const query = useQuery({
    queryKey: ['admin-notifications'],
    queryFn: superAdminApi.getNotifications,
    refetchInterval: ADMIN_NOTIFICATIONS_REFRESH_MS,
    refetchOnWindowFocus: true,
    staleTime: ADMIN_NOTIFICATIONS_REFRESH_MS / 2,
  });

  // A restaurant's problem that was not there before is announced once (the first load only learns what is open).
  const openIssues = query.data?.open_issues ?? 0;
  const lastIssueCount = useRef<number | null>(null);
  useEffect(() => {
    if (!announce || !query.data) return;
    const previous = lastIssueCount.current;
    lastIssueCount.current = openIssues;
    if (previous === null || openIssues <= previous) return;
    toast.error('A restaurant has a problem', {
      description: `${openIssues} open issue${openIssues === 1 ? '' : 's'} need attention.`,
      duration: 20_000,
      action: { label: 'See issues', onClick: () => navigate('/admin/issues') },
    });
  }, [announce, query.data, openIssues, navigate]);

  const seen = useRef<Set<string> | null>(null);
  useEffect(() => {
    if (!announce || !query.data) return;
    const items = query.data.pending_payments.items;
    // The first load only learns what is already waiting: those are shown by the badge and the dashboard panel.
    if (seen.current === null) {
      seen.current = new Set(items.map((item) => item.id));
      return;
    }
    const known = seen.current;
    const fresh = items.filter((item) => !known.has(item.id));
    items.forEach((item) => known.add(item.id));
    if (fresh.length === 0) return;

    const message =
      fresh.length === 1
        ? `${fresh[0].business_name} paid ${fresh[0].amount_formatted} (${fresh[0].payment_method.replace('_', ' ')})`
        : `${fresh.length} new payments were submitted`;
    toast.info('New payment to verify', {
      description: message,
      duration: 15_000,
      action: { label: 'Review', onClick: () => navigate('/admin/finance?section=legacy&view=payments') },
    });
  }, [announce, query.data, navigate]);

  // Prepaid wallet top-up claims: announced the same way, from their own list, so the two workflows never mask each other.
  const seenTopUps = useRef<Set<string> | null>(null);
  useEffect(() => {
    if (!announce || !query.data) return;
    const items = query.data.pending_wallet_topups?.items ?? [];
    if (seenTopUps.current === null) {
      seenTopUps.current = new Set(items.map((item) => item.id));
      return;
    }
    const known = seenTopUps.current;
    const fresh = items.filter((item) => !known.has(item.id));
    items.forEach((item) => known.add(item.id));
    if (fresh.length === 0) return;

    toast.info('New wallet top-up to verify', {
      description:
        fresh.length === 1
          ? `${fresh[0].business_name} submitted ${fresh[0].amount_formatted} (${fresh[0].payment_method.replace('_', ' ')})`
          : `${fresh.length} new wallet top-ups were submitted`,
      duration: 15_000,
      action: { label: 'Review', onClick: () => navigate('/admin/finance?section=wallets') },
    });
  }, [announce, query.data, navigate]);

  return {
    pendingWalletTopUpCount: query.data?.pending_wallet_topups?.count ?? 0,
    pendingWalletTopUps: query.data?.pending_wallet_topups?.items ?? [],
    openIssueCount: openIssues,
    pendingPaymentCount: query.data?.pending_payments.count ?? 0,
    pendingPayments: query.data?.pending_payments.items ?? [],
    isLoading: query.isLoading,
    isError: query.isError,
  };
}
