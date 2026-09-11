import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { salonApi } from '../api/salon.api';
import { SalonBookingStatus, SalonBooking, SalonService } from '../types';

export function useSalon() {
  const queryClient = useQueryClient();

  const bookingsQuery = useQuery({
    queryKey: ['salon-bookings'],
    queryFn: salonApi.getBookings,
  });

  const servicesQuery = useQuery({
    queryKey: ['salon-services'],
    queryFn: salonApi.getServices,
  });

  const staffQuery = useQuery({
    queryKey: ['salon-staff'],
    queryFn: salonApi.getStaff,
  });

  const updateBookingStatusMutation = useMutation({
    mutationFn: ({ id, status }: { id: string; status: SalonBookingStatus }) =>
      salonApi.updateBookingStatus(id, status),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['salon-bookings'] });
    },
  });

  const rescheduleBookingMutation = useMutation({
    mutationFn: ({ id, date, time }: { id: string; date: string; time: string }) =>
      salonApi.rescheduleBooking(id, date, time),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['salon-bookings'] });
    },
  });

  const createBookingMutation = useMutation({
    mutationFn: (data: Omit<SalonBooking, 'id' | 'bookingNumber'>) =>
      salonApi.createBooking(data),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['salon-bookings'] });
    },
  });

  const createServiceMutation = useMutation({
    mutationFn: (data: Omit<SalonService, 'id'>) => salonApi.createService(data),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['salon-services'] });
    },
  });

  const updateServiceMutation = useMutation({
    mutationFn: ({ id, updates }: { id: string; updates: Partial<SalonService> }) =>
      salonApi.updateService(id, updates),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['salon-services'] });
    },
  });

  const deleteServiceMutation = useMutation({
    mutationFn: (id: string) => salonApi.deleteService(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['salon-services'] });
    },
  });

  return {
    bookings: bookingsQuery.data ?? [],
    services: servicesQuery.data ?? [],
    staff: staffQuery.data ?? [],
    isLoading: bookingsQuery.isLoading || servicesQuery.isLoading || staffQuery.isLoading,
    updateBookingStatus: updateBookingStatusMutation.mutateAsync,
    rescheduleBooking: rescheduleBookingMutation.mutateAsync,
    createBooking: createBookingMutation.mutateAsync,
    createService: createServiceMutation.mutateAsync,
    updateService: updateServiceMutation.mutateAsync,
    deleteService: deleteServiceMutation.mutateAsync,
  };
}
