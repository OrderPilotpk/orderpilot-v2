import { useQuery } from '@tanstack/react-query';
import { subscriptionApi } from '../api/subscription.api';
import { useWorkspaceStore } from '../store/workspace.store';
import { canReadSubscriptionAndAnalytics } from '../lib/roleAccess';

export function useSubscription() {
  // The server refuses these two calls (403) for staff who are not an owner or manager, so they are not made at all.
  const role = useWorkspaceStore((s) => s.currentUser?.role);
  const allowed = canReadSubscriptionAndAnalytics(role);

  const subscriptionQuery = useQuery({
    queryKey: ['workspace-subscription'],
    queryFn: subscriptionApi.getSubscription,
    refetchInterval: allowed ? 300000 : false,
    enabled: allowed,
  });

  const plansQuery = useQuery({
    queryKey: ['public-plans'],
    queryFn: subscriptionApi.getPlans,
    staleTime: 60000,
    enabled: allowed,
  });

  return {
    subscription: subscriptionQuery.data?.subscription,
    usage: subscriptionQuery.data?.usage,
    plans: plansQuery.data?.plans || [],
    isLoading: subscriptionQuery.isLoading,
    isPlansLoading: plansQuery.isLoading,
    refetch: subscriptionQuery.refetch,
  };
}
