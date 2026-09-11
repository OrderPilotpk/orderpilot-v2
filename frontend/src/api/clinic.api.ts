import {
  ClinicAppointment,
  ClinicAppointmentStatus,
  ClinicService,
  ClinicStaff,
} from '../types';

let mockAppointments: ClinicAppointment[] = [
  {
    id: 'apt_301',
    appointmentNumber: 'APT-301',
    customerId: 'cust_1',
    customerName: 'Sara Ahmed',
    customerPhone: '+92 300 1234567',
    area: 'Qasimabad',
    serviceId: 'srv_cl_1',
    serviceName: 'Dental Consultation',
    staffId: 'doc_1',
    staffName: 'Dr. Ahmed Raza',
    date: '2026-03-08',
    time: '04:30 PM',
    durationMinutes: 30,
    price: 1500,
    status: 'confirmed',
    notes: 'Slight tooth sensitivity on upper right molar',
    source: 'whatsapp',
  },
  {
    id: 'apt_302',
    appointmentNumber: 'APT-302',
    customerId: 'cust_2',
    customerName: 'Bilal Khan',
    customerPhone: '+92 321 7654321',
    area: 'Saddar',
    serviceId: 'srv_cl_2',
    serviceName: 'Teeth Cleaning',
    staffId: 'doc_3',
    staffName: 'Dr. Fahad Mustafa',
    date: '2026-03-08',
    time: '05:15 PM',
    durationMinutes: 45,
    price: 3500,
    status: 'pending',
    notes: 'First time visit, requested evening slot',
    source: 'whatsapp',
  },
  {
    id: 'apt_303',
    appointmentNumber: 'APT-303',
    customerId: 'cust_3',
    customerName: 'Zainab Tariq',
    customerPhone: '+92 333 9876543',
    area: 'Latifabad Unit 7',
    serviceId: 'srv_cl_3',
    serviceName: 'Ultrasonic Scaling',
    staffId: 'doc_1',
    staffName: 'Dr. Ahmed Raza',
    date: '2026-03-08',
    time: '02:00 PM',
    durationMinutes: 60,
    price: 5000,
    status: 'checked_in',
    notes: 'Patient waiting in reception',
    source: 'manual',
  },
  {
    id: 'apt_304',
    appointmentNumber: 'APT-304',
    customerId: 'cust_4',
    customerName: 'Usman Farooq',
    customerPhone: '+92 312 4567890',
    area: 'Citizen Colony',
    serviceId: 'srv_cl_5',
    serviceName: 'Follow-up Visit',
    staffId: 'doc_2',
    staffName: 'Dr. Ayesha Siddiqui',
    date: '2026-03-08',
    time: '11:30 AM',
    durationMinutes: 20,
    price: 800,
    status: 'completed',
    notes: 'Recovery looking good, recommended soft brush',
    source: 'whatsapp',
  },
  {
    id: 'apt_305',
    appointmentNumber: 'APT-305',
    customerId: 'cust_5',
    customerName: 'Hina Shah',
    customerPhone: '+92 345 6789012',
    area: 'Autobahn Road',
    serviceId: 'srv_cl_4',
    serviceName: 'Laser Whitening Consultation',
    staffId: 'doc_2',
    staffName: 'Dr. Ayesha Siddiqui',
    date: '2026-03-07',
    time: '03:00 PM',
    durationMinutes: 30,
    price: 2000,
    status: 'cancelled',
    notes: 'Rescheduled to next week due to travel',
    source: 'whatsapp',
  },
];

let mockServices: ClinicService[] = [
  {
    id: 'srv_cl_1',
    name: 'Dental Consultation',
    category: 'General',
    price: 1500,
    durationMinutes: 30,
    description: 'Comprehensive oral examination, digital teeth checkup & dental hygiene advice',
    isActive: true,
    staffIds: ['doc_1', 'doc_2'],
  },
  {
    id: 'srv_cl_2',
    name: 'Teeth Cleaning',
    category: 'Preventative',
    price: 3500,
    durationMinutes: 45,
    description: 'Professional plaque removal, surface stain polishing & fluoride rinse',
    isActive: true,
    staffIds: ['doc_1', 'doc_3'],
  },
  {
    id: 'srv_cl_3',
    name: 'Ultrasonic Scaling',
    category: 'Preventative',
    price: 5000,
    durationMinutes: 60,
    description: 'Deep ultrasonic tartar and calculus removal for healthy gums and freshened breath',
    isActive: true,
    staffIds: ['doc_1', 'doc_3'],
  },
  {
    id: 'srv_cl_4',
    name: 'Laser Whitening Consultation',
    category: 'Cosmetic',
    price: 2000,
    durationMinutes: 30,
    description: 'Shade assessment, enamel safety evaluation and cosmetic treatment options',
    isActive: true,
    staffIds: ['doc_2'],
  },
  {
    id: 'srv_cl_5',
    name: 'Follow-up Visit',
    category: 'General',
    price: 800,
    durationMinutes: 20,
    description: 'Routine progress inspection and post-procedure checkup',
    isActive: true,
    staffIds: ['doc_1', 'doc_2', 'doc_3'],
  },
];

let mockStaff: ClinicStaff[] = [
  {
    id: 'doc_1',
    name: 'Dr. Ahmed Raza',
    role: 'Lead Dental Surgeon',
    phone: '+92 301 5551234',
    rating: 4.9,
    isAvailable: true,
  },
  {
    id: 'doc_2',
    name: 'Dr. Ayesha Siddiqui',
    role: 'Consultant Orthodontist',
    phone: '+92 302 5554321',
    rating: 4.8,
    isAvailable: true,
  },
  {
    id: 'doc_3',
    name: 'Dr. Fahad Mustafa',
    role: 'Senior Dental Hygienist',
    phone: '+92 303 5558765',
    rating: 4.7,
    isAvailable: true,
  },
];

export const clinicApi = {
  getAppointments: async (): Promise<ClinicAppointment[]> => {
    return [...mockAppointments];
  },

  updateAppointmentStatus: async (
    id: string,
    status: ClinicAppointmentStatus
  ): Promise<ClinicAppointment> => {
    const apt = mockAppointments.find((a) => a.id === id);
    if (!apt) throw new Error(`Appointment ${id} not found`);
    apt.status = status;
    return { ...apt };
  },

  rescheduleAppointment: async (
    id: string,
    date: string,
    time: string
  ): Promise<ClinicAppointment> => {
    const apt = mockAppointments.find((a) => a.id === id);
    if (!apt) throw new Error(`Appointment ${id} not found`);
    apt.date = date;
    apt.time = time;
    return { ...apt };
  },

  createAppointment: async (
    data: Omit<ClinicAppointment, 'id' | 'appointmentNumber'>
  ): Promise<ClinicAppointment> => {
    const newApt: ClinicAppointment = {
      ...data,
      id: `apt_${Date.now()}`,
      appointmentNumber: `APT-${Math.floor(100 + Math.random() * 900)}`,
    };
    mockAppointments = [newApt, ...mockAppointments];
    return newApt;
  },

  getServices: async (): Promise<ClinicService[]> => {
    return [...mockServices];
  },

  createService: async (data: Omit<ClinicService, 'id'>): Promise<ClinicService> => {
    const newService: ClinicService = {
      ...data,
      id: `srv_cl_${Date.now()}`,
    };
    mockServices = [...mockServices, newService];
    return newService;
  },

  updateService: async (
    id: string,
    updates: Partial<ClinicService>
  ): Promise<ClinicService> => {
    const idx = mockServices.findIndex((s) => s.id === id);
    if (idx === -1) throw new Error(`Service ${id} not found`);
    mockServices[idx] = { ...mockServices[idx], ...updates };
    return { ...mockServices[idx] };
  },

  deleteService: async (id: string): Promise<boolean> => {
    mockServices = mockServices.filter((s) => s.id !== id);
    return true;
  },

  getStaff: async (): Promise<ClinicStaff[]> => {
    return [...mockStaff];
  },

  getAnalytics: async (timeframe: 'today' | '7days' | '30days' = 'today') => {
    return {
      appointmentsCount: 18,
      customersCount: 14,
      completedCount: 11,
      cancellationRate: 5.5,
      timeline: [
        { day: 'Mon', count: 12, revenue: 19500 },
        { day: 'Tue', count: 15, revenue: 24000 },
        { day: 'Wed', count: 14, revenue: 21500 },
        { day: 'Thu', count: 18, revenue: 29000 },
        { day: 'Fri', count: 22, revenue: 38500 },
        { day: 'Sat', count: 26, revenue: 46000 },
        { day: 'Sun', count: 10, revenue: 15000 },
      ],
      topServices: [
        { name: 'Teeth Cleaning', count: 48, revenue: 168000 },
        { name: 'Dental Consultation', count: 42, revenue: 63000 },
        { name: 'Ultrasonic Scaling', count: 28, revenue: 140000 },
        { name: 'Laser Whitening', count: 16, revenue: 32000 },
        { name: 'Follow-up Visit', count: 24, revenue: 19200 },
      ],
      aiConversations: 68,
      aiHandledPct: 91,
      staffTakeoverPct: 9,
    };
  },
};

export {
  mockAppointments as mockClinicAppointments,
  mockServices as mockClinicServices,
  mockStaff as mockClinicStaff,
};
