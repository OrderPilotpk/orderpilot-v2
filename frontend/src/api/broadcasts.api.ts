import { BroadcastCampaign } from '../types';

export const broadcastsApi = {
  getCampaigns: async (): Promise<BroadcastCampaign[]> => {
    return [];
  },

  createCampaign: async (_campaign: Omit<BroadcastCampaign, 'id' | 'sentAt' | 'deliveredCount' | 'readCount' | 'deliveryRate'>): Promise<BroadcastCampaign> => {
    throw new Error('Broadcast campaigns module is not enabled for this workspace.');
  },
};

