import { BusinessSettings } from '../types';
import { mockSettings } from '../mocks/mockData';

let settingsStore = { ...mockSettings };

export const workspaceApi = {
  getSettings: async (): Promise<BusinessSettings> => {
    await new Promise((r) => setTimeout(r, 40));
    return { ...settingsStore };
  },

  updateSettings: async (updates: Partial<BusinessSettings>): Promise<BusinessSettings> => {
    await new Promise((r) => setTimeout(r, 60));
    settingsStore = { ...settingsStore, ...updates };
    return { ...settingsStore };
  },
};
