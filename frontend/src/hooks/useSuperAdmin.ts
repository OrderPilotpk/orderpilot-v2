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

export function useSuperAdminActivityLogs(params?: { search?: string; type?: string; businessId?: string }) {
  return useQuery({
    queryKey: ['superadmin-activity-logs', params],
    queryFn: () => superAdminApi.getActivityLogs(params),
    refetchInterval: 5000,
  });
}


export function useSuperAdminUsers(params?: { search?: string }) {
  return useQuery({
    queryKey: ['superadmin-users', params],
    queryFn: () => superAdminApi.getUsers(params),
    refetchInterval: 10000,
  });
}

export function useSuperAdminPlans() {
  return useQuery({
    queryKey: ['superadmin-plans'],
    queryFn: superAdminApi.getPlans,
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

  const featureOverrideMutation = useMutation({
    mutationFn: (params: { id: string; featureKey: string; adminOverride: boolean | null; reason?: string }) =>
      superAdminApi.updateFeatureOverride(params),
    onSuccess: (_data, variables) => {
      queryClient.invalidateQueries({ queryKey: ['superadmin-business-detail', variables.id] });
      queryClient.invalidateQueries({ queryKey: ['whatsapp-connection'] });
      queryClient.invalidateQueries({ queryKey: ['workspace-settings'] });
      queryClient.invalidateQueries({ queryKey: ['workspace'] });
    },
  });

  const disconnectWhatsAppMutation = useMutation({
    mutationFn: (businessId: string) => superAdminApi.disconnectWhatsApp(businessId),
    onSuccess: (_data, businessId) => {
      queryClient.invalidateQueries({ queryKey: ['superadmin-business-detail', businessId] });
      queryClient.invalidateQueries({ queryKey: ['superadmin-gateway-sessions'] });
      queryClient.invalidateQueries({ queryKey: ['superadmin-overview'] });
      queryClient.invalidateQueries({ queryKey: ['whatsapp-connection'] });
    },
  });

  const reconnectWhatsAppMutation = useMutation({
    mutationFn: (businessId: string) => superAdminApi.reconnectWhatsApp(businessId),
    onSuccess: (_data, businessId) => {
      queryClient.invalidateQueries({ queryKey: ['superadmin-business-detail', businessId] });
      queryClient.invalidateQueries({ queryKey: ['superadmin-gateway-sessions'] });
      queryClient.invalidateQueries({ queryKey: ['whatsapp-connection'] });
    },
  });

  const generateQrWhatsAppMutation = useMutation({
    mutationFn: (businessId: string) => superAdminApi.generateQrWhatsApp(businessId),
    onSuccess: (_data, businessId) => {
      queryClient.invalidateQueries({ queryKey: ['superadmin-business-detail', businessId] });
      queryClient.invalidateQueries({ queryKey: ['superadmin-gateway-sessions'] });
      queryClient.invalidateQueries({ queryKey: ['whatsapp-connection'] });
    },
  });

  return {
    toggleStatus: toggleStatusMutation.mutateAsync,
    isTogglingStatus: toggleStatusMutation.isPending,
    toggleAi: toggleAiMutation.mutateAsync,
    isTogglingAi: toggleAiMutation.isPending,
    impersonate: impersonateMutation.mutateAsync,
    isImpersonating: impersonateMutation.isPending,
    updateFeatureOverride: featureOverrideMutation.mutateAsync,
    isUpdatingOverride: featureOverrideMutation.isPending,
    disconnectWhatsApp: disconnectWhatsAppMutation.mutateAsync,
    isDisconnectingWhatsApp: disconnectWhatsAppMutation.isPending,
    reconnectWhatsApp: reconnectWhatsAppMutation.mutateAsync,
    isReconnectingWhatsApp: reconnectWhatsAppMutation.isPending,
    generateQrWhatsApp: generateQrWhatsAppMutation.mutateAsync,
    isGeneratingQrWhatsApp: generateQrWhatsAppMutation.isPending,
  };
}
