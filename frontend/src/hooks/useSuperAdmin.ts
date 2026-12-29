import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { superAdminApi } from '../api/superadmin.api';
import { toast } from 'sonner';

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
    mutationFn: (params: string | { id: string; reason?: string; notes?: string }) => {
      if (typeof params === 'string') {
        return superAdminApi.toggleBusinessStatus(params);
      }
      return superAdminApi.toggleBusinessStatus(params.id, { reason: params.reason, notes: params.notes });
    },
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['superadmin-overview'] });
      queryClient.invalidateQueries({ queryKey: ['superadmin-businesses'] });
      queryClient.invalidateQueries({ queryKey: ['superadmin-business-detail'] });
    },
  });

  const toggleAiMutation = useMutation({
    mutationFn: (id: string) => superAdminApi.toggleBusinessAi(id),
    onSuccess: (_data, id) => {
      queryClient.invalidateQueries({ queryKey: ['superadmin-overview'] });
      queryClient.invalidateQueries({ queryKey: ['superadmin-businesses'] });
      // The restaurant's own page too: its Enable/Disable button kept the old label until a reload.
      queryClient.invalidateQueries({ queryKey: ['superadmin-business-detail', id] });
    },
    onError: (error) => {
      toast.error(error instanceof Error && error.message ? error.message : 'Could not change the AI bot. Try again.');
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

  const updatePlanMutation = useMutation({
    mutationFn: (params: { id: string; price_monthly?: number; price_yearly?: number; max_staff_users?: number; description?: string }) =>
      superAdminApi.updatePlan(params),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['superadmin-plans'] });
    },
  });

  const assignPlanMutation = useMutation({
    mutationFn: (params: { businessId: string; plan_id: string; billing_cycle?: string; status?: string }) =>
      superAdminApi.assignPlan(params),
    onSuccess: (_data, variables) => {
      queryClient.invalidateQueries({ queryKey: ['superadmin-plans'] });
      queryClient.invalidateQueries({ queryKey: ['superadmin-businesses'] });
      queryClient.invalidateQueries({ queryKey: ['superadmin-business-detail', variables.businessId] });
      queryClient.invalidateQueries({ queryKey: ['workspace-subscription'] });
    },
  });

  const approveBusinessMutation = useMutation({
    mutationFn: (params: { id: string; plan_id?: string; trial_days?: number; commercial_model?: 'monthly_subscription' | 'payg'; plan_version_id?: string; reason?: string; reconsent_required?: boolean }) =>
      superAdminApi.approveBusiness(params.id, params),
    onSuccess: (_data, variables) => {
      queryClient.invalidateQueries({ queryKey: ['superadmin-overview'] });
      queryClient.invalidateQueries({ queryKey: ['superadmin-businesses'] });
      queryClient.invalidateQueries({ queryKey: ['superadmin-business-detail', variables.id] });
    },
  });

  const sendPasswordResetMutation = useMutation({
    mutationFn: (email: string) => superAdminApi.sendPasswordReset(email),
  });

  const rejectBusinessMutation = useMutation({
    mutationFn: (id: string) => superAdminApi.rejectBusiness(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['superadmin-overview'] });
      queryClient.invalidateQueries({ queryKey: ['superadmin-businesses'] });
    },
  });

  const createBusinessMutation = useMutation({
    mutationFn: (payload: {
      name: string;
      email: string;
      phone?: string;
      password: string;
      business_name: string;
      business_type: string;
      currency?: string;
      plan_id?: string;
      activate_immediately?: boolean;
    }) => superAdminApi.createBusiness(payload),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['superadmin-overview'] });
      queryClient.invalidateQueries({ queryKey: ['superadmin-businesses'] });
    },
  });

  const archiveBusinessMutation = useMutation({
    mutationFn: (id: string) => superAdminApi.archiveBusiness(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['superadmin-overview'] });
      queryClient.invalidateQueries({ queryKey: ['superadmin-businesses'] });
    },
  });

  const restoreBusinessMutation = useMutation({
    mutationFn: (id: string) => superAdminApi.restoreBusiness(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['superadmin-overview'] });
      queryClient.invalidateQueries({ queryKey: ['superadmin-businesses'] });
    },
  });

  const purgeBusinessMutation = useMutation({
    mutationFn: ({ id, reason, totpCode }: { id: string; reason: string; totpCode?: string }) => superAdminApi.purgeBusiness(id, reason, totpCode),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['superadmin-overview'] });
      queryClient.invalidateQueries({ queryKey: ['superadmin-businesses'] });
    },
  });

  return {
    toggleStatus: toggleStatusMutation.mutateAsync,
    isTogglingStatus: toggleStatusMutation.isPending,
    approveBusiness: approveBusinessMutation.mutateAsync,
    isApprovingBusiness: approveBusinessMutation.isPending,
    sendPasswordReset: sendPasswordResetMutation.mutateAsync,
    isSendingPasswordReset: sendPasswordResetMutation.isPending,
    rejectBusiness: rejectBusinessMutation.mutateAsync,
    isRejectingBusiness: rejectBusinessMutation.isPending,
    archiveBusiness: archiveBusinessMutation.mutateAsync,
    isArchivingBusiness: archiveBusinessMutation.isPending,
    restoreBusiness: restoreBusinessMutation.mutateAsync,
    isRestoringBusiness: restoreBusinessMutation.isPending,
    purgeBusiness: purgeBusinessMutation.mutateAsync,
    isPurgingBusiness: purgeBusinessMutation.isPending,
    createBusiness: createBusinessMutation.mutateAsync,
    isCreatingBusiness: createBusinessMutation.isPending,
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
    updatePlan: updatePlanMutation.mutateAsync,
    isUpdatingPlan: updatePlanMutation.isPending,
    assignPlan: assignPlanMutation.mutateAsync,
    isAssigningPlan: assignPlanMutation.isPending,
  };
}
