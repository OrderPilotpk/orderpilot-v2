import { useQuery } from '@tanstack/react-query';
import { analyticsApi, AnalyticsFilterParams } from '../api/analytics.api';
import { useDateFilterStore } from '../store/dateFilter.store';

export function useAnalytics(overrideFilter?: AnalyticsFilterParams, options: { pollingInterval?: number | false } = {}) {
  const { analyticsFilter } = useDateFilterStore();

  const effectiveFilter = overrideFilter ?? {
    preset: analyticsFilter.preset,
    startDate: analyticsFilter.startDate,
    endDate: analyticsFilter.endDate,
  };

  const analyticsQuery = useQuery({
    queryKey: [
      'analytics-overview',
      effectiveFilter.preset,
      effectiveFilter.startDate,
      effectiveFilter.endDate,
    ],
    queryFn: () => analyticsApi.getOverview(effectiveFilter),
    refetchInterval: options.pollingInterval ?? false,
  });

  return {
    data: analyticsQuery.data,
    isLoading: analyticsQuery.isLoading,
    error: analyticsQuery.error,
    filter: effectiveFilter,
  };
}
