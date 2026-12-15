import { useEffect, useRef } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useNavigate } from 'react-router-dom';
import { toast } from 'sonner';
import { superAdminApi } from '../api/superadmin.api';

/** How often the admin screens ask what needs attention. A restaurant's payment shows up within this time. */
export const ADMIN_NOTIFICATIONS_REFRESH_MS = 30_000;

/**
 * What needs the SuperAdmin's attention (prepaid wallet top-ups waiting for verification).
 *
 * `announce` makes this call pop up a message when a payment arrives that was not there before. Use it in ONE place
 * (the admin layout) so it is announced once; everywhere else just reads the same shared data.
 */
export function useAdminNotifications({ announce = false }: { announce?: boolean } = {}) {
  const navigate = useNavigate();
  const queryClient = useQueryClient();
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

  // Prepaid wallet top-up claims waiting for verification: keep top-ups list fresh when count changes, and announce once on new arrivals.
  const seenTopUps = useRef<Set<string> | null>(null);
  const lastPendingCount = useRef<number | null>(null);
  const pendingTopUpCount = query.data?.pending_wallet_topups?.count ?? 0;
  useEffect(() => {
    if (!query.data) return;
    if (lastPendingCount.current !== null && lastPendingCount.current !== pendingTopUpCount) {
      queryClient.invalidateQueries({ queryKey: ['finance-wallet-topups'] });
      queryClient.invalidateQueries({ queryKey: ['admin-commercial-kpis'] });
    }
    lastPendingCount.current = pendingTopUpCount;
  }, [query.data, pendingTopUpCount, queryClient]);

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

    queryClient.invalidateQueries({ queryKey: ['finance-wallet-topups'] });
    queryClient.invalidateQueries({ queryKey: ['admin-commercial-kpis'] });

    toast.info('New wallet top-up to verify', {
      description:
        fresh.length === 1
          ? `${fresh[0].business_name} submitted ${fresh[0].amount_formatted} (${fresh[0].payment_method.replace('_', ' ')})`
          : `${fresh.length} new wallet top-ups were submitted`,
      duration: 15_000,
      action: { label: 'Review', onClick: () => navigate('/admin/finance?section=wallets') },
    });
  }, [announce, query.data, navigate, queryClient]);

  // A restaurant asked for a plan upgrade: announced once per new request, the list refreshes when the count changes.
  const upgradeItems = query.data?.pending_upgrade_requests?.items ?? [];
  const seenUpgrades = useRef<Set<string> | null>(null);
  useEffect(() => {
    if (!query.data) return;
    if (seenUpgrades.current === null) {
      seenUpgrades.current = new Set(upgradeItems.map((i) => i.id));
      return;
    }
    const known = seenUpgrades.current;
    const fresh = upgradeItems.filter((i) => !known.has(i.id));
    upgradeItems.forEach((i) => known.add(i.id));
    if (fresh.length === 0) return;
    queryClient.invalidateQueries({ queryKey: ['upgrade-requests'] });
    if (!announce) return;
    toast.info('Plan upgrade requested', {
      description: fresh.length === 1 ? `${fresh[0].business_name} asked to change plan${fresh[0].feature === 'plan_change' ? '' : ` for ${fresh[0].feature.replace(/_/g, ' ')}`}.` : `${fresh.length} restaurants asked for a plan upgrade.`,
      duration: 15_000,
      action: { label: 'Review', onClick: () => navigate('/admin/finance?section=subscriptions&view=upgrades') },
    });
  }, [announce, query.data, upgradeItems, navigate, queryClient]);

  return {
    pendingSubscriptionPaymentCount: query.data?.pending_subscription_payments?.count ?? 0,
    pendingSubscriptionPayments: query.data?.pending_subscription_payments?.items ?? [],
    pendingUpgradeRequestCount: query.data?.pending_upgrade_requests?.count ?? 0,
    pendingUpgradeRequests: upgradeItems,
    pendingWalletTopUpCount: query.data?.pending_wallet_topups?.count ?? 0,
    pendingWalletTopUps: query.data?.pending_wallet_topups?.items ?? [],
    openIssueCount: openIssues,
    isLoading: query.isLoading,
    isError: query.isError,
  };
}
