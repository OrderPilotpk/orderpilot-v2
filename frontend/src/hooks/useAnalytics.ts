import { useQuery } from '@tanstack/react-query';
import { analyticsApi } from '../api/analytics.api';

export function useAnalytics() {
  const analyticsQuery = useQuery({
    queryKey: ['analytics-overview'],
    queryFn: analyticsApi.getOverview,
    refetchInterval: 3000,
  });

  return {
    data: analyticsQuery.data,
    isLoading: analyticsQuery.isLoading,
    error: analyticsQuery.error,
  };
}
