import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { agencyApi } from '../api/agency.api';
import {
  AgencyInquiry,
  AgencyInquiryStatus,
  AgencyService,
} from '../types';

export function useAgency() {
  const queryClient = useQueryClient();

  // Queries
  const inquiriesQuery = useQuery({
    queryKey: ['agency-inquiries'],
    queryFn: agencyApi.getInquiries,
  });

  const servicesQuery = useQuery({
    queryKey: ['agency-services'],
    queryFn: agencyApi.getServices,
  });

  const analyticsQuery = useQuery({
    queryKey: ['agency-analytics'],
    queryFn: () => agencyApi.getAnalytics('today'),
  });

  // Mutations - Inquiries
  const updateInquiryStatusMutation = useMutation({
    mutationFn: ({ id, status }: { id: string; status: AgencyInquiryStatus }) =>
      agencyApi.updateInquiryStatus(id, status),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['agency-inquiries'] });
      queryClient.invalidateQueries({ queryKey: ['agency-analytics'] });
    },
  });

  const updateInquiryNotesMutation = useMutation({
    mutationFn: ({ id, notes }: { id: string; notes: string }) =>
      agencyApi.updateInquiryNotes(id, notes),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['agency-inquiries'] });
    },
  });

  const createInquiryMutation = useMutation({
    mutationFn: (
      data: Omit<AgencyInquiry, 'id' | 'inquiryNumber' | 'createdAt' | 'lastContactDate'>
    ) => agencyApi.createInquiry(data),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['agency-inquiries'] });
      queryClient.invalidateQueries({ queryKey: ['agency-analytics'] });
    },
  });

  // Mutations - Services
  const createServiceMutation = useMutation({
    mutationFn: (data: Omit<AgencyService, 'id'>) => agencyApi.createService(data),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['agency-services'] });
    },
  });

  const updateServiceMutation = useMutation({
    mutationFn: ({ id, updates }: { id: string; updates: Partial<AgencyService> }) =>
      agencyApi.updateService(id, updates),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['agency-services'] });
    },
  });

  const deleteServiceMutation = useMutation({
    mutationFn: (id: string) => agencyApi.deleteService(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['agency-services'] });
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
    updateInquiryStatus: (id: string, status: AgencyInquiryStatus) =>
      updateInquiryStatusMutation.mutateAsync({ id, status }),
    updateInquiryNotes: (id: string, notes: string) =>
      updateInquiryNotesMutation.mutateAsync({ id, notes }),
    createInquiry: (
      data: Omit<AgencyInquiry, 'id' | 'inquiryNumber' | 'createdAt' | 'lastContactDate'>
    ) => createInquiryMutation.mutateAsync(data),

    createService: (data: Omit<AgencyService, 'id'>) =>
      createServiceMutation.mutateAsync(data),
    updateService: (id: string, updates: Partial<AgencyService>) =>
      updateServiceMutation.mutateAsync({ id, updates }),
    deleteService: (id: string) => deleteServiceMutation.mutateAsync(id),

    // Loading states
    isUpdatingStatus: updateInquiryStatusMutation.isPending,
  };
}
