import { BroadcastCampaign } from '../types';
import { mockCampaigns } from '../mocks/mockData';

let campaignsStore: BroadcastCampaign[] = [];

export const broadcastsApi = {
  getCampaigns: async (): Promise<BroadcastCampaign[]> => {
    await new Promise((r) => setTimeout(r, 60));
    return [...campaignsStore];
  },

  createCampaign: async (campaign: Omit<BroadcastCampaign, 'id' | 'sentAt' | 'deliveredCount' | 'readCount' | 'deliveryRate'>): Promise<BroadcastCampaign> => {
    await new Promise((r) => setTimeout(r, 80));
    const created: BroadcastCampaign = {
      ...campaign,
      id: `camp_${Date.now()}`,
      sentAt: 'Just now',
      deliveredCount: campaign.recipientCount,
      readCount: Math.floor(campaign.recipientCount * 0.85),
      deliveryRate: 99,
    };
    campaignsStore = [created, ...campaignsStore];
    return created;
  },
};
