import { apiClient } from './http';

export interface SuperAdminKPIs {
  total_businesses: number;
  active_businesses: number;
  trial_active_businesses?: number;
  trial_expired_businesses?: number;
  suspended_businesses: number;
  pending_businesses?: number;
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

export interface TrialAlertItem {
  business_id: string;
  business_name: string;
  owner_name: string;
  owner_email?: string | null;
  phone?: string | null;
  trial_ends_at?: string | null;
  expired_for_seconds?: number;
}

export interface PendingPaymentNotification {
  id: string;
  business_id: string;
  business_name: string;
  amount_minor: number;
  amount_formatted: string;
  payment_method: string;
  external_reference?: string | null;
  submitted_at?: string | null;
}

/** A prepaid wallet top-up claim waiting for verification. Metadata only: never the proof, its path or who submitted it. */
export interface PendingWalletTopUpNotification {
  id: string;
  business_id: string;
  business_name: string;
  amount_minor: number;
  amount_formatted: string;
  currency: string;
  payment_method: string;
  reference?: string | null;
  submitted_at?: string | null;
}

export interface EmailLogRow {
  id: string;
  mailable: string;
  to_email: string;
  subject: string | null;
  status: 'sent' | 'failed' | string;
  error: string | null;
  created_at: string | null;
}
export interface EmailLogPage {
  items: EmailLogRow[];
  page: number;
  last_page: number;
  total: number;
  retention_days: number;
}

export interface SuperAdminNotifications {
  /** Restaurants' problems that are still open (see Business Issues). */
  open_issues?: number;
  /** Weekly-statement payments (retired). An older or current API may still send it; nothing in the app reads it. */
  pending_payments?: { count: number; items: PendingPaymentNotification[] };
  /** Prepaid wallet top-up claims; a separate workflow from the weekly statement payments above. Absent on an older API. */
  pending_wallet_topups?: { count: number; items: PendingWalletTopUpNotification[] };
  /** Monthly subscription payments waiting to be verified; absent on an older API. */
  pending_subscription_payments?: { count: number; items: { id: string; business_id: string; business_name: string; amount_formatted: string; submitted_at: string | null }[] };
  /** Restaurants asking for a plan that unlocks a feature (and older plan-change requests); absent on an older API. */
  pending_upgrade_requests?: { count: number; items: { id: string; business_id: string; business_name: string; feature: string; created_at: string | null }[] };
}

export interface BusinessItem {
  id: string;
  name: string;
  slug: string;
  type: string;
  phone?: string;
  is_active: boolean;
  status?: string;
  approval_status?: string;
  requested_plan?: string;
  trial_ends_at?: string | null;
  is_trial_expired?: boolean;
  is_trial_active?: boolean;
  plan?: string;
  ai_enabled: boolean;
  owner?: {
    id: string;
    name: string;
    email: string;
  };
  owner_name?: string;
  whatsapp?: {
    status: string;
    phone?: string;
  };
  whatsapp_status?: string;
  stats?: {
    orders_count: number;
    revenue: number;
  };
  created_at?: string;
}

export interface SuperAdminBusinessDetail {
  id: string;
  name: string;
  slug: string;
  type: string;
  ownerName: string;
  email: string;
  phone: string;
  is_active: boolean;
  status: string;
  approval_status: string;
  requested_plan: string;
  trial_ends_at: string | null;
  is_trial_expired: boolean;
  is_trial_active: boolean;
  plan: string;
  whatsappStatus: string;
  whatsappNumber: string;
  aiEnabled: boolean;
  onboardingStatus: string;
  joinedAt: string;
  lastActiveAt: string;
  address?: string | null;
  timezone?: string;
  currency?: string;
  users?: any[];
  whatsapp?: any;
  metrics?: any;
  ai?: any;
  activity_logs?: any[];
  recent_operations?: any[];
  operationalConfig?: any;
  feature_access?: any;
  agent_bot?: {
    platform_mode: string;
    kernel_available: boolean;
    override: boolean | null;
    uses_new_assistant: boolean;
    pilot_here?: boolean;
  };
  subscription?: any;
  [key: string]: any;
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
  businessId: string;
  business_id: string;
  businessName: string;
  business_name: string;
  businessType: string;
  business_type?: string;
  number: string;
  phone?: string;
  status: 'connected' | 'disconnected' | 'setup_pending';
  connectionMethod: string;
  connectedSince: string;
  lastSyncAt: string;
  lastIncomingAt: string;
  lastOutgoingAt: string;
  incomingCount: number;
  outgoingCount: number;
  aiRepliesCount: number;
  humanRepliesCount: number;
  failedCount: number;
  last_ping_at?: string;
  recentErrors?: Array<{
    id: string;
    timestamp: string;
    type?: 'session_disconnected' | 'failed_message' | 'media_download_failed' | 'invalid_recipient';
    message: string;
    details: string;
  }>;
}

export interface GatewaySessionsResponse {
  total_connections: number;
  connected_count: number;
  disconnected_count: number;
  pending_count: number;
  messages_today: number;
  failed_messages_today: number;
  sessions: GatewaySessionItem[];
}

export interface BusinessAiUsageItem {
  id: string;
  businessId: string;
  businessName: string;
  businessType: string;
  aiEnabled: boolean;
  model: string;
  conversationsCount: number;
  messagesCount: number;
  toolCallsCount: number;
  failedCount: number;
  avgResponseTimeMs: number;
  lastUsedAt: string;
}

export interface GroupedAiErrorItem {
  category: string;
  count: number;
  desc: string;
  businessId?: string;
  businessName?: string;
}

export interface AiUsageStatsResponse {
  active_model: string;
  fallback_models: string[];
  total_conversations: number;
  total_ai_messages: number;
  today_ai_messages: number;
  total_tool_calls: number;
  total_failures: number;
  avg_response_time_ms: number;
  daily_quota_limit: string;
  status: string;
  businesses: BusinessAiUsageItem[];
  grouped_errors: GroupedAiErrorItem[];
}

export interface SuperAdminOverviewResponse {
  kpis: SuperAdminKPIs;
  trial_alerts?: TrialAlertItem[];
  businesses_by_type?: Record<string, number>;
  growth_trend?: Array<{ date: string; businesses: number }>;
  platform_activity?: Array<{ day: string; aiConversations: number; whatsappMessages: number; transactions: number }>;
  recent_businesses: BusinessItem[];
}

interface ApiResponse<T> {
  data: T;
  meta?: any;
}

export interface BusinessIssue {
  id: string;
  business_id: string;
  business_name: string;
  kind: string;
  title: string;
  technical_detail?: string | null;
  occurrences: number;
  first_seen_at?: string | null;
  last_seen_at?: string | null;
  resolvable: boolean;
  resolved_at?: string | null;
  resolved_by?: string | null;
}

export interface BusinessIssuesResponse {
  open_count: number;
  businesses_affected: number;
  open: BusinessIssue[];
  recently_resolved: BusinessIssue[];
}

export const superAdminApi = {
  /** Which restaurant has which problem right now. */
  getBusinessIssues: async () => {
    const res = await apiClient<ApiResponse<BusinessIssuesResponse>>('/superadmin/business-issues');
    return res.data;
  },

  resolveBusinessIssue: async (id: string) => {
    await apiClient<ApiResponse<{ resolved: boolean }>>(`/superadmin/business-issues/${id}/resolve`, { method: 'POST' });
  },

  /** The e-mail log (SuperAdmin only): address, subject and result of each mail, never its body, link or code. */
  getEmailLog: async (params: { status?: string; email?: string; page?: number }): Promise<EmailLogPage> => {
    const query = new URLSearchParams();
    if (params.status) query.set('status', params.status);
    if (params.email) query.set('email', params.email);
    if (params.page && params.page > 1) query.set('page', String(params.page));
    const qs = query.toString();
    const res = await apiClient<ApiResponse<EmailLogPage>>(`/superadmin/email-log${qs ? `?${qs}` : ''}`);
    return res.data;
  },

  /** What needs the admin's attention right now (payments waiting for verification). Light enough to poll. */
  getNotifications: async () => {
    const res = await apiClient<ApiResponse<SuperAdminNotifications>>('/superadmin/notifications');
    return res.data;
  },

  getOverview: async () => {
    const res = await apiClient<ApiResponse<SuperAdminOverviewResponse>>(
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

  getBusinessDetail: async (id: string): Promise<SuperAdminBusinessDetail> => {
    const res = await apiClient<ApiResponse<SuperAdminBusinessDetail>>(`/superadmin/businesses/${id}`);
    return res.data;
  },

  toggleBusinessStatus: async (id: string, payload?: { reason?: string; notes?: string }) => {
    const res = await apiClient<ApiResponse<{ id: string; is_active: boolean; message: string }>>(
      `/superadmin/businesses/${id}/toggle-status`,
      {
        method: 'POST',
        body: payload ? JSON.stringify(payload) : undefined,
      }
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

  approveBusiness: async (id: string, params?: { plan_id?: string; trial_days?: number; commercial_model?: 'monthly_subscription' | 'payg'; plan_version_id?: string; reason?: string; reconsent_required?: boolean }) => {
    const res = await apiClient<ApiResponse<{ id: string; name: string; approval_status: string; is_active: boolean; message: string }>>(
      `/superadmin/businesses/${id}/approve`,
      {
        method: 'POST',
        body: JSON.stringify(params || {}),
      }
    );
    return res.data;
  },

  rejectBusiness: async (id: string) => {
    const res = await apiClient<ApiResponse<{ id: string; name: string; approval_status: string; message: string }>>(
      `/superadmin/businesses/${id}/reject`,
      { method: 'POST' }
    );
    return res.data;
  },

  createBusiness: async (payload: {
    name: string;
    email: string;
    phone?: string;
    password: string;
    business_name: string;
    business_type: string;
    currency?: string;
    plan_id?: string;
    activate_immediately?: boolean;
  }) => {
    const res = await apiClient<ApiResponse<any>>('/superadmin/businesses', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
    return res.data;
  },

  impersonateStore: async (id: string) => {
    const res = await apiClient<ApiResponse<{ business: any; owner: any; message: string }>>(
      `/superadmin/businesses/${id}/impersonate`,
      { method: 'POST' }
    );
    return res.data;
  },

  archiveBusiness: async (id: string) => {
    const res = await apiClient<ApiResponse<{ message: string }>>(
      `/superadmin/businesses/${id}`,
      { method: 'DELETE' }
    );
    return res.data;
  },

  restoreBusiness: async (id: string) => {
    const res = await apiClient<ApiResponse<{ message: string }>>(
      `/superadmin/businesses/${id}/restore`,
      { method: 'POST' }
    );
    return res.data;
  },

  // A purge needs a recorded reason; a business with retained financial records is refused (409) and must be closed with anonymiseBusiness.
  purgeBusiness: async (id: string, reason: string, totpCode?: string) => {
    const res = await apiClient<ApiResponse<{ message: string }>>(
      `/superadmin/businesses/${id}/purge`,
      { method: 'DELETE', body: JSON.stringify({ reason, totp_code: totpCode }) }
    );
    return res.data;
  },

  // Close and anonymise: keeps the immutable financial ledger, removes or scrubs personal and operational data.
  anonymiseBusiness: async (params: { id: string; reason: string; confirmName?: string; dryRun?: boolean; totpCode?: string }) => {
    const res = await apiClient<ApiResponse<Record<string, unknown>>>(
      `/superadmin/businesses/${params.id}/anonymise`,
      { method: 'POST', body: JSON.stringify({ reason: params.reason, confirm_name: params.confirmName, dry_run: params.dryRun ?? false, totp_code: params.totpCode }) }
    );
    return res.data;
  },

  updateFeatureOverride: async (params: { id: string; featureKey: string; adminOverride: boolean | null; reason?: string }) => {
    const res = await apiClient<ApiResponse<any>>(
      `/superadmin/businesses/${params.id}/features`,
      {
        method: 'POST',
        body: JSON.stringify({
          feature_key: params.featureKey,
          admin_override: params.adminOverride,
          reason: params.reason || '',
        }),
      }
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

  getActivityLogs: async (params?: { search?: string; type?: string; businessId?: string }) => {
    const query = new URLSearchParams();
    if (params?.search) query.append('search', params.search);
    if (params?.type && params.type !== 'all') query.append('type', params.type);
    if (params?.businessId && params.businessId !== 'all') query.append('business_id', params.businessId);

    const url = `/superadmin/activity?${query.toString()}`;
    const res = await apiClient<ApiResponse<{ total: number; activities: any[] }>>(url);
    return res.data;
  },

  getUsers: async (params?: { search?: string }) => {
    const query = new URLSearchParams();
    if (params?.search) query.append('search', params.search);

    const url = `/superadmin/users?${query.toString()}`;
    const res = await apiClient<ApiResponse<{ total: number; users: any[] }>>(url);
    return res.data;
  },

  getPlans: async () => {
    const res = await apiClient<{ success: boolean; data: { plans: any[]; subscriptions: any[] } }>('/superadmin/plans');
    return res.data;
  },

  updatePlan: async (params: { id: string; price_monthly?: number; price_yearly?: number; max_staff_users?: number; description?: string }) => {
    const res = await apiClient<{ success: boolean; data: any }>(`/superadmin/plans/${params.id}`, {
      method: 'PATCH',
      body: JSON.stringify(params),
    });
    return res.data;
  },

  assignPlan: async (params: { businessId: string; plan_id: string; billing_cycle?: string; status?: string }) => {
    const res = await apiClient<{ success: boolean; data: any }>(`/superadmin/businesses/${params.businessId}/assign-plan`, {
      method: 'POST',
      body: JSON.stringify({
        plan_id: params.plan_id,
        billing_cycle: params.billing_cycle || 'monthly',
        status: params.status || 'active',
      }),
    });
    return res.data;
  },

  getPlatformSettings: async () => {
    const res = await apiClient<{ success: boolean; data: any }>('/superadmin/settings');
    return res.data;
  },

  updatePlatformSettings: async (settings: any) => {
    const res = await apiClient<{ success: boolean; data: any }>('/superadmin/settings', {
      method: 'POST',
      body: JSON.stringify(settings),
    });
    return res.data;
  },

  disconnectWhatsApp: async (businessId: string) => {
    const res = await apiClient<ApiResponse<{ message: string; success: boolean }>>(
      `/superadmin/businesses/${businessId}/whatsapp/disconnect`,
      { method: 'POST' }
    );
    return res.data;
  },

  reconnectWhatsApp: async (businessId: string) => {
    const res = await apiClient<ApiResponse<{ message: string; result: any }>>(
      `/superadmin/businesses/${businessId}/whatsapp/reconnect`,
      { method: 'POST' }
    );
    return res.data;
  },

  generateQrWhatsApp: async (businessId: string) => {
    const res = await apiClient<ApiResponse<{ message: string; status: string; qr_code?: string }>>(
      `/superadmin/businesses/${businessId}/whatsapp/generate-qr`,
      { method: 'POST' }
    );
    return res.data;
  },

  sendPasswordReset: async (email: string) => {
    const res = await apiClient<ApiResponse<{ message: string; details?: string }>>(
      '/superadmin/users/send-password-reset',
      {
        method: 'POST',
        body: JSON.stringify({ email }),
      }
    );
    return res.data;
  },
};

