import { apiClient } from './http';

export interface WhatsAppConnectionData {
  id?: string;
  sessionId?: string;
  status: 'disconnected' | 'connecting' | 'qr_ready' | 'connected' | 'reconnecting' | 'logged_out' | 'failed' | 'paused';
  transport?: 'baileys' | 'meta_cloud';
  coexEnabled?: boolean;
  coexStatus?: string | null;
  metaWabaId?: string | null;
  metaPhoneNumberId?: string | null;
  phone?: string | null;
  qrCode?: string | null;
  connectedAt?: string | null;
  disconnectedAt?: string | null;
  lastSeenAt?: string | null;
  lastError?: string | null;
  features?: {
    baileys_gateway?: boolean;
    meta_cloud_api?: boolean;
  };
}

interface ApiResponse<T> {
  data: T;
  message?: string;
}

export const whatsappApi = {
  getConnection: async (): Promise<WhatsAppConnectionData> => {
    const res = await apiClient<ApiResponse<any>>('/whatsapp/connection');
    const d = res.data;
    return {
      id: d.id,
      sessionId: d.session_id,
      status: d.status,
      transport: d.transport || 'baileys',
      coexEnabled: d.coex_enabled ?? false,
      coexStatus: d.coex_status,
      metaWabaId: d.meta_waba_id,
      metaPhoneNumberId: d.meta_phone_number_id,
      phone: d.display_phone_number || d.phone || null,
      qrCode: d.qr_code,
      connectedAt: d.connected_at,
      disconnectedAt: d.disconnected_at,
      lastSeenAt: d.last_seen_at,
      lastError: d.last_error,
      features: d.features || {
        baileys_gateway: true,
        meta_cloud_api: true,
      },
    };
  },

  connect: async (): Promise<WhatsAppConnectionData> => {
    const res = await apiClient<ApiResponse<any>>('/whatsapp/connect', { method: 'POST' });
    const d = res.data;
    return {
      id: d.id,
      sessionId: d.session_id,
      status: d.status,
      transport: d.transport || 'baileys',
      phone: d.display_phone_number || d.phone || null,
      qrCode: d.qr_code,
    };
  },

  getQr: async (): Promise<{ qrCode: string | null; status: string }> => {
    const res = await apiClient<ApiResponse<any>>('/whatsapp/connection/qr');
    return {
      qrCode: res.data.qr_code,
      status: res.data.status,
    };
  },

  reconnect: async (): Promise<WhatsAppConnectionData> => {
    const res = await apiClient<ApiResponse<any>>('/whatsapp/reconnect', { method: 'POST' });
    const d = res.data;
    return {
      id: d.id,
      sessionId: d.session_id,
      status: d.status,
      transport: d.transport || 'baileys',
      phone: d.display_phone_number || d.phone || null,
      qrCode: d.qr_code,
    };
  },

  metaConnect: async (payload: { code?: string; accessToken?: string; waba_id: string; phone_number_id?: string }): Promise<WhatsAppConnectionData> => {
    const res = await apiClient<ApiResponse<any>>('/whatsapp/meta-connect', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
    const d = res.data;
    return {
      id: d.connection_id,
      status: d.status,
      transport: d.transport,
      coexEnabled: d.coex_enabled,
      phone: d.display_phone_number,
      metaWabaId: d.meta_waba_id,
      metaPhoneNumberId: d.meta_phone_number_id,
    };
  },

  switchToBaileys: async (): Promise<boolean> => {
    await apiClient<ApiResponse<any>>('/whatsapp/switch-baileys', { method: 'POST' });
    return true;
  },

  pause: async (): Promise<boolean> => {
    await apiClient<ApiResponse<any>>('/whatsapp/pause', { method: 'POST' });
    return true;
  },

  resume: async (): Promise<boolean> => {
    await apiClient<ApiResponse<any>>('/whatsapp/resume', { method: 'POST' });
    return true;
  },

  disconnect: async (): Promise<boolean> => {
    await apiClient<ApiResponse<any>>('/whatsapp/connection', { method: 'DELETE' });
    return true;
  },
};

