import { MenuFlyer } from '../types';
import { apiClient } from './http';

const API_BASE = (import.meta as any).env?.VITE_API_URL || '/api/v1';

function mapMenuFlyerResponse(data: any): MenuFlyer {
  return {
    id: data.id,
    businessId: data.business_id || data.businessId || '',
    originalName: data.original_name || data.originalName || 'Document',
    filePath: data.file_path || data.filePath || '',
    fileUrl: data.file_url || data.fileUrl || '',
    fileSize: Number(data.file_size || data.fileSize || 0),
    mimeType: data.mime_type || data.mimeType || 'application/octet-stream',
    extension: data.extension || 'jpg',
    status: data.status || 'ready',
    createdAt: data.created_at || data.createdAt || new Date().toISOString(),
  };
}

export const menuFlyersApi = {
  getFlyers: async (): Promise<MenuFlyer[]> => {
    try {
      const response = await apiClient<any>('/restaurant/menu-flyers');
      const list = Array.isArray(response) ? response : (response.data || []);
      return list.map(mapMenuFlyerResponse);
    } catch (error) {
      console.warn('Failed to fetch menu flyers from backend:', error);
      return [];
    }
  },

  uploadFlyer: async (file: File): Promise<MenuFlyer> => {
    const token = localStorage.getItem('orderpilot_token');
    const businessId = localStorage.getItem('orderpilot_business_id');

    const formData = new FormData();
    formData.append('file', file);

    const headers: Record<string, string> = {
      'Accept': 'application/json',
    };

    if (token) {
      headers['Authorization'] = `Bearer ${token}`;
    }
    if (businessId) {
      headers['X-Business-Id'] = businessId;
    }

    const endpoint = '/restaurant/menu-flyers';
    const url = endpoint.startsWith('http')
      ? endpoint
      : `${API_BASE}${endpoint}`;

    const response = await fetch(url, {
      method: 'POST',
      headers,
      body: formData,
    });

    const resData = await response.json().catch(() => ({ message: 'Upload failed' }));

    if (!response.ok) {
      const errorMsg = resData.errors?.file?.[0] || resData.message || 'File upload failed';
      throw new Error(errorMsg);
    }

    const rawFlyer = resData.data || resData;
    return mapMenuFlyerResponse(rawFlyer);
  },

  deleteFlyer: async (id: string): Promise<void> => {
    await apiClient(`/restaurant/menu-flyers/${id}`, {
      method: 'DELETE',
    });
  },
};
