import { useQuery } from '@tanstack/react-query';
import { subscriptionApi } from '../api/subscription.api';

export function useSubscription() {
  const subscriptionQuery = useQuery({
    queryKey: ['workspace-subscription'],
    queryFn: subscriptionApi.getSubscription,
    refetchInterval: 300000,
  });

  const plansQuery = useQuery({
    queryKey: ['public-plans'],
    queryFn: subscriptionApi.getPlans,
    staleTime: 60000,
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
