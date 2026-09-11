import {
  AgencyInquiry as OtherInquiry,
  AgencyInquiryStatus as OtherInquiryStatus,
  AgencyService as OtherService,
} from '../types';

let mockInquiries: OtherInquiry[] = [
  {
    id: 'inq_ot_1',
    inquiryNumber: 'INQ-OT-1',
    customerId: 'cust_1',
    customerName: 'Tariq Mehmood',
    customerPhone: '+92 301 9876543',
    customerEmail: 'tariq.mehmood@gmail.com',
    serviceId: 'srv_ot_1',
    serviceName: 'AC Repair & Servicing',
    messageSummary: 'Split AC thanda nhi kr raha, gas leak ya servicing check kar dein (Latifabad Unit 8)',
    source: 'whatsapp',
    status: 'new',
    lastContactDate: '5 min ago',
    createdAt: '2026-03-08 17:30',
    notes: 'Customer requested technician visit today before 7 PM if possible.',
  },
  {
    id: 'inq_ot_2',
    inquiryNumber: 'INQ-OT-2',
    customerId: 'cust_2',
    customerName: 'Ayesha Noor',
    customerPhone: '+92 322 1234567',
    customerEmail: 'ayesha.noor@hotmail.com',
    serviceId: 'srv_ot_2',
    serviceName: 'Refrigerator Repair',
    messageSummary: 'Deep freezer cooling coil leakage and excess ice build-up in freezer compartment',
    source: 'whatsapp',
    status: 'contacted',
    lastContactDate: '45 min ago',
    createdAt: '2026-03-08 16:15',
    notes: 'Informed client about diagnostic charge. Follow-up scheduled for afternoon.',
  },
  {
    id: 'inq_ot_3',
    inquiryNumber: 'INQ-OT-3',
    customerId: 'cust_3',
    customerName: 'Kamran Shah',
    customerPhone: '+92 333 7654321',
    customerEmail: 'kamran.shah@yahoo.com',
    serviceId: 'srv_ot_3',
    serviceName: 'Washing Machine Repair',
    messageSummary: 'Automatic washer spinning drum vibrating excessively during rinse cycle',
    source: 'whatsapp',
    status: 'qualified',
    lastContactDate: '2 hours ago',
    createdAt: '2026-03-08 14:20',
    notes: 'Technician confirmed drum bearing replacement is needed. Parts arranged.',
  },
  {
    id: 'inq_ot_4',
    inquiryNumber: 'INQ-OT-4',
    customerId: 'cust_4',
    customerName: 'Zain Malik',
    customerPhone: '+92 313 4567890',
    customerEmail: 'zain@malikenterprises.pk',
    serviceId: 'srv_ot_4',
    serviceName: 'General Inspection',
    messageSummary: 'Full home appliance electrical checkup and circuit safety test',
    source: 'manual',
    status: 'closed',
    lastContactDate: 'Yesterday',
    createdAt: '2026-03-06 10:00',
    notes: 'Inspection complete. Diagnostic report handed to client.',
  },
  {
    id: 'inq_ot_5',
    inquiryNumber: 'INQ-OT-5',
    customerId: 'cust_5',
    customerName: 'Saira Bano',
    customerPhone: '+92 346 2345678',
    customerEmail: 'saira.bano@gmail.com',
    serviceId: 'srv_ot_5',
    serviceName: 'Home Diagnostic Visit',
    messageSummary: 'Water dispenser compressor replacement quotation',
    source: 'whatsapp',
    status: 'lost',
    lastContactDate: '3 days ago',
    createdAt: '2026-03-04 12:00',
    notes: 'Client decided to purchase a new appliance instead of repairing old model.',
  },
];

let mockServices: OtherService[] = [
  {
    id: 'srv_ot_1',
    name: 'AC Repair & Servicing',
    description: 'Split and window air conditioner gas refilling, coil cleaning, and compressor diagnostics.',
    startingPrice: 2500,
    turnaroundTime: 'Same Day',
    faqNotes: 'Includes pressure test, filter cleaning, and 1-month service check warranty.',
    isActive: true,
  },
  {
    id: 'srv_ot_2',
    name: 'Refrigerator Repair',
    description: 'Thermostat replacement, cooling leak repairs, and inverter board troubleshooting.',
    startingPrice: 3000,
    turnaroundTime: '1-2 Days',
    faqNotes: 'Diagnostic fee applies if repair is not carried out.',
    isActive: true,
  },
  {
    id: 'srv_ot_3',
    name: 'Washing Machine Repair',
    description: 'Drum bearing replacement, motor repair, and drain pump unblocking for top/front load.',
    startingPrice: 2000,
    turnaroundTime: 'Same Day',
    faqNotes: 'Spare parts billed separately upon customer approval.',
    isActive: true,
  },
  {
    id: 'srv_ot_4',
    name: 'General Inspection',
    description: 'Comprehensive electrical and appliance fault diagnosis before initiating repair work.',
    startingPrice: 1000,
    turnaroundTime: '2-3 Hours',
    faqNotes: 'Inspection charge is adjusted into final bill if repair is booked.',
    isActive: true,
  },
  {
    id: 'srv_ot_5',
    name: 'Home Diagnostic Visit',
    description: 'On-site technician visit across Hyderabad for direct appliance problem evaluation.',
    startingPrice: 800,
    turnaroundTime: 'Scheduled Slot',
    faqNotes: 'Available across Latifabad, Qasimabad, and Autobahn Road.',
    isActive: true,
  },
];

export const otherApi = {
  getInquiries: async (): Promise<OtherInquiry[]> => {
    return [...mockInquiries];
  },

  updateInquiryStatus: async (
    id: string,
    status: OtherInquiryStatus
  ): Promise<OtherInquiry> => {
    const inq = mockInquiries.find((i) => i.id === id);
    if (!inq) throw new Error(`Inquiry ${id} not found`);
    inq.status = status;
    inq.lastContactDate = 'Just now';
    return { ...inq };
  },

  updateInquiryNotes: async (
    id: string,
    notes: string
  ): Promise<OtherInquiry> => {
    const inq = mockInquiries.find((i) => i.id === id);
    if (!inq) throw new Error(`Inquiry ${id} not found`);
    inq.notes = notes;
    return { ...inq };
  },

  createInquiry: async (
    data: Omit<OtherInquiry, 'id' | 'inquiryNumber' | 'createdAt' | 'lastContactDate'>
  ): Promise<OtherInquiry> => {
    const count = mockInquiries.length + 1;
    const newInq: OtherInquiry = {
      ...data,
      id: `inq_ot_${Date.now()}`,
      inquiryNumber: `INQ-OT-${count}`,
      createdAt: new Date().toISOString().replace('T', ' ').slice(0, 16),
      lastContactDate: 'Just now',
    };
    mockInquiries.unshift(newInq);
    return newInq;
  },

  getServices: async (): Promise<OtherService[]> => {
    return [...mockServices];
  },

  createService: async (data: Omit<OtherService, 'id'>): Promise<OtherService> => {
    const newService: OtherService = {
      ...data,
      id: `srv_ot_${Date.now()}`,
    };
    mockServices.push(newService);
    return newService;
  },

  updateService: async (
    id: string,
    updates: Partial<OtherService>
  ): Promise<OtherService> => {
    const index = mockServices.findIndex((s) => s.id === id);
    if (index === -1) throw new Error(`Service ${id} not found`);
    mockServices[index] = { ...mockServices[index], ...updates };
    return { ...mockServices[index] };
  },

  deleteService: async (id: string): Promise<boolean> => {
    mockServices = mockServices.filter((s) => s.id !== id);
    return true;
  },

  getAnalytics: async (timeframe: 'today' | '7days' | '30days' = 'today') => {
    const factor = timeframe === '30days' ? 4 : timeframe === '7days' ? 2 : 1;
    return {
      newInquiriesCount: 6 * factor,
      customersCount: 24 * factor,
      qualifiedCount: 14 * factor,
      closedCount: 8 * factor,
      timeline: [
        { day: 'Mon', count: 5, qualified: 3 },
        { day: 'Tue', count: 7, qualified: 5 },
        { day: 'Wed', count: 6, qualified: 4 },
        { day: 'Thu', count: 9, qualified: 7 },
        { day: 'Fri', count: 11, qualified: 8 },
        { day: 'Sat', count: 8, qualified: 6 },
        { day: 'Sun', count: 4, qualified: 3 },
      ],
      topServices: [
        { name: 'AC Repair & Servicing', count: 22 * factor, share: 40 },
        { name: 'Washing Machine', count: 14 * factor, share: 25 },
        { name: 'Refrigerator Repair', count: 11 * factor, share: 20 },
        { name: 'General Inspection', count: 5 * factor, share: 9 },
        { name: 'Home Diagnostic Visit', count: 3 * factor, share: 6 },
      ],
      aiConversations: 52 * factor,
      aiHandledPct: 85,
      humanTakeoverPct: 15,
    };
  },
};

export {
  mockInquiries as mockOtherInquiries,
  mockServices as mockOtherServices,
};
