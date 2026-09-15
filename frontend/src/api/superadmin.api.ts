import { apiClient } from './http';

export interface SuperAdminKPIs {
  total_businesses: number;
  active_businesses: number;
  suspended_businesses: number;
  total_users: number;
  total_orders: number;
  total_revenue: number;
  total_messages: number;
  ai_messages: number;
  human_messages: number;
  ai_automation_rate: number;
  whatsapp_connected?: number;
  ai_conversations?: number;
}

export interface BusinessItem {
  id: string;
  name: string;
  slug: string;
  type: string;
  phone?: string;
  is_active: boolean;
  ai_enabled: boolean;
  owner?: {
    id: string;
    name: string;
    email: string;
  };
  whatsapp?: {
    status: string;
    phone?: string;
  };
  stats?: {
    orders_count: number;
    revenue: number;
  };
  created_at?: string;
}

export interface SystemHealthService {
  name: string;
  status: string;
  version?: string;
  php_version?: string;
  driver?: string;
  model?: string;
}

export interface SystemHealthResponse {
  timestamp: string;
  services: {
    backend_api: SystemHealthService;
    database: SystemHealthService;
    wa_gateway: SystemHealthService;
    ai_engine: SystemHealthService;
  };
}

export interface GatewaySessionItem {
  id: string;
  business_id: string;
  business_name: string;
  phone?: string;
  status: string;
  last_ping_at?: string;
}

export interface GatewaySessionsResponse {
  total_connections: number;
  connected_count: number;
  disconnected_count: number;
  sessions: GatewaySessionItem[];
}

export interface AiUsageStatsResponse {
  active_model: string;
  fallback_models: string[];
  total_ai_messages: number;
  today_ai_messages: number;
  daily_quota_limit: string;
  status: string;
}

interface ApiResponse<T> {
  data: T;
  meta?: any;
}

export const superAdminApi = {
  getOverview: async () => {
    const res = await apiClient<ApiResponse<{ kpis: SuperAdminKPIs; recent_businesses: BusinessItem[] }>>(
      '/superadmin/overview'
    );
    return res.data;
  },

  getBusinesses: async (params?: { search?: string; vertical?: string; status?: string; page?: number }) => {
    const query = new URLSearchParams();
    if (params?.search) query.append('search', params.search);
    if (params?.vertical) query.append('vertical', params.vertical);
    if (params?.status) query.append('status', params.status);
    if (params?.page) query.append('page', params.page.toString());

    const url = `/superadmin/businesses?${query.toString()}`;
    const res = await apiClient<any>(url);
    const inner = res?.data || res;
    const items: BusinessItem[] = Array.isArray(inner?.data)
      ? inner.data
      : (Array.isArray(inner) ? inner : []);

    return {
      data: items,
      meta: inner?.meta || null,
    };
  },

  getBusinessDetail: async (id: string) => {
    const res = await apiClient<ApiResponse<any>>(`/superadmin/businesses/${id}`);
    return res.data;
  },

  toggleBusinessStatus: async (id: string) => {
    const res = await apiClient<ApiResponse<{ id: string; is_active: boolean; message: string }>>(
      `/superadmin/businesses/${id}/toggle-status`,
      { method: 'POST' }
    );
    return res.data;
  },

  toggleBusinessAi: async (id: string) => {
    const res = await apiClient<ApiResponse<{ id: string; ai_enabled: boolean; message: string }>>(
      `/superadmin/businesses/${id}/toggle-ai`,
      { method: 'POST' }
    );
    return res.data;
  },

  impersonateStore: async (id: string) => {
    const res = await apiClient<ApiResponse<{ business: any; owner: any; message: string }>>(
      `/superadmin/businesses/${id}/impersonate`,
      { method: 'POST' }
    );
    return res.data;
  },

  getSystemHealth: async () => {
    const res = await apiClient<ApiResponse<SystemHealthResponse>>('/superadmin/system-health');
    return res.data;
  },

  getGatewaySessions: async () => {
    const res = await apiClient<ApiResponse<GatewaySessionsResponse>>('/superadmin/gateway-sessions');
    return res.data;
  },

  getAiUsageStats: async () => {
    const res = await apiClient<ApiResponse<AiUsageStatsResponse>>('/superadmin/ai-usage');
    return res.data;
  },
};
