import { SalonBooking, SalonService, SalonStaff, SalonBookingStatus } from '../types';
import { mockSalonBookings, mockSalonServices, mockSalonStaff } from '../mocks/mockData';

let bookingsStore = [...mockSalonBookings];
let servicesStore = [...mockSalonServices];
let staffStore = [...mockSalonStaff];

export const salonApi = {
  // Bookings
  getBookings: async (): Promise<SalonBooking[]> => {
    await new Promise((r) => setTimeout(r, 60));
    return [...bookingsStore];
  },

  getBookingById: async (id: string): Promise<SalonBooking | undefined> => {
    await new Promise((r) => setTimeout(r, 30));
    return bookingsStore.find((b) => b.id === id);
  },

  updateBookingStatus: async (id: string, status: SalonBookingStatus): Promise<SalonBooking> => {
    await new Promise((r) => setTimeout(r, 70));
    const booking = bookingsStore.find((b) => b.id === id);
    if (!booking) throw new Error('Booking not found');
    booking.status = status;
    return { ...booking };
  },

  rescheduleBooking: async (id: string, date: string, time: string): Promise<SalonBooking> => {
    await new Promise((r) => setTimeout(r, 70));
    const booking = bookingsStore.find((b) => b.id === id);
    if (!booking) throw new Error('Booking not found');
    booking.date = date;
    booking.time = time;
    return { ...booking };
  },

  createBooking: async (data: Omit<SalonBooking, 'id' | 'bookingNumber'>): Promise<SalonBooking> => {
    await new Promise((r) => setTimeout(r, 90));
    const created: SalonBooking = {
      ...data,
      id: `bk_${Date.now()}`,
      bookingNumber: `#BK-${Math.floor(8000 + Math.random() * 999)}`,
    };
    bookingsStore = [created, ...bookingsStore];
    return created;
  },

  // Services
  getServices: async (): Promise<SalonService[]> => {
    await new Promise((r) => setTimeout(r, 50));
    return [...servicesStore];
  },

  createService: async (service: Omit<SalonService, 'id'>): Promise<SalonService> => {
    await new Promise((r) => setTimeout(r, 80));
    const created: SalonService = {
      ...service,
      id: `srv_${Date.now()}`,
    };
    servicesStore = [created, ...servicesStore];
    return created;
  },

  updateService: async (id: string, updates: Partial<SalonService>): Promise<SalonService> => {
    await new Promise((r) => setTimeout(r, 70));
    const idx = servicesStore.findIndex((s) => s.id === id);
    if (idx === -1) throw new Error('Service not found');
    servicesStore[idx] = { ...servicesStore[idx], ...updates };
    return { ...servicesStore[idx] };
  },

  deleteService: async (id: string): Promise<void> => {
    await new Promise((r) => setTimeout(r, 50));
    servicesStore = servicesStore.filter((s) => s.id !== id);
  },

  // Staff
  getStaff: async (): Promise<SalonStaff[]> => {
    await new Promise((r) => setTimeout(r, 40));
    return [...staffStore];
  },
};
