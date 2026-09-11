import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { otherApi } from '../api/other.api';
import {
  AgencyInquiry as OtherInquiry,
  AgencyInquiryStatus as OtherInquiryStatus,
  AgencyService as OtherService,
} from '../types';

export function useOther() {
  const queryClient = useQueryClient();

  // Queries
  const inquiriesQuery = useQuery({
    queryKey: ['other-inquiries'],
    queryFn: otherApi.getInquiries,
  });

  const servicesQuery = useQuery({
    queryKey: ['other-services'],
    queryFn: otherApi.getServices,
  });

  const analyticsQuery = useQuery({
    queryKey: ['other-analytics'],
    queryFn: () => otherApi.getAnalytics('today'),
  });

  // Mutations - Inquiries
  const updateInquiryStatusMutation = useMutation({
    mutationFn: ({ id, status }: { id: string; status: OtherInquiryStatus }) =>
      otherApi.updateInquiryStatus(id, status),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['other-inquiries'] });
      queryClient.invalidateQueries({ queryKey: ['other-analytics'] });
    },
  });

  const updateInquiryNotesMutation = useMutation({
    mutationFn: ({ id, notes }: { id: string; notes: string }) =>
      otherApi.updateInquiryNotes(id, notes),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['other-inquiries'] });
    },
  });

  const createInquiryMutation = useMutation({
    mutationFn: (
      data: Omit<OtherInquiry, 'id' | 'inquiryNumber' | 'createdAt' | 'lastContactDate'>
    ) => otherApi.createInquiry(data),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['other-inquiries'] });
      queryClient.invalidateQueries({ queryKey: ['other-analytics'] });
    },
  });

  // Mutations - Services
  const createServiceMutation = useMutation({
    mutationFn: (data: Omit<OtherService, 'id'>) => otherApi.createService(data),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['other-services'] });
    },
  });

  const updateServiceMutation = useMutation({
    mutationFn: ({ id, updates }: { id: string; updates: Partial<OtherService> }) =>
      otherApi.updateService(id, updates),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['other-services'] });
    },
  });

  const deleteServiceMutation = useMutation({
    mutationFn: (id: string) => otherApi.deleteService(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['other-services'] });
    },
  });

  return {
    // Queries
    inquiries: inquiriesQuery.data || [],
    services: servicesQuery.data || [],
    analytics: analyticsQuery.data,
    isLoading: inquiriesQuery.isLoading || servicesQuery.isLoading,
    isError: inquiriesQuery.isError || servicesQuery.isError,

    // Mutation functions
    updateInquiryStatus: (id: string, status: OtherInquiryStatus) =>
      updateInquiryStatusMutation.mutateAsync({ id, status }),
    updateInquiryNotes: (id: string, notes: string) =>
      updateInquiryNotesMutation.mutateAsync({ id, notes }),
    createInquiry: (
      data: Omit<OtherInquiry, 'id' | 'inquiryNumber' | 'createdAt' | 'lastContactDate'>
    ) => createInquiryMutation.mutateAsync(data),

    createService: (data: Omit<OtherService, 'id'>) =>
      createServiceMutation.mutateAsync(data),
    updateService: (id: string, updates: Partial<OtherService>) =>
      updateServiceMutation.mutateAsync({ id, updates }),
    deleteService: (id: string) => deleteServiceMutation.mutateAsync(id),

    // Loading states
    isUpdatingStatus: updateInquiryStatusMutation.isPending,
  };
}
