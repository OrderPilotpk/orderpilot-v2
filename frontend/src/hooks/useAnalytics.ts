import { useQuery } from '@tanstack/react-query';
import { analyticsApi, AnalyticsFilterParams } from '../api/analytics.api';
import { useDateFilterStore } from '../store/dateFilter.store';
import { useWorkspaceStore } from '../store/workspace.store';

export function useAnalytics(
  overrideFilter?: AnalyticsFilterParams,
  options: { pollingInterval?: number | false; enabled?: boolean } = {}
) {
  const { currentWorkspace } = useWorkspaceStore();
  const businessId = currentWorkspace?.id;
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
    enabled: (options.enabled ?? true) && !!businessId,
  });

  return {
    data: analyticsQuery.data,
    isLoading: analyticsQuery.isLoading,
    error: analyticsQuery.error,
    refetch: analyticsQuery.refetch,
    filter: effectiveFilter,
  };
}

