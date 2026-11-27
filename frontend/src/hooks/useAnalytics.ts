import { useQuery } from '@tanstack/react-query';
import { analyticsApi, AnalyticsFilterParams } from '../api/analytics.api';
import { useDateFilterStore } from '../store/dateFilter.store';
import { useWorkspaceStore } from '../store/workspace.store';
import { canReadSubscriptionAndAnalytics } from '../lib/roleAccess';

export function useAnalytics(
  overrideFilter?: AnalyticsFilterParams,
  options: { pollingInterval?: number | false; enabled?: boolean } = {}
) {
  const { currentWorkspace, currentUser } = useWorkspaceStore();
  const businessId = currentWorkspace?.id;
  // Analytics are for owners and managers only. For anyone else the request is never sent (the server would answer 403).
  const roleAllowed = canReadSubscriptionAndAnalytics(currentUser?.role);
  const { analyticsFilter } = useDateFilterStore();

  const effectiveFilter = overrideFilter ?? {
    preset: analyticsFilter.preset,
    startDate: analyticsFilter.startDate,
    endDate: analyticsFilter.endDate,
  };

  const analyticsQuery = useQuery({
    queryKey: [
      'analytics-overview',
      businessId,
      effectiveFilter.preset,
      effectiveFilter.startDate,
      effectiveFilter.endDate,
    ],
    queryFn: () => analyticsApi.getOverview(effectiveFilter),
    refetchInterval: options.pollingInterval ?? false,
    enabled: (options.enabled ?? true) && !!businessId && roleAllowed,
  });

  return {
    data: analyticsQuery.data,
    isLoading: analyticsQuery.isLoading,
    error: analyticsQuery.error,
    refetch: analyticsQuery.refetch,
    filter: effectiveFilter,
    /** True when the signed-in role may not read analytics at all. */
    roleForbidden: !roleAllowed,
  };
}

