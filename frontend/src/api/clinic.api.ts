import {
  ClinicAppointment,
  ClinicAppointmentStatus,
  ClinicService,
  ClinicStaff,
} from '../types';

export const clinicApi = {
  // Appointments API
  getAppointments: async (): Promise<ClinicAppointment[]> => {
    return [];
  },

  getAppointmentById: async (_id: string): Promise<ClinicAppointment | undefined> => {
    return undefined;
  },

  updateAppointmentStatus: async (
    _id: string,
    _status: ClinicAppointmentStatus
  ): Promise<ClinicAppointment> => {
    throw new Error('Clinic vertical is not enabled for this workspace.');
  },

  createAppointment: async (
    _data: Omit<ClinicAppointment, 'id' | 'appointmentNumber'>
  ): Promise<ClinicAppointment> => {
    throw new Error('Clinic vertical is not enabled for this workspace.');
  },

  rescheduleAppointment: async (
    _id: string,
    _date: string,
    _time: string
  ): Promise<ClinicAppointment> => {
    throw new Error('Clinic vertical is not enabled for this workspace.');
  },

  // Services API
  getServices: async (): Promise<ClinicService[]> => {
    return [];
  },

  getServiceById: async (_id: string): Promise<ClinicService | undefined> => {
    return undefined;
  },

  createService: async (
    _data: Omit<ClinicService, 'id'>
  ): Promise<ClinicService> => {
    throw new Error('Clinic vertical is not enabled for this workspace.');
  },

  updateService: async (
    _id: string,
    _updates: Partial<ClinicService>
  ): Promise<ClinicService> => {
    throw new Error('Clinic vertical is not enabled for this workspace.');
  },

  deleteService: async (_id: string): Promise<void> => {
    throw new Error('Clinic vertical is not enabled for this workspace.');
  },

  // Staff (Doctors) API
  getStaff: async (): Promise<ClinicStaff[]> => {
    return [];
  },

  getStaffById: async (_id: string): Promise<ClinicStaff | undefined> => {
    return undefined;
  },

  createStaff: async (
    _data: Omit<ClinicStaff, 'id'>
  ): Promise<ClinicStaff> => {
    throw new Error('Clinic vertical is not enabled for this workspace.');
  },

  updateStaff: async (
    _id: string,
    _updates: Partial<ClinicStaff>
  ): Promise<ClinicStaff> => {
    throw new Error('Clinic vertical is not enabled for this workspace.');
  },

  deleteStaff: async (_id: string): Promise<void> => {
    throw new Error('Clinic vertical is not enabled for this workspace.');
  },

  // Analytics API
  getAnalytics: async (_timeframe?: string) => {
    return {
      timeline: [] as Array<{ day: string; count: number; revenue: number }>,
      topServices: [] as Array<{ name: string; count: number; revenue: number }>,
      aiHandledPct: 0,
      staffTakeoverPct: 0,
      appointmentsCount: 0,
      customersCount: 0,
      completedCount: 0,
      cancellationRate: 0,
      kpis: {
        totalAppointments: 0,
        appointmentsTrend: '+0%',
        patientsServed: 0,
        patientsTrend: '+0%',
        revenue: 0,
        revenueTrend: '+0%',
        completedRate: '0%',
        completedTrend: '+0%',
      },
      chartData: [] as Array<{ name: string; value: number }>,
      doctorStats: [] as Array<{ name: string; count: number }>,
      serviceDistribution: [] as Array<{ name: string; value: number }>,
    };
  },
};
