import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { superAdminApi } from '../api/superadmin.api';

export function useSuperAdminOverview() {
  return useQuery({
    queryKey: ['superadmin-overview'],
    queryFn: superAdminApi.getOverview,
    refetchInterval: 10000,
  });
}

export function useSuperAdminBusinesses(params?: { search?: string; vertical?: string; status?: string; page?: number }) {
  return useQuery({
    queryKey: ['superadmin-businesses', params],
    queryFn: () => superAdminApi.getBusinesses(params),
    refetchInterval: 10000,
  });
}

export function useSuperAdminBusinessDetail(id?: string) {
  return useQuery({
    queryKey: ['superadmin-business-detail', id],
    queryFn: () => superAdminApi.getBusinessDetail(id!),
    enabled: Boolean(id),
    refetchInterval: 10000,
  });
}

export function useSuperAdminHealth() {
  return useQuery({
    queryKey: ['superadmin-health'],
    queryFn: superAdminApi.getSystemHealth,
    refetchInterval: 5000,
  });
}

export function useSuperAdminGatewaySessions() {
  return useQuery({
    queryKey: ['superadmin-gateway-sessions'],
    queryFn: superAdminApi.getGatewaySessions,
    refetchInterval: 5000,
  });
}

export function useSuperAdminAiStats() {
  return useQuery({
    queryKey: ['superadmin-ai-stats'],
    queryFn: superAdminApi.getAiUsageStats,
    refetchInterval: 10000,
  });
}

export function useSuperAdminMutations() {
  const queryClient = useQueryClient();

  const toggleStatusMutation = useMutation({
    mutationFn: (id: string) => superAdminApi.toggleBusinessStatus(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['superadmin-overview'] });
      queryClient.invalidateQueries({ queryKey: ['superadmin-businesses'] });
    },
  });

  const toggleAiMutation = useMutation({
    mutationFn: (id: string) => superAdminApi.toggleBusinessAi(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['superadmin-overview'] });
      queryClient.invalidateQueries({ queryKey: ['superadmin-businesses'] });
    },
  });

  const impersonateMutation = useMutation({
    mutationFn: (id: string) => superAdminApi.impersonateStore(id),
  });

  return {
    toggleStatus: toggleStatusMutation.mutateAsync,
    isTogglingStatus: toggleStatusMutation.isPending,
    toggleAi: toggleAiMutation.mutateAsync,
    isTogglingAi: toggleAiMutation.isPending,
    impersonate: impersonateMutation.mutateAsync,
    isImpersonating: impersonateMutation.isPending,
  };
}
