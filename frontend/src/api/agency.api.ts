import {
  AgencyInquiry,
  AgencyInquiryStatus,
  AgencyService,
} from '../types';

export const agencyApi = {
  // Inquiries API
  getInquiries: async (): Promise<AgencyInquiry[]> => {
    return [];
  },

  getInquiryById: async (_id: string): Promise<AgencyInquiry | undefined> => {
    return undefined;
  },

  updateInquiryStatus: async (
    _id: string,
    _status: AgencyInquiryStatus
  ): Promise<AgencyInquiry> => {
    throw new Error('Agency vertical is not enabled for this workspace.');
  },

  updateInquiryNotes: async (
    _id: string,
    _notes: string
  ): Promise<AgencyInquiry> => {
    throw new Error('Agency vertical is not enabled for this workspace.');
  },

  createInquiry: async (
    _data: Omit<AgencyInquiry, 'id' | 'inquiryNumber' | 'createdAt' | 'lastContactDate'>
  ): Promise<AgencyInquiry> => {
    throw new Error('Agency vertical is not enabled for this workspace.');
  },

  // Services API
  getServices: async (): Promise<AgencyService[]> => {
    return [];
  },

  getServiceById: async (_id: string): Promise<AgencyService | undefined> => {
    return undefined;
  },

  createService: async (
    _data: Omit<AgencyService, 'id'>
  ): Promise<AgencyService> => {
    throw new Error('Agency vertical is not enabled for this workspace.');
  },

  updateService: async (
    _id: string,
    _updates: Partial<AgencyService>
  ): Promise<AgencyService> => {
    throw new Error('Agency vertical is not enabled for this workspace.');
  },

  deleteService: async (_id: string): Promise<void> => {
    throw new Error('Agency vertical is not enabled for this workspace.');
  },

  // Analytics API
  getAnalytics: async (_timeframe?: string) => {
    return {
      timeline: [] as Array<{ day: string; count: number; qualified: number }>,
      topServices: [] as Array<{ name: string; count: number; share: number }>,
      aiHandledPct: 0,
      humanTakeoverPct: 0,
      inquiriesCount: 0,
      customersCount: 0,
      qualifiedCount: 0,
      closedCount: 0,
      aiConversations: 0,
      kpis: {
        totalInquiries: 0,
        inquiriesTrend: '+0%',
        qualifiedLeads: 0,
        qualifiedTrend: '+0%',
        closedDeals: 0,
        closedTrend: '+0%',
        conversionRate: '0%',
        conversionTrend: '+0%',
      },
      chartData: [] as Array<{ name: string; value: number }>,
      serviceBreakdown: [] as Array<{ name: string; value: number }>,
      statusDistribution: [] as Array<{ name: string; value: number }>,
    };
  },
};
