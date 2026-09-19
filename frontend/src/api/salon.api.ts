import { SalonBooking, SalonService, SalonStaff, SalonBookingStatus } from '../types';

export const salonApi = {
  // Bookings
  getBookings: async (): Promise<SalonBooking[]> => {
    return [];
  },

  getBookingById: async (_id: string): Promise<SalonBooking | undefined> => {
    return undefined;
  },

  updateBookingStatus: async (_id: string, _status: SalonBookingStatus): Promise<SalonBooking> => {
    throw new Error('Salon vertical is not enabled for this workspace.');
  },

  rescheduleBooking: async (_id: string, _date: string, _time: string): Promise<SalonBooking> => {
    throw new Error('Salon vertical is not enabled for this workspace.');
  },

  createBooking: async (_data: Omit<SalonBooking, 'id' | 'bookingNumber'>): Promise<SalonBooking> => {
    throw new Error('Salon vertical is not enabled for this workspace.');
  },

  // Services
  getServices: async (): Promise<SalonService[]> => {
    return [];
  },

  createService: async (_service: Omit<SalonService, 'id'>): Promise<SalonService> => {
    throw new Error('Salon vertical is not enabled for this workspace.');
  },

  updateService: async (_id: string, _updates: Partial<SalonService>): Promise<SalonService> => {
    throw new Error('Salon vertical is not enabled for this workspace.');
  },

  deleteService: async (_id: string): Promise<void> => {
    throw new Error('Salon vertical is not enabled for this workspace.');
  },

  // Staff
  getStaff: async (): Promise<SalonStaff[]> => {
    return [];
  },
};

