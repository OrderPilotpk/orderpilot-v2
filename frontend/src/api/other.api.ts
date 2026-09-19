import {
  AgencyInquiry as OtherInquiry,
  AgencyInquiryStatus as OtherInquiryStatus,
  AgencyService as OtherService,
} from '../types';

export const otherApi = {
  // Inquiries API
  getInquiries: async (): Promise<OtherInquiry[]> => {
    return [];
  },

  getInquiryById: async (_id: string): Promise<OtherInquiry | undefined> => {
    return undefined;
  },

  updateInquiryStatus: async (
    _id: string,
    _status: OtherInquiryStatus
  ): Promise<OtherInquiry> => {
    throw new Error('Service vertical is not enabled for this workspace.');
  },

  updateInquiryNotes: async (
    _id: string,
    _notes: string
  ): Promise<OtherInquiry> => {
    throw new Error('Service vertical is not enabled for this workspace.');
  },

  createInquiry: async (
    _data: Omit<OtherInquiry, 'id' | 'inquiryNumber' | 'createdAt' | 'lastContactDate'>
  ): Promise<OtherInquiry> => {
    throw new Error('Service vertical is not enabled for this workspace.');
  },

  // Services API
  getServices: async (): Promise<OtherService[]> => {
    return [];
  },

  getServiceById: async (_id: string): Promise<OtherService | undefined> => {
    return undefined;
  },

  createService: async (
    _data: Omit<OtherService, 'id'>
  ): Promise<OtherService> => {
    throw new Error('Service vertical is not enabled for this workspace.');
  },

  updateService: async (
    _id: string,
    _updates: Partial<OtherService>
  ): Promise<OtherService> => {
    throw new Error('Service vertical is not enabled for this workspace.');
  },

  deleteService: async (_id: string): Promise<void> => {
    throw new Error('Service vertical is not enabled for this workspace.');
  },

  // Analytics API
  getAnalytics: async (_timeframe?: string) => {
    return {
      timeline: [] as Array<{ day: string; count: number; qualified: number }>,
      topServices: [] as Array<{ name: string; count: number; share: number }>,
      aiHandledPct: 0,
      humanTakeoverPct: 0,
      newInquiriesCount: 0,
      customersCount: 0,
      qualifiedCount: 0,
      closedCount: 0,
      aiConversations: 0,
      kpis: {
        totalInquiries: 0,
        inquiriesTrend: '+0%',
        jobsCompleted: 0,
        jobsTrend: '+0%',
        revenue: 0,
        revenueTrend: '+0%',
        completionRate: '0%',
        completionTrend: '+0%',
      },
      chartData: [] as Array<{ name: string; value: number }>,
      serviceDistribution: [] as Array<{ name: string; value: number }>,
    };
  },
};
