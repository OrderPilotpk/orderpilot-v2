import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { clinicApi } from '../api/clinic.api';
import {
  ClinicAppointment,
  ClinicAppointmentStatus,
  ClinicService,
} from '../types';

export function useClinic() {
  const queryClient = useQueryClient();

  // Queries
  const appointmentsQuery = useQuery({
    queryKey: ['clinic-appointments'],
    queryFn: clinicApi.getAppointments,
  });

  const servicesQuery = useQuery({
    queryKey: ['clinic-services'],
    queryFn: clinicApi.getServices,
  });

  const staffQuery = useQuery({
    queryKey: ['clinic-staff'],
    queryFn: clinicApi.getStaff,
  });

  const analyticsQuery = useQuery({
    queryKey: ['clinic-analytics'],
    queryFn: () => clinicApi.getAnalytics('today'),
  });

  // Mutations - Appointments
  const updateAppointmentStatusMutation = useMutation({
    mutationFn: ({ id, status }: { id: string; status: ClinicAppointmentStatus }) =>
      clinicApi.updateAppointmentStatus(id, status),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['clinic-appointments'] });
      queryClient.invalidateQueries({ queryKey: ['clinic-analytics'] });
    },
  });

  const rescheduleAppointmentMutation = useMutation({
    mutationFn: ({ id, date, time }: { id: string; date: string; time: string }) =>
      clinicApi.rescheduleAppointment(id, date, time),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['clinic-appointments'] });
    },
  });

  const createAppointmentMutation = useMutation({
    mutationFn: (data: Omit<ClinicAppointment, 'id' | 'appointmentNumber'>) =>
      clinicApi.createAppointment(data),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['clinic-appointments'] });
      queryClient.invalidateQueries({ queryKey: ['clinic-analytics'] });
    },
  });

  // Mutations - Services
  const createServiceMutation = useMutation({
    mutationFn: (data: Omit<ClinicService, 'id'>) => clinicApi.createService(data),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['clinic-services'] });
    },
  });

  const updateServiceMutation = useMutation({
    mutationFn: ({ id, updates }: { id: string; updates: Partial<ClinicService> }) =>
      clinicApi.updateService(id, updates),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['clinic-services'] });
    },
  });

  const deleteServiceMutation = useMutation({
    mutationFn: (id: string) => clinicApi.deleteService(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['clinic-services'] });
    },
  });

  return {
    appointments: appointmentsQuery.data ?? [],
    services: servicesQuery.data ?? [],
    staff: staffQuery.data ?? [],
    analytics: analyticsQuery.data,
    isLoading:
      appointmentsQuery.isLoading ||
      servicesQuery.isLoading ||
      staffQuery.isLoading ||
      analyticsQuery.isLoading,
    updateAppointmentStatus: updateAppointmentStatusMutation.mutateAsync,
    rescheduleAppointment: rescheduleAppointmentMutation.mutateAsync,
    createAppointment: createAppointmentMutation.mutateAsync,
    createService: createServiceMutation.mutateAsync,
    updateService: updateServiceMutation.mutateAsync,
    deleteService: deleteServiceMutation.mutateAsync,
  };
}
