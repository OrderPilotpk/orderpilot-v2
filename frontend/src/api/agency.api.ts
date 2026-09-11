import {
  AgencyInquiry,
  AgencyInquiryStatus,
  AgencyService,
} from '../types';

let mockInquiries: AgencyInquiry[] = [
  {
    id: 'inq_501',
    inquiryNumber: 'INQ-201',
    customerId: 'cust_1',
    customerName: 'Ahmed Raza',
    customerPhone: '+92 300 2345678',
    customerEmail: 'ahmed@horizonventures.pk',
    serviceId: 'srv_ag_1',
    serviceName: 'Website Development',
    messageSummary: 'Needs 5-page real estate business website with contact form and property showcase',
    source: 'whatsapp',
    status: 'qualified',
    lastContactDate: '12 min ago',
    createdAt: '2026-03-08 16:45',
    notes: 'Client is keen on modern minimalist design. Ready to review portfolio & timeline.',
  },
  {
    id: 'inq_502',
    inquiryNumber: 'INQ-202',
    customerId: 'cust_2',
    customerName: 'Sara Khan',
    customerPhone: '+92 321 8765432',
    customerEmail: 'sara@glamourboutique.pk',
    serviceId: 'srv_ag_4',
    serviceName: 'Ecommerce Development',
    messageSummary: 'Wants online clothing store setup with local payment gateway integration',
    source: 'whatsapp',
    status: 'new',
    lastContactDate: '25 min ago',
    createdAt: '2026-03-08 17:15',
    notes: 'First time inquiry via WhatsApp, requested pricing and timeline packages.',
  },
  {
    id: 'inq_503',
    inquiryNumber: 'INQ-203',
    customerId: 'cust_3',
    customerName: 'Usman Tariq',
    customerPhone: '+92 333 4567890',
    customerEmail: 'usman@logixprime.com',
    serviceId: 'srv_ag_2',
    serviceName: 'Mobile App Development',
    messageSummary: 'Cross-platform Flutter app for on-demand home maintenance services in Hyderabad',
    source: 'whatsapp',
    status: 'contacted',
    lastContactDate: '2 hours ago',
    createdAt: '2026-03-08 14:00',
    notes: 'Shared introductory portfolio deck. Follow-up meeting scheduled for tomorrow.',
  },
  {
    id: 'inq_504',
    inquiryNumber: 'INQ-204',
    customerId: 'cust_4',
    customerName: 'Farhan Ali',
    customerPhone: '+92 312 3456789',
    customerEmail: 'farhan@creativelab.pk',
    serviceId: 'srv_ag_3',
    serviceName: 'UI Design',
    messageSummary: 'Figma design system and web app UI kit for logistics SaaS portal',
    source: 'manual',
    status: 'closed',
    lastContactDate: 'Yesterday',
    createdAt: '2026-03-06 11:30',
    notes: 'Project kickoff confirmed and initial invoice processed. Moved to active design phase.',
  },
  {
    id: 'inq_505',
    inquiryNumber: 'INQ-205',
    customerId: 'cust_5',
    customerName: 'Bilal Sheikh',
    customerPhone: '+92 345 6789012',
    customerEmail: 'bilal@sheikhtraders.com',
    serviceId: 'srv_ag_5',
    serviceName: 'AI Automation',
    messageSummary: 'Custom AI chatbot for CRM data retrieval and automated customer lead capture',
    source: 'whatsapp',
    status: 'lost',
    lastContactDate: '3 days ago',
    createdAt: '2026-03-04 10:00',
    notes: 'Budget constraint. Client opted for a basic third-party plugin for now.',
  },
];

let mockServices: AgencyService[] = [
  {
    id: 'srv_ag_1',
    name: 'Website Development',
    description: 'High-performance responsive business websites built with modern React, Next.js or headless CMS.',
    startingPrice: 75000,
    turnaroundTime: '2-3 weeks',
    faqNotes: 'Includes responsive design, SEO foundation, contact forms, and domain/hosting setup.',
    isActive: true,
  },
  {
    id: 'srv_ag_2',
    name: 'Mobile App Development',
    description: 'Custom iOS & Android mobile applications engineered with React Native and cloud backends.',
    startingPrice: 150000,
    turnaroundTime: '4-6 weeks',
    faqNotes: 'Includes app store submissions, authentication, real-time push notifications, and API architecture.',
    isActive: true,
  },
  {
    id: 'srv_ag_3',
    name: 'UI Design',
    description: 'Intuitive user interface and user experience design with interactive Figma prototypes and design systems.',
    startingPrice: 45000,
    turnaroundTime: '1-2 weeks',
    faqNotes: 'Includes user journey maps, wireframes, high-fidelity mockups, and developer design handoff.',
    isActive: true,
  },
  {
    id: 'srv_ag_4',
    name: 'Ecommerce Development',
    description: 'Custom online storefronts with payment integrations, stock management, and high conversion checkouts.',
    startingPrice: 95000,
    turnaroundTime: '3-4 weeks',
    faqNotes: 'Supports local payment gateways (JazzCash, EasyPaisa, Card) and automated order receipts.',
    isActive: true,
  },
  {
    id: 'srv_ag_5',
    name: 'AI Automation',
    description: 'Automated WhatsApp AI assistants, lead qualification bots, and workflow integrations for modern businesses.',
    startingPrice: 60000,
    turnaroundTime: '1-2 weeks',
    faqNotes: 'Integrates WhatsApp Business Cloud API with structured question/answer knowledge banks.',
    isActive: true,
  },
];

export const agencyApi = {
  getInquiries: async (): Promise<AgencyInquiry[]> => {
    return [...mockInquiries];
  },

  updateInquiryStatus: async (
    id: string,
    status: AgencyInquiryStatus
  ): Promise<AgencyInquiry> => {
    const inq = mockInquiries.find((i) => i.id === id);
    if (!inq) throw new Error(`Inquiry ${id} not found`);
    inq.status = status;
    inq.lastContactDate = 'Just now';
    return { ...inq };
  },

  updateInquiryNotes: async (
    id: string,
    notes: string
  ): Promise<AgencyInquiry> => {
    const inq = mockInquiries.find((i) => i.id === id);
    if (!inq) throw new Error(`Inquiry ${id} not found`);
    inq.notes = notes;
    return { ...inq };
  },

  createInquiry: async (
    data: Omit<AgencyInquiry, 'id' | 'inquiryNumber' | 'createdAt' | 'lastContactDate'>
  ): Promise<AgencyInquiry> => {
    const count = mockInquiries.length + 1;
    const newInq: AgencyInquiry = {
      ...data,
      id: `inq_${Date.now()}`,
      inquiryNumber: `INQ-${200 + count}`,
      createdAt: new Date().toISOString().replace('T', ' ').slice(0, 16),
      lastContactDate: 'Just now',
    };
    mockInquiries.unshift(newInq);
    return newInq;
  },

  getServices: async (): Promise<AgencyService[]> => {
    return [...mockServices];
  },

  createService: async (data: Omit<AgencyService, 'id'>): Promise<AgencyService> => {
    const newService: AgencyService = {
      ...data,
      id: `srv_ag_${Date.now()}`,
    };
    mockServices.push(newService);
    return newService;
  },

  updateService: async (
    id: string,
    updates: Partial<AgencyService>
  ): Promise<AgencyService> => {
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
      newInquiriesCount: 8 * factor,
      customersCount: 19 * factor,
      qualifiedCount: 12 * factor,
      closedCount: 5 * factor,
      timeline: [
        { day: 'Mon', count: 4, qualified: 3 },
        { day: 'Tue', count: 6, qualified: 4 },
        { day: 'Wed', count: 5, qualified: 3 },
        { day: 'Thu', count: 8, qualified: 6 },
        { day: 'Fri', count: 9, qualified: 7 },
        { day: 'Sat', count: 7, qualified: 5 },
        { day: 'Sun', count: 3, qualified: 2 },
      ],
      topServices: [
        { name: 'Website Development', count: 18 * factor, share: 38 },
        { name: 'Ecommerce Development', count: 12 * factor, share: 25 },
        { name: 'AI Automation', count: 9 * factor, share: 19 },
        { name: 'Mobile App Development', count: 6 * factor, share: 12 },
        { name: 'UI Design', count: 3 * factor, share: 6 },
      ],
      aiConversations: 46 * factor,
      aiHandledPct: 88,
      humanTakeoverPct: 12,
    };
  },
};

export {
  mockInquiries as mockAgencyInquiries,
  mockServices as mockAgencyServices,
};
