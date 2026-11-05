import { apiClient } from './http';
import { MenuDeal } from '../types';

interface ApiResponse<T> {
  data: T;
  message?: string;
}

export const dealsApi = {
  getDeals: async (): Promise<MenuDeal[]> => {
    const res = await apiClient<any>('/restaurant/menu/deals');
    const data = res?.data ?? res;
    if (!Array.isArray(data)) {
      throw new Error('Malformed deals API response');
    }
    return data;
  },

  createDeal: async (data: Partial<MenuDeal>): Promise<MenuDeal> => {
    const res = await apiClient<any>('/restaurant/menu/deals', {
      method: 'POST',
      body: JSON.stringify(data),
    });
    return res?.data ?? res;
  },

  updateDeal: async (id: string, data: Partial<MenuDeal>): Promise<MenuDeal> => {
    const res = await apiClient<any>(`/restaurant/menu/deals/${id}`, {
      method: 'PATCH',
      body: JSON.stringify(data),
    });
    return res?.data ?? res;
  },

  deleteDeal: async (id: string): Promise<void> => {
    await apiClient(`/restaurant/menu/deals/${id}`, {
      method: 'DELETE',
    });
  },

  bulkDeleteDeals: async (ids: string[]): Promise<void> => {
    await apiClient('/restaurant/menu/deals/bulk-delete', {
      method: 'POST',
      body: JSON.stringify({ ids }),
    });
  },

  /** Uploads the deal picture (already shrunk by prepareMenuImage); returns the address the web menu uses. */
  uploadDealImage: async (id: string, file: File): Promise<string | null> => {
    const body = new FormData();
    body.append('image', file);
    const res = await apiClient<ApiResponse<{ image_url: string | null }>>(`/restaurant/menu/deals/${id}/image`, { method: 'POST', body });
    return res.data?.image_url ?? null;
  },

  deleteDealImage: async (id: string): Promise<string | null> => {
    const res = await apiClient<ApiResponse<{ image_url: string | null }>>(`/restaurant/menu/deals/${id}/image`, { method: 'DELETE' });
    return res.data?.image_url ?? null;
  },

  toggleAvailability: async (id: string): Promise<MenuDeal> => {
    const res = await apiClient<any>(`/restaurant/menu/deals/${id}/availability`, {
      method: 'PATCH',
    });
    return res?.data ?? res;
  },

  renameGroup: async (oldGroup: string, newGroup: string): Promise<void> => {
    await apiClient('/restaurant/menu/deals/groups/rename', {
      method: 'POST',
      body: JSON.stringify({ old_group: oldGroup, new_group: newGroup }),
    });
  },

  deleteGroup: async (groupName: string, deleteDeals = false): Promise<void> => {
    await apiClient('/restaurant/menu/deals/groups/delete', {
      method: 'POST',
      body: JSON.stringify({ group_name: groupName, delete_deals: deleteDeals }),
    });
  },

  getDealGroups: async (): Promise<string[]> => {
    const res = await apiClient<any>('/restaurant/menu/deals/groups');
    const data = res?.data ?? res;
    return Array.isArray(data) ? data : [];
  },

  createDealGroup: async (name: string): Promise<string> => {
    const res = await apiClient<any>('/restaurant/menu/deals/groups', {
      method: 'POST',
      body: JSON.stringify({ name }),
    });
    return res?.data?.name ?? name;
  },
};
