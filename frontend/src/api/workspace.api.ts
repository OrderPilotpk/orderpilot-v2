import { Workspace, BusinessSettings } from '../types';
import { apiClient } from './http';
import { mockSettings } from '../mocks/mockData';

interface ApiResponse<T> {
  data: T;
  message?: string;
}

export function normalizeDeliveryZones(zones: any[]): any[] {
  const occurrences = new Map<string, number>();

  return zones.map((zone, index) => {
    const existingId = typeof zone?.id === 'string' ? zone.id.trim() : '';
    if (existingId) return { ...zone, id: existingId };

    const base = String(zone?.name || `zone-${index}`)
      .trim()
      .toLowerCase()
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-|-$/g, '') || `zone-${index}`;
    const occurrence = occurrences.get(base) || 0;
    occurrences.set(base, occurrence + 1);

    return { ...zone, id: `legacy-${base}-${occurrence + 1}` };
  });
}

/** Exported for tests: the /workspace payload as the dashboard stores it. */
export function mapWorkspace(d: any): Workspace {
  return {
    id: d.id,
    name: d.name,
    slug: d.slug,
    vertical: d.vertical || d.business_type || '',
    city: d.city || '',
    area: d.area || '',
    address: d.address || '',
    phone: d.phone || '',
    whatsappPhone: d.whatsapp_phone || d.phone || '',
    email: d.email || '',
    description: d.description || '',
    openingTime: d.opening_time || null,
    closingTime: d.closing_time || null,
    openingTime24h: d.opening_time_24h || null,
    closingTime24h: d.closing_time_24h || null,
    hours: d.hours || [],
    hoursAreDefault: d.hours_are_default ?? false,
    whatsappConnected: d.whatsapp_status === 'connected',
    currency: d.currency || '',
    timezone: d.timezone || '',
    prepTimeMinutes: d.prep_time_minutes !== undefined ? Number(d.prep_time_minutes) : 20,
    deliveryEnabled: d.delivery_enabled !== undefined ? Boolean(d.delivery_enabled) : true,
    takeawayEnabled: d.takeaway_enabled !== undefined ? Boolean(d.takeaway_enabled) : true,
    dineInEnabled: d.dine_in_enabled !== undefined ? Boolean(d.dine_in_enabled) : true,
    deliveryFee: d.delivery_fee !== undefined ? d.delivery_fee : null,
    minOrder: d.min_order !== undefined ? d.min_order : null,
    logoUrl: d.logo_url || null,
    paymentMethods: d.payment_methods || [],
    paymentSettings: d.payment_settings || {
      cod_enabled: false,
      jazzcash: { enabled: false, account_title: '', account_number: '' },
      easypaisa: { enabled: false, account_title: '', account_number: '' },
      bank_transfer: { enabled: false, bank_name: '', account_title: '', account_number: '', iban: '' },
      instructions: '',
    },
    aiInstructions: d.ai_instructions || '',
    deliveryZones: normalizeDeliveryZones(Array.isArray(d.delivery_zones) ? d.delivery_zones : []),
    aiReplyStyle: d.ai_reply_style ?? null,
    aiResponseLength: d.ai_response_length ?? null,
    aiLanguages: d.ai_languages ? {
      english: Boolean(d.ai_languages.english),
      urdu: Boolean(d.ai_languages.urdu),
      romanUrdu: Boolean(d.ai_languages.romanUrdu ?? d.ai_languages.roman_urdu),
      sindhi: d.ai_languages.sindhi !== undefined ? Boolean(d.ai_languages.sindhi) : true,
    } : null,
    plan: d.plan ?? null,
    aiActive: d.ai_requested_active ?? d.ai_active ?? false,
    aiRequestedActive: d.ai_requested_active ?? d.ai_active ?? false,
    aiEntitled: d.ai_entitled ?? false,
    aiEffectiveEnabled: d.ai_effective_enabled ?? false,
    aiDisabledReason: d.ai_disabled_reason ?? null,
    allowHumanTakeover: d.allow_human_takeover ?? null,
    fallbackMessage: d.fallback_message || null,
    aiOnlyDuringOpenHours: d.ai_only_during_open_hours ?? false,
    voiceNoteMessage: d.voice_note_message ?? null,
    features: d.features || { broadcast: false },
    entitlements: d.entitlements && typeof d.entitlements === 'object' ? d.entitlements : undefined,
    billingModel: d.billing_model ?? null,
    commercialAccess: d.commercial_access && typeof d.commercial_access === 'object' && typeof d.commercial_access.enforced === 'boolean' ? d.commercial_access : null,
  };
}

export const workspaceApi = {
  getWorkspace: async (): Promise<Workspace> => {
    const res = await apiClient<ApiResponse<any>>('/workspace');
    return mapWorkspace(res.data);
  },

  updateWorkspace: async (updates: Partial<Workspace>): Promise<Workspace> => {
    const payload: Record<string, any> = {};
    if (updates.name !== undefined) payload.name = updates.name;
    if (updates.phone !== undefined) payload.phone = updates.phone;
    if (updates.whatsappPhone !== undefined) payload.whatsapp_phone = updates.whatsappPhone;
    if (updates.email !== undefined) payload.email = updates.email;
    if (updates.description !== undefined) payload.description = updates.description;
    if (updates.openingTime !== undefined) payload.opening_time = updates.openingTime;
    if (updates.closingTime !== undefined) payload.closing_time = updates.closingTime;
    if (updates.hours !== undefined) payload.hours = updates.hours;
    if (updates.plan !== undefined) payload.plan = updates.plan;
    if (updates.address !== undefined) payload.address = updates.address;
    if (updates.city !== undefined) payload.city = updates.city;
    if (updates.area !== undefined) payload.area = updates.area;
    if (updates.deliveryFee !== undefined) payload.delivery_fee = updates.deliveryFee;
    if (updates.minOrder !== undefined) payload.min_order = updates.minOrder;
    if (updates.prepTimeMinutes !== undefined) payload.prep_time_minutes = updates.prepTimeMinutes;
    if (updates.deliveryEnabled !== undefined) payload.delivery_enabled = updates.deliveryEnabled;
    if (updates.takeawayEnabled !== undefined) payload.takeaway_enabled = updates.takeawayEnabled;
    if (updates.dineInEnabled !== undefined) payload.dine_in_enabled = updates.dineInEnabled;
    if (updates.currency !== undefined) payload.currency = updates.currency;
    if (updates.timezone !== undefined) payload.timezone = updates.timezone;
    if (updates.logoUrl !== undefined) payload.logo_url = updates.logoUrl;
    if (updates.paymentMethods !== undefined) payload.payment_methods = updates.paymentMethods;
    if (updates.paymentSettings !== undefined) payload.payment_settings = updates.paymentSettings;
    if (updates.aiInstructions !== undefined) payload.ai_instructions = updates.aiInstructions;
    if (updates.deliveryZones !== undefined) payload.delivery_zones = updates.deliveryZones;
    if (updates.aiReplyStyle !== undefined) payload.ai_reply_style = updates.aiReplyStyle;
    if (updates.aiResponseLength !== undefined) payload.ai_response_length = updates.aiResponseLength;
    if (updates.aiLanguages !== undefined) payload.ai_languages = updates.aiLanguages;
    if (updates.aiActive !== undefined) payload.ai_active = updates.aiActive;
    if (updates.allowHumanTakeover !== undefined) payload.allow_human_takeover = updates.allowHumanTakeover;
    if (updates.fallbackMessage !== undefined) payload.fallback_message = updates.fallbackMessage;
    if (updates.aiOnlyDuringOpenHours !== undefined) payload.ai_only_during_open_hours = updates.aiOnlyDuringOpenHours;
    if (updates.voiceNoteMessage !== undefined) payload.voice_note_message = updates.voiceNoteMessage;

    const res = await apiClient<ApiResponse<any>>('/workspace', {
      method: 'PATCH',
      body: JSON.stringify(payload),
    });

    return mapWorkspace(res.data);
  },

  uploadLogo: async (file: File): Promise<{ logoUrl: string; workspace: Workspace }> => {
    const formData = new FormData();
    formData.append('logo', file);

    const res = await apiClient<ApiResponse<{ logo_url: string; workspace: any }>>('/workspace/logo', {
      method: 'POST',
      body: formData,
    });

    const d = res.data.workspace || res.data;
    const logoUrl = res.data.logo_url || d.logo_url || null;

    return {
      logoUrl,
      workspace: mapWorkspace(d),
    };
  },

  // Backward-compatibility aliases for legacy Settings page
  getSettings: async (): Promise<BusinessSettings> => {
    return { ...mockSettings };
  },

  updateSettings: async (updates: Partial<BusinessSettings>): Promise<BusinessSettings> => {
    return { ...mockSettings, ...updates };
  },

  getTableOrderingSettings: async (): Promise<any> => {
    const res = await apiClient<ApiResponse<any>>('/table-ordering/settings');
    return res.data;
  },

  updateTableOrderingSettings: async (payload: {
    enabled: boolean;
    tables: string[];
    require_customer_name?: boolean;
    require_customer_phone?: boolean;
    auto_confirm?: boolean;
    /** Required by the server when the save removes saved tables (their printed QR codes stop working). */
    confirm_table_removal?: boolean;
  }): Promise<any> => {
    const res = await apiClient<ApiResponse<any>>('/table-ordering/settings', {
      method: 'PUT',
      body: JSON.stringify(payload),
    });
    return res.data;
  },

  rotateTableQr: async (tableNumber: string): Promise<{ number: string; tableToken: string; url: string }> => {
    const res = await apiClient<ApiResponse<{ number: string; tableToken: string; url: string }>>(
      `/table-ordering/tables/${encodeURIComponent(tableNumber)}/rotate-token`,
      { method: 'POST' },
    );
    return res.data;
  },

  getStorefrontDomain: async (): Promise<any> => {
    const res = await apiClient<ApiResponse<any>>('/table-ordering/domain');
    return res.data;
  },

  updateStorefrontDomain: async (hostname: string | null): Promise<any> => {
    const res = await apiClient<ApiResponse<any>>('/table-ordering/domain', {
      method: 'PUT',
      body: JSON.stringify({ hostname }),
    });
    return res.data;
  },

  verifyStorefrontDomain: async (): Promise<any> => {
    const res = await apiClient<ApiResponse<any>>('/table-ordering/domain/verify', { method: 'POST' });
    return res.data;
  },
};
