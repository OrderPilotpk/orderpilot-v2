import { apiClient } from './http';

export interface WhatsAppConnectionData {
  id?: string;
  sessionId?: string;
  status: 'disconnected' | 'connecting' | 'qr_ready' | 'connected' | 'reconnecting' | 'logged_out' | 'failed';
  phone?: string | null;
  qrCode?: string | null;
  connectedAt?: string | null;
  disconnectedAt?: string | null;
  lastSeenAt?: string | null;
  lastError?: string | null;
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
      phone: d.phone || d.display_phone_number || d.phone_number_id || null,
      qrCode: d.qr_code,
      connectedAt: d.connected_at,
      disconnectedAt: d.disconnected_at,
      lastSeenAt: d.last_seen_at,
      lastError: d.last_error,
    };
  },

  connect: async (): Promise<WhatsAppConnectionData> => {
    const res = await apiClient<ApiResponse<any>>('/whatsapp/connect', { method: 'POST' });
    const d = res.data;
    return {
      id: d.id,
      sessionId: d.session_id,
      status: d.status,
      phone: d.phone || d.display_phone_number || d.phone_number_id || null,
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
      phone: d.phone || d.display_phone_number || d.phone_number_id || null,
      qrCode: d.qr_code,
    };
  },

  disconnect: async (): Promise<boolean> => {
    await apiClient<ApiResponse<any>>('/whatsapp/connection', { method: 'DELETE' });
    return true;
  },
};
